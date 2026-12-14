<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

use App\Domain\Model\TimeSlot;
use App\Domain\Repository\PractitionerCalendarRepositoryInterface;
use App\Domain\Service\IcalConflictDetector;
use App\Domain\Service\PractitionerCalendarInterface;

/**
 * Calendrier personnel d'un praticien lu depuis l'URL iCal qui lui est associée.
 *
 * Choix métier : si le calendrier est injoignable ou illisible, on ne bloque PAS la réservation
 * (la clinique continue de fonctionner comme avant) et l'incident est consigné dans le journal d'erreurs.
 */
class IcalPractitionerCalendar implements PractitionerCalendarInterface
{
    public function __construct(
        private readonly PractitionerCalendarRepositoryInterface $calendars,
        private readonly IcalContentFetcherInterface $fetcher,
        private readonly IcalConflictDetector $detector = new IcalConflictDetector()
    ) {
    }

    public function isBusy(string $practitionerId, TimeSlot $slot): bool
    {
        $url = $this->calendars->findUrl($practitionerId);
        if ($url === null) {
            return false;
        }

        try {
            return $this->detector->hasConflict($this->fetcher->fetch($url), $slot);
        } catch (\Throwable $e) {
            error_log(sprintf('[iCal] Calendrier du praticien %s ignoré : %s', $practitionerId, $e->getMessage()));
            return false;
        }
    }
}
