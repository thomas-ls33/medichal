<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Model\TimeSlot;

/**
 * Calendrier personnel d'un praticien (ex. iCal) : permet de savoir s'il est déjà pris sur un créneau.
 */
interface PractitionerCalendarInterface
{
    /**
     * Vrai si le calendrier personnel du praticien contient un événement bloquant sur ce créneau.
     * Un praticien sans calendrier configuré n'est jamais bloqué.
     */
    public function isBusy(string $practitionerId, TimeSlot $slot): bool;
}
