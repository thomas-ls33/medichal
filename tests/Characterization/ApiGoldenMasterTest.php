<?php

declare(strict_types=1);

namespace Tests\Characterization;

use App\Infrastructure\Bootstrap;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use PHPUnit\Framework\TestCase;

/**
 * GOLDEN MASTER de l'API hors "documents".
 *
 * Un scénario complet (praticien, patients, disponibilités, créneaux, cycle de vie des rendez-vous,
 * suppressions) est rejoué sur l'API en mémoire. Chaque requête et chaque réponse sont consignées dans
 * un transcript, comparé à un fichier de référence (golden/api_scenario.approved.txt).
 *
 * Pourquoi ici : les routes /api/documents vont être décommissionnées, mais le code documentaire est
 * entremêlé aux services Appointment/Patient/Practitioner/Availability (complete, delete, mesh...).
 * Ce transcript détecte tout changement de comportement observable côté API pendant ce nettoyage.
 *
 * Le comportement actuel (même bizarre) est l'oracle : on ne le juge pas, on le fige.
 *
 * Pour régénérer volontairement la référence (changement de comportement voulu) :
 *     UPDATE_GOLDEN=1 php vendor/bin/phpunit --testsuite Characterization
 * puis relire le diff du fichier approved avant de le valider.
 */
class ApiGoldenMasterTest extends TestCase
{
    private const GOLDEN_FILE = __DIR__ . '/golden/api_scenario.approved.txt';

    private Router $router;

