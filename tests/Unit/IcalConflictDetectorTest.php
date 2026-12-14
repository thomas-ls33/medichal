<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Model\TimeSlot;
use App\Domain\Service\IcalConflictDetector;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class IcalConflictDetectorTest extends TestCase
{
    private IcalConflictDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->detector = new IcalConflictDetector();
    }

    // Créneau de référence : lundi 7 janvier 2030, 10:00-10:30 (Paris, UTC+1 en hiver)
    private function slot(string $start = '2030-01-07 10:00', string $end = '2030-01-07 10:30'): TimeSlot
    {
        $tz = new DateTimeZone('Europe/Paris');

        return new TimeSlot(new DateTimeImmutable($start, $tz), new DateTimeImmutable($end, $tz));
    }

    private function ics(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//FR\r\n" . implode("\r\n", $events) . "\r\nEND:VCALENDAR\r\n";
    }

    private function event(string ...$lines): string
    {
        return "BEGIN:VEVENT\r\nUID:" . bin2hex(random_bytes(4)) . "\r\n" . implode("\r\n", $lines) . "\r\nEND:VEVENT";
    }

    // --- Chevauchement simple ------------------------------------------------------------

    public function testEvenementPendantLeCreneauBloque(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T100000', 'DTEND:20300107T110000'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testChevauchementPartielBloque(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T101500', 'DTEND:20300107T114500'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testEvenementQuiFinitPileAuDebutDuCreneauNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T090000', 'DTEND:20300107T100000'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testEvenementQuiCommencePileALaFinDuCreneauNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T103000', 'DTEND:20300107T113000'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testCalendrierSansEvenementNeBloquePas(): void
    {
        $this->assertFalse($this->detector->hasConflict($this->ics(), $this->slot()));
    }

    public function testEvenementUnAutreJourNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300108T100000', 'DTEND:20300108T110000'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    // --- Fuseaux horaires ----------------------------------------------------------------

    public function testHeureUtcEstConvertieVersLeFuseauDuCreneau(): void
    {
        // 09:00Z = 10:00 à Paris en janvier : même instant que le créneau
        $ics = $this->ics($this->event('DTSTART:20300107T090000Z', 'DTEND:20300107T093000Z'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testHeureUtcDecaleeNeBloquePas(): void
    {
        // 10:00Z = 11:00 à Paris : ne touche pas 10:00-10:30
        $ics = $this->ics($this->event('DTSTART:20300107T100000Z', 'DTEND:20300107T110000Z'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testTzidEstRespecte(): void
    {
        // 10:00 à New York = 16:00 à Paris : ne bloque pas 10:00 Paris
        $ics = $this->ics($this->event('DTSTART;TZID=America/New_York:20300107T100000', 'DTEND;TZID=America/New_York:20300107T110000'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-07 16:00', '2030-01-07 16:30')));
    }

    public function testTzidInconnuRetombeSurLeFuseauDuCreneau(): void
    {
        $ics = $this->ics($this->event('DTSTART;TZID=Romance Standard Time:20300107T100000', 'DTEND;TZID=Romance Standard Time:20300107T110000'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    // --- Journée entière, durée ----------------------------------------------------------

    public function testEvenementJourneeEntiereBloqueToutLeJour(): void
    {
        $ics = $this->ics($this->event('DTSTART;VALUE=DATE:20300107', 'DTEND;VALUE=DATE:20300108'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testEvenementJourneeEntiereDuJourPrecedentNeBloquePas(): void
    {
        // DTEND est exclusif : l'événement du 6 s'arrête le 7 à minuit
        $ics = $this->ics($this->event('DTSTART;VALUE=DATE:20300106', 'DTEND;VALUE=DATE:20300107'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testJourneeEntiereSansDtendDureUnJour(): void
    {
        $ics = $this->ics($this->event('DTSTART;VALUE=DATE:20300107'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testDureeIso8601(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T093000', 'DURATION:PT1H'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot('2030-01-07 10:30', '2030-01-07 11:00')));
    }

    public function testEvenementPonctuelSansDureeNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T100000'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    // --- Événements qui ne bloquent pas --------------------------------------------------

    public function testEvenementAnnuleNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T100000', 'DTEND:20300107T110000', 'STATUS:CANCELLED'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testEvenementMarqueDisponibleNeBloquePas(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300107T100000', 'DTEND:20300107T110000', 'TRANSP:TRANSPARENT'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    // --- Récurrence ----------------------------------------------------------------------

    public function testRecurrenceHebdomadaireAvecByday(): void
    {
        // Tous les lundis et mercredis à 10:00, depuis le 3 décembre 2029
        $ics = $this->ics($this->event('DTSTART:20291203T100000', 'DTEND:20291203T110000', 'RRULE:FREQ=WEEKLY;BYDAY=MO,WE'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()), 'lundi 7 janvier');
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-09 10:00', '2030-01-09 10:30')), 'mercredi 9 janvier');
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot('2030-01-08 10:00', '2030-01-08 10:30')), 'mardi 8 janvier');
    }

    public function testRecurrenceNeCommencePasAvantDtstart(): void
    {
        $ics = $this->ics($this->event('DTSTART:20300114T100000', 'DTEND:20300114T110000', 'RRULE:FREQ=WEEKLY'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()), 'le 7 est avant le début de la série');
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-21 10:00', '2030-01-21 10:30')));
    }

    public function testRecurrenceHebdomadaireAvecInterval(): void
    {
        // Une semaine sur deux, à partir du 7 janvier
        $ics = $this->ics($this->event('DTSTART:20300107T100000', 'DTEND:20300107T110000', 'RRULE:FREQ=WEEKLY;INTERVAL=2'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot('2030-01-14 10:00', '2030-01-14 10:30')));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-21 10:00', '2030-01-21 10:30')));
    }

    public function testRecurrenceCountEpuisee(): void
    {
        $ics = $this->ics($this->event('DTSTART:20291231T100000', 'DTEND:20291231T110000', 'RRULE:FREQ=WEEKLY;COUNT=2'));
        // occurrences : 31/12/2029 et 07/01/2030 ; la 3e (14/01) n'existe pas
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot('2030-01-14 10:00', '2030-01-14 10:30')));
    }

    public function testRecurrenceUntilDepassee(): void
    {
        $ics = $this->ics($this->event('DTSTART:20291203T100000', 'DTEND:20291203T110000', 'RRULE:FREQ=WEEKLY;UNTIL=20291231T235959Z'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testRecurrenceQuotidienneAncienneNEstPasRatee(): void
    {
        // Série démarrée en 1990 : plus de 20 000 occurrences avant le créneau, le saut direct doit la retrouver
        $ics = $this->ics($this->event('DTSTART:19900101T100000', 'DTEND:19900101T110000', 'RRULE:FREQ=DAILY'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testRecurrenceMensuelle(): void
    {
        $ics = $this->ics($this->event('DTSTART:20291107T100000', 'DTEND:20291107T110000', 'RRULE:FREQ=MONTHLY'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()), 'le 7 de chaque mois');
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot('2030-01-08 10:00', '2030-01-08 10:30')));
    }

    public function testExdateExclutUneOccurrence(): void
    {
        $ics = $this->ics($this->event(
            'DTSTART:20291231T100000',
            'DTEND:20291231T110000',
            'RRULE:FREQ=WEEKLY',
            'EXDATE:20300107T100000'
        ));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()), '7 janvier exclu');
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-14 10:00', '2030-01-14 10:30')));
    }

    public function testEvenementMultiJoursRecurrentDeborde(): void
    {
        // Série du dimanche 22:00 au lundi 11:00 : l'occurrence qui a démarré le 6 janvier couvre lundi 10:00
        $ics = $this->ics($this->event('DTSTART:20291230T220000', 'DTEND:20291231T110000', 'RRULE:FREQ=WEEKLY'));
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot('2030-01-07 10:00', '2030-01-07 10:30')));
    }

    public function testRegleExotiqueNEstTraiteeQueSurSaPremiereOccurrence(): void
    {
        // BYSETPOS non géré : seule la première occurrence (hors du créneau) est considérée -> pas de blocage
        $ics = $this->ics($this->event('DTSTART:20291203T100000', 'DTEND:20291203T110000', 'RRULE:FREQ=MONTHLY;BYDAY=MO;BYSETPOS=1'));
        $this->assertFalse($this->detector->hasConflict($ics, $this->slot()));
    }

    // --- Robustesse ----------------------------------------------------------------------

    public function testLignesRepliees(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Réunion très longue\r\n  avec suite\r\nDTSTART:2030010\r\n 7T100000\r\nDTEND:20300107T110000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testFinsDeLigneUnix(): void
    {
        $ics = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nDTSTART:20300107T100000\nDTEND:20300107T110000\nEND:VEVENT\nEND:VCALENDAR\n";
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testEvenementMalFormeEstIgnoreSansInvaliderLesAutres(): void
    {
        $ics = $this->ics(
            $this->event('DTSTART:pas-une-date', 'DTEND:20300107T110000'),
            $this->event('DTSTART:20300107T100000', 'DTEND:20300107T110000')
        );
        $this->assertTrue($this->detector->hasConflict($ics, $this->slot()));
    }

    public function testContenuQuiNEstPasDuIcalEstRejete(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->detector->hasConflict('<html><body>Page de connexion</body></html>', $this->slot());
    }
}
