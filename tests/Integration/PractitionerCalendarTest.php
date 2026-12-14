<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Bootstrap;
use App\Infrastructure\Calendar\IcalContentFetcherInterface;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Calendrier iCal personnel du médecin : association par l'API et refus des réservations / reports
 * qui tombent sur un événement de ce calendrier.
 */
class PractitionerCalendarTest extends TestCase
{
    private const ICAL_URL = 'https://calendar.test/dr-martin.ics';

    private Router $router;
    private FakeIcalFetcher $fetcher;
    private string $docId;
    private string $patientId;
    private string $errorLog;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // Les incidents iCal sont consignés via error_log : on les capture dans un fichier temporaire
        $this->errorLog = tempnam(sys_get_temp_dir(), 'ical_log_');
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);

        $container = Bootstrap::createContainer(':memory:');
        $this->fetcher = new FakeIcalFetcher();
        $container->instance(IcalContentFetcherInterface::class, $this->fetcher);
        $this->router = $container->get(Router::class);

        $this->docId = $this->create('/api/practitioners', [
            'first_name' => 'Sophie', 'last_name' => 'Martin', 'email' => 'sophie@test.local',
            'phone' => '0100000000', 'speciality' => 'Médecin généraliste', 'address' => '1 rue de la Paix',
            'city' => 'Paris', 'zip_code' => '75001', 'slot_duration_minutes' => 30,
        ]);
        $this->patientId = $this->create('/api/patients', [
            'first_name' => 'Jean', 'last_name' => 'Dupont', 'email' => 'jean@test.local', 'phone' => '0600000001',
        ]);
        // Disponible le lundi de 9h à 12h
        $this->call('POST', "/api/practitioners/{$this->docId}/availabilities", [
            'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '12:00',
        ]);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->errorLog);
        parent::tearDown();
    }

    // --- Gestion de l'URL du calendrier --------------------------------------------------

    public function testAssocierPuisLireLeCalendrier(): void
    {
        $put = $this->call('PUT', "/api/practitioners/{$this->docId}/calendar", ['ical_url' => self::ICAL_URL]);
        $this->assertSame(200, $put->getStatusCode());

        $get = $this->call('GET', "/api/practitioners/{$this->docId}/calendar");
        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame(self::ICAL_URL, $this->body($get)['data']['ical_url']);
    }

    public function testPraticienSansCalendrierRetourneNull(): void
    {
        $get = $this->call('GET', "/api/practitioners/{$this->docId}/calendar");
        $this->assertNull($this->body($get)['data']['ical_url']);
    }

    public function testSupprimerLeCalendrier(): void
    {
        $this->call('PUT', "/api/practitioners/{$this->docId}/calendar", ['ical_url' => self::ICAL_URL]);

        $this->assertSame(204, $this->call('DELETE', "/api/practitioners/{$this->docId}/calendar")->getStatusCode());
        $this->assertNull($this->call('GET', "/api/practitioners/{$this->docId}/calendar")->getData()['data']['ical_url']);
    }

    #[DataProvider('urlsInvalides')]
    public function testUrlInvalideEstRefusee(string $url): void
    {
        $res = $this->call('PUT', "/api/practitioners/{$this->docId}/calendar", ['ical_url' => $url]);
        $this->assertSame(422, $res->getStatusCode());
    }

    public static function urlsInvalides(): array
    {
        return [
            'vide' => [''],
            'pas une url' => ['agenda perso'],
            'schéma file' => ['file:///etc/passwd'],
            'schéma ftp' => ['ftp://exemple.test/a.ics'],
        ];
    }

    public function testPraticienInconnuRetourne404(): void
    {
        $this->assertSame(404, $this->call('GET', '/api/practitioners/inconnu/calendar')->getStatusCode());
        $this->assertSame(404, $this->call('PUT', '/api/practitioners/inconnu/calendar', ['ical_url' => self::ICAL_URL])->getStatusCode());
    }

    // --- Réservation ---------------------------------------------------------------------

    public function testReservationRefuseeSiLeCalendrierPersonnelEstOccupe(): void
    {
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));

        $res = $this->book('2030-01-07 10:00', '2030-01-07 10:30');

        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame(
            "Le praticien (ID: {$this->docId}) est indisponible sur le créneau du 07/01/2030 10:00 selon son calendrier personnel.",
            $this->body($res)['error']['message']
        );
        // Rien n'a été enregistré
        $this->assertCount(0, $this->call('GET', "/api/practitioners/{$this->docId}/appointments")->getData()['data']);
    }

    public function testReservationAutoriseeSiLeCalendrierEstLibreSurLeCreneau(): void
    {
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));

        $res = $this->book('2030-01-07 11:00', '2030-01-07 11:30');

        $this->assertSame(201, $res->getStatusCode());
    }

    public function testSansCalendrierConfigureLeCalendrierNEstJamaisConsulte(): void
    {
        $res = $this->book('2030-01-07 10:00', '2030-01-07 10:30');

        $this->assertSame(201, $res->getStatusCode());
        $this->assertSame(0, $this->fetcher->calls);
    }

    public function testCalendrierInjoignableNeBloquePasLaReservation(): void
    {
        $this->configureCalendar('');
        $this->fetcher->failure = new \RuntimeException('timeout');

        $res = $this->book('2030-01-07 10:00', '2030-01-07 10:30');

        $this->assertSame(201, $res->getStatusCode());
        $this->assertStringContainsString('timeout', (string) file_get_contents($this->errorLog), 'l\'incident est consigné');
    }

    public function testCalendrierIllisibleNeBloquePasLaReservation(): void
    {
        $this->configureCalendar('<html>Veuillez vous connecter</html>');

        $this->assertSame(201, $this->book('2030-01-07 10:00', '2030-01-07 10:30')->getStatusCode());
    }

    public function testLesVerificationsHabituellesPassentAvantLeCalendrier(): void
    {
        // Le créneau est hors des heures de travail ET dans le calendrier : c'est le motif "heures de consultation" qui prime
        $this->configureCalendar($this->busyOn('20300107T140000', '20300107T150000'));

        $res = $this->book('2030-01-07 14:00', '2030-01-07 14:30');

        $this->assertSame(400, $res->getStatusCode());
        $this->assertStringContainsString('en dehors des heures de consultation', $this->body($res)['error']['message']);
    }

    // --- Créneaux proposés ---------------------------------------------------------------

    public function testLesCreneauxOccupesDansLeCalendrierNeSontPasProposes(): void
    {
        $avant = $this->slotStarts();
        $this->assertContains('2030-01-07T10:00:00+00:00', $avant);

        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));
        $apres = $this->slotStarts();

        $this->assertNotContains('2030-01-07T10:00:00+00:00', $apres);
        $this->assertNotContains('2030-01-07T10:30:00+00:00', $apres);
        $this->assertSame(array_values(array_diff($avant, ['2030-01-07T10:00:00+00:00', '2030-01-07T10:30:00+00:00'])), $apres);
    }

    public function testUnCreneauProposeEstToujoursReservable(): void
    {
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));

        foreach ($this->slotStarts() as $start) {
            $end = (new \DateTimeImmutable($start))->modify('+30 minutes')->format('Y-m-d H:i');
            $res = $this->book((new \DateTimeImmutable($start))->format('Y-m-d H:i'), $end);
            $this->assertSame(201, $res->getStatusCode(), "créneau $start proposé mais refusé");
            $this->call('PATCH', '/api/appointments/' . $this->body($res)['data']['id'] . '/cancel', ['reason' => 'test']);
        }
    }

    public function testLeCalendrierNEstTelechargeQuUneFoisPourToutesLesCreneauxDuJour(): void
    {
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));
        $this->fetcher->calls = 0;

        $this->slotStarts();

        $this->assertSame(1, $this->fetcher->calls);
    }

    public function testCalendrierInjoignableLaisseTousLesCreneauxEtNEssaieQuUneFois(): void
    {
        $avant = $this->slotStarts();
        $this->configureCalendar('');
        $this->fetcher->failure = new \RuntimeException('timeout');
        $this->fetcher->calls = 0;

        $this->assertSame($avant, $this->slotStarts());
        $this->assertSame(1, $this->fetcher->calls);
    }

    public function testSansCalendrierLesCreneauxNeChangentPasEtRienNEstTelecharge(): void
    {
        $this->slotStarts();

        $this->assertSame(0, $this->fetcher->calls);
    }

    // --- Report --------------------------------------------------------------------------

    public function testReportRefuseSiLeNouveauCreneauEstOccupeDansLeCalendrier(): void
    {
        $appointmentId = $this->bookAndGetId('2030-01-07 09:00', '2030-01-07 09:30');
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));

        $res = $this->call('PATCH', "/api/appointments/$appointmentId/reschedule", [
            'start_time' => '2030-01-07 10:00', 'end_time' => '2030-01-07 10:30',
        ]);

        $this->assertSame(409, $res->getStatusCode());
        $this->assertStringContainsString('selon son calendrier personnel', $this->body($res)['error']['message']);
    }

    public function testReportAutoriseVersUnCreneauLibre(): void
    {
        $appointmentId = $this->bookAndGetId('2030-01-07 09:00', '2030-01-07 09:30');
        $this->configureCalendar($this->busyOn('20300107T100000', '20300107T110000'));

        $res = $this->call('PATCH', "/api/appointments/$appointmentId/reschedule", [
            'start_time' => '2030-01-07 11:00', 'end_time' => '2030-01-07 11:30',
        ]);

        $this->assertSame(200, $res->getStatusCode());
    }

    // --- Helpers -------------------------------------------------------------------------

    /** @return string[] débuts des créneaux proposés le lundi 7 janvier 2030 */
    private function slotStarts(): array
    {
        $res = $this->call('GET', "/api/practitioners/{$this->docId}/slots", [], ['date' => '2030-01-07']);
        $slots = $this->body($res)['data']['slots']['2030-01-07'] ?? [];

        return array_column($slots, 'start_time');
    }

    private function configureCalendar(string $icsContent): void
    {
        $this->fetcher->content = $icsContent;
        $this->call('PUT', "/api/practitioners/{$this->docId}/calendar", ['ical_url' => self::ICAL_URL]);
    }

    private function busyOn(string $start, string $end): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:1\r\nSUMMARY:Garde\r\nDTSTART:$start\r\nDTEND:$end\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function book(string $start, string $end): \App\Infrastructure\Http\Response
    {
        return $this->call('POST', '/api/appointments', [
            'practitioner_id' => $this->docId, 'patient_id' => $this->patientId,
            'start_time' => $start, 'end_time' => $end,
        ]);
    }

    private function bookAndGetId(string $start, string $end): string
    {
        $res = $this->book($start, $end);
        $this->assertSame(201, $res->getStatusCode());

        return $this->body($res)['data']['id'];
    }

    private function create(string $uri, array $body): string
    {
        $res = $this->call('POST', $uri, $body);
        $this->assertSame(201, $res->getStatusCode(), json_encode($this->body($res)));

        return $this->body($res)['data']['id'];
    }

    /** Corps de la réponse tel que le verrait un client : les entités sont sérialisées en JSON. */
    private function body(\App\Infrastructure\Http\Response $response): array
    {
        return json_decode((string) json_encode($response->getData()), true) ?? [];
    }

    private function call(string $method, string $uri, array $body = [], array $query = []): \App\Infrastructure\Http\Response
    {
        return $this->router->dispatch(new Request($method, $uri, queryParams: $query, bodyParams: $body));
    }
}

class FakeIcalFetcher implements IcalContentFetcherInterface
{
    public string $content = '';
    public ?\Throwable $failure = null;
    public int $calls = 0;

    public function fetch(string $url): string
    {
        $this->calls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->content;
    }
}