    /** @var array<string, string> valeur aléatoire réelle => placeholder stable */
    private array $placeholders = [];
    /** @var string[] */
    private array $transcript = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->router = Bootstrap::createContainer(':memory:')->get(Router::class);
    }

    public function testScenarioCompletDeLApiHorsDocuments(): void
    {
        // --- Référentiels
        $this->call('GET', '/api/specialities');

        // --- Praticien, patients, disponibilités (lundi)
        $doc = $this->call('POST', '/api/practitioners', body: [
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => 'sophie.martin@test.local',
            'phone' => '0100000000', 'speciality' => 'Médecin généraliste', 'address' => '1 rue de la Paix',
            'city' => 'Paris', 'zip_code' => '75001', 'slot_duration_minutes' => 30,
        ]);
        $docId = $this->idOf($doc);

        $pat1Id = $this->idOf($this->call('POST', '/api/patients', body: [
            'first_name' => 'Jean', 'last_name' => 'Dupont', 'email' => 'jean@test.local', 'phone' => '0600000001',
        ]));
        $pat2Id = $this->idOf($this->call('POST', '/api/patients', body: [
            'first_name' => 'Claire', 'last_name' => 'Dubois', 'email' => 'claire@test.local', 'phone' => '0600000002',
        ]));

        $av = $this->call('POST', "/api/practitioners/$docId/availabilities", body: [
            'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '12:00',
        ]);
        $this->call('GET', "/api/practitioners/$docId/availabilities");
        $this->call('GET', "/api/practitioners/$docId");
        $this->call('GET', '/api/practitioners', query: ['city' => 'Paris']);

        // --- Créneaux libres (lundi 7 janvier 2030)
        $this->call('GET', "/api/practitioners/$docId/slots", query: ['date' => '2030-01-07']);

        // --- Réservations
        $aId = $this->idOf($this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat1Id, '2030-01-07 10:00', '2030-01-07 10:30')));
        // conflit médecin, hors horaires, passé, praticien inconnu, validation
        $this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat2Id, '2030-01-07 10:00', '2030-01-07 10:30'));
        $this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat2Id, '2030-01-07 14:00', '2030-01-07 14:30'));
        $this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat2Id, '2000-01-03 10:00', '2000-01-03 10:30'));
        $this->call('POST', '/api/appointments', body: $this->rdv('inconnu', $pat2Id, '2030-01-07 10:00', '2030-01-07 10:30'));
        $this->call('POST', '/api/appointments', body: ['practitioner_id' => $docId]);
        $this->call('GET', "/api/practitioners/$docId/slots", query: ['date' => '2030-01-07']);

        // --- Consultation
        $this->call('GET', "/api/appointments/$aId");
        $this->call('GET', '/api/appointments/inconnu');
        $this->call('GET', "/api/practitioners/$docId/appointments", query: ['from' => '2030-01-01', 'to' => '2030-01-31']);
        $this->call('GET', "/api/practitioners/$docId/appointments", query: ['status' => 'CONFIRMED']);
        $this->call('GET', "/api/patients/$pat1Id/appointments");

        // --- Cycle de vie : update, reschedule, cancel, complete, no-show
        $this->call('PUT', "/api/appointments/$aId", body: ['reason' => 'Suivi', 'notes' => 'RAS']);
        $this->call('PATCH', "/api/appointments/$aId/reschedule", body: [
            'start_time' => '2030-01-07 11:00', 'end_time' => '2030-01-07 11:30', 'reason' => 'Décalage',
        ]);
        $this->call('PATCH', "/api/appointments/$aId/cancel", body: ['reason' => 'Patient malade']);
        $this->call('PATCH', "/api/appointments/$aId/cancel", body: ['reason' => 'Déjà annulé']);
        $this->call('PATCH', "/api/appointments/$aId/complete");

        $bId = $this->idOf($this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat1Id, '2030-01-07 09:00', '2030-01-07 09:30')));
        $this->call('PATCH', "/api/appointments/$bId/complete");
        $this->call('PATCH', "/api/appointments/$bId/no-show");

        $cId = $this->idOf($this->call('POST', '/api/appointments', body: $this->rdv($docId, $pat2Id, '2030-01-07 09:30', '2030-01-07 10:00')));
        $this->call('PATCH', "/api/appointments/$cId/no-show");
        $this->call('GET', "/api/practitioners/$docId/slots", query: ['date' => '2030-01-07']);

        // --- Suppressions
        $this->call('GET', '/api/health');
        $this->call('DELETE', '/api/patients/' . $pat2Id);
        $this->call('GET', '/api/patients/' . $pat2Id);
        $this->call('DELETE', '/api/patients/inconnu');
        $avId = $this->firstIdOf($av);
        $this->call('DELETE', "/api/availabilities/$avId");
        $this->call('DELETE', "/api/practitioners/$docId");
        $this->call('GET', "/api/practitioners/$docId");
        $this->call('GET', '/api/health');

        $this->assertGoldenMaster(implode("\n", $this->transcript) . "\n");
    }

    // ---------------------------------------------------------------------------------------

    /** @return array<string, mixed> la réponse décodée (avant normalisation) */
    private function call(string $method, string $uri, array $query = [], array $body = []): array
    {
        $response = $this->router->dispatch(new Request($method, $uri, $query, $body));
        // Les entités sont sérialisées en JSON comme le fait Response::send() : on consigne ce que verrait le client.
        $json = json_encode($response->getData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $this->transcript[] = sprintf(
            "### %s %s%s%s\n%d\n%s",
            $method,
            $uri,
            $query ? ' ?' . http_build_query($query) : '',
            $body ? ' ' . json_encode($body, JSON_UNESCAPED_UNICODE) : '',
            $response->getStatusCode(),
            $json
        );
        $this->learnRandomValues((string) $json);

        $decoded = json_decode((string) $json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function rdv(string $docId, string $patId, string $start, string $end): array
    {
        return ['practitioner_id' => $docId, 'patient_id' => $patId, 'start_time' => $start, 'end_time' => $end];
    }

    private function idOf(array $response): string
    {
        return (string) ($response['data']['id'] ?? $response['id'] ?? '');
    }

    private function firstIdOf(array $response): string
    {
        return (string) ($response['data'][0]['id'] ?? $response['data']['items'][0]['id'] ?? $response['items'][0]['id'] ?? $this->idOf($response) ?: 'inconnu');
    }

    private function learnRandomValues(string $json): void
    {
        // Tout champ "id" est aléatoire : on lui attribue un placeholder stable (dans l'ordre d'apparition)
        preg_match_all('/"id"\s*:\s*"([^"]+)"/', $json, $m);
        foreach ($m[1] as $id) {
            $this->placeholders[$id] ??= '<ID' . (count($this->placeholders) + 1) . '>';
        }
    }

    private function normalize(string $text): string
    {
        // Du plus long au plus court, pour ne pas remplacer un id contenu dans un autre
        uksort($this->placeholders, fn($a, $b) => strlen($b) <=> strlen($a));
        $text = strtr($text, $this->placeholders);
        // Horodatages dépendant de l'horloge réelle
        return preg_replace('/"(created_at|updated_at|timestamp)"\s*:\s*"[^"]*"/', '"$1": "<TS>"', $text);
    }

    private function assertGoldenMaster(string $transcript): void
    {
        $actual = $this->normalize($transcript);

        if (getenv('UPDATE_GOLDEN') === '1' || !file_exists(self::GOLDEN_FILE)) {
            @mkdir(dirname(self::GOLDEN_FILE), 0777, true);
            file_put_contents(self::GOLDEN_FILE, $actual);
            $this->markTestIncomplete('Golden master (re)généré : relire ' . self::GOLDEN_FILE . ' puis relancer.');
        }

        $this->assertSame(file_get_contents(self::GOLDEN_FILE), $actual);
    }
}
