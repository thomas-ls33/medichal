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

    /**
     * Contenu iCal déjà récupéré pendant la vie de cette instance, par URL (null = échec déjà consigné).
     * Une requête HTTP de l'API vit une seule instance : un calcul de créneaux qui teste des dizaines de
     * créneaux ne télécharge donc le calendrier qu'une fois, et une panne ne coûte qu'un seul délai d'attente.
     *
     * @var array<string, string|null>
     */
    private array $contentByUrl = [];

    public function isBusy(string $practitionerId, TimeSlot $slot): bool
    {
        $url = $this->calendars->findUrl($practitionerId);
        if ($url === null) {
            return false;
        }

        try {
            if (!array_key_exists($url, $this->contentByUrl)) {
                $this->contentByUrl[$url] = null;
                $this->contentByUrl[$url] = $this->fetcher->fetch($url);
            }
            if ($this->contentByUrl[$url] === null) {
                return false; // échec déjà consigné pour cette URL
            }

            return $this->detector->hasConflict($this->contentByUrl[$url], $slot);
        } catch (\Throwable $e) {
            $this->contentByUrl[$url] = null; // un calendrier illisible n'est consigné qu'une fois
            error_log(sprintf('[iCal] Calendrier du praticien %s ignoré : %s', $practitionerId, $e->getMessage()));
            return false;
        }
    }
}
