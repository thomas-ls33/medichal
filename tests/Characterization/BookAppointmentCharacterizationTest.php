<?php

declare(strict_types=1);

namespace Tests\Characterization;

use App\Application\DTO\CreateAppointmentDTO;
use App\Application\Service\AppointmentService;
use App\Domain\Exception\AppointmentConflictException;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\SlotUnavailableException;
use App\Domain\Model\Appointment;
use App\Domain\Model\AppointmentStatus;
use App\Domain\Model\Availability;
use App\Domain\Model\Patient;
use App\Domain\Model\Practitioner;
use App\Domain\Model\Speciality;
use App\Domain\Model\TimeSlot;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Infrastructure\Bootstrap;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Tests de caractérisation de AppointmentService::bookAppointment().
 *
 * Ces tests décrivent ce que le code FAIT aujourd'hui, pas ce qu'il DEVRAIT faire.
 * Ils servent d'échafaudage avant l'ajout de la vérification du calendrier iCal.
 * Si l'un d'eux casse après une modification, c'est que le comportement a changé :
 * soit c'est voulu (on met le test à jour), soit c'est une régression.
 */
class BookAppointmentCharacterizationTest extends TestCase
{
    // "Maintenant" est figé : lundi 7 janvier 2030, 08h00. Les tests ne dépendent pas de la date du jour.
    private const NOW = '2030-01-07 08:00:00';

    private AppointmentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // Vrai conteneur de l'application, avec une base JSON en mémoire (rien n'est écrit sur disque)
        $container = Bootstrap::createContainer(':memory:');
        $this->service = $container->get(AppointmentService::class);

        // Jeu de données minimal : 2 médecins disponibles le lundi de 9h à 12h, 2 patients
        $practitioners = $container->get(PractitionerRepositoryInterface::class);
        $practitioners->save($this->makePractitioner('doc-1'));
        $practitioners->save($this->makePractitioner('doc-2'));

        $availabilities = $container->get(AvailabilityRepositoryInterface::class);
        $availabilities->save(new Availability('av-1', 'doc-1', 1, '09:00', '12:00'));
        $availabilities->save(new Availability('av-2', 'doc-2', 1, '09:00', '12:00'));

        $patients = $container->get(PatientRepositoryInterface::class);
        $patients->save(new Patient('pat-1', 'Jean', 'Dupont', 'jean@test.local', '0600000001'));
        $patients->save(new Patient('pat-2', 'Claire', 'Dubois', 'claire@test.local', '0600000002'));
    }

    public function testReservationValideCreeUnRendezVousConfirme(): void
    {
        $rdv = $this->book('doc-1', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:30');

        $this->assertInstanceOf(Appointment::class, $rdv);
        $this->assertSame('doc-1', $rdv->getPractitionerId());
        $this->assertSame('pat-1', $rdv->getPatientId());
        $this->assertSame(AppointmentStatus::CONFIRMED, $rdv->getStatus());
        $this->assertSame('Consultation standard', $rdv->getReason());
        // L'id est aléatoire (random_bytes) : on ne fige que son format, 16 caractères hexadécimaux
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $rdv->getId());
    }

    public function testPraticienInconnuEstRefuse(): void
    {
        $this->expectException(EntityNotFoundException::class);
        $this->expectExceptionMessage('Praticien with ID "doc-inconnu" was not found.');

        $this->book('doc-inconnu', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:30');
    }

    public function testDateDansLePasseEstRefusee(): void
    {
        $this->expectException(SlotUnavailableException::class);
        $this->expectExceptionMessage('Impossible de réserver un rendez-vous dans le passé (2030-01-07 07:00).');

        $this->book('doc-1', 'pat-1', '2030-01-07 07:00', '2030-01-07 07:30');
    }

    public function testCreneauHorsDesHeuresDeTravailEstRefuse(): void
    {
        $this->expectException(SlotUnavailableException::class);
        $this->expectExceptionMessage('Le créneau demandé (07/01/2030 14:00) se situe en dehors des heures de consultation du praticien.');

        $this->book('doc-1', 'pat-1', '2030-01-07 14:00', '2030-01-07 14:30');
    }

    public function testMedecinDejaOccupeEstRefuse(): void
    {
        $this->book('doc-1', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:30');

        $this->expectException(AppointmentConflictException::class);
        $this->expectExceptionMessage('Le praticien (ID: doc-1) a déjà un rendez-vous planifié sur le créneau du 07/01/2030 10:00.');

        // Un autre patient essaie de prendre le même créneau chez le même médecin
        $this->book('doc-1', 'pat-2', '2030-01-07 10:00', '2030-01-07 10:30');
    }

    public function testPatientDejaOccupeEstRefuse(): void
    {
        $this->book('doc-1', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:30');

        $this->expectException(AppointmentConflictException::class);
        $this->expectExceptionMessage('Le patient (ID: pat-1) a déjà un autre rendez-vous planifié sur le créneau du 07/01/2030 10:00.');

        // Le même patient essaie de prendre le même créneau chez un autre médecin
        $this->book('doc-2', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:30');
    }

    /**
     * BIZARRERIE FIGÉE VOLONTAIREMENT : un créneau de 15 min (plus court que les 30 min du médecin)
     * est refusé avec le message "en dehors des heures de consultation", alors qu'il est bien
     * pendant les heures de travail. Le message est trompeur, mais c'est le comportement actuel.
     * On ne corrige pas : on le signale et on le fige.
     */
    public function testCreneauTropCourtEstRefuseAvecUnMessageTrompeur(): void
    {
        $this->expectException(SlotUnavailableException::class);
        $this->expectExceptionMessage('se situe en dehors des heures de consultation du praticien.');

        $this->book('doc-1', 'pat-1', '2030-01-07 10:00', '2030-01-07 10:15');
    }

    // ---------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------

    private function book(string $practitionerId, string $patientId, string $start, string $end): Appointment
    {
        $dto = new CreateAppointmentDTO(
            practitionerId: $practitionerId,
            patientId: $patientId,
            slot: new TimeSlot(new DateTimeImmutable($start), new DateTimeImmutable($end))
        );

        return $this->service->bookAppointment($dto, new DateTimeImmutable(self::NOW));
    }

    private function makePractitioner(string $id): Practitioner
    {
        return new Practitioner(
            id: $id,
            firstName: 'Sophie',
            lastName: 'Martin',
            email: $id . '@test.local',
            phone: '0100000000',
            speciality: Speciality::GENERAL_PRACTICE,
            address: '1 rue de la Paix',
            city: 'Paris',
            zipCode: '75001',
            slotDurationMinutes: 30
        );
    }
}
