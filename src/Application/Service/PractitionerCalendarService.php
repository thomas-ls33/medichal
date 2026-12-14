<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\ValidationException;
use App\Domain\Repository\PractitionerCalendarRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;

/**
 * Association entre un praticien et l'URL de son calendrier personnel iCal.
 */
class PractitionerCalendarService
{
    public function __construct(
        private readonly PractitionerRepositoryInterface $practitioners,
        private readonly PractitionerCalendarRepositoryInterface $calendars
    ) {
    }

    /**
     * @return array{practitioner_id: string, ical_url: ?string}
     */
    public function getCalendar(string $practitionerId): array
    {
        $this->assertPractitionerExists($practitionerId);

        return ['practitioner_id' => $practitionerId, 'ical_url' => $this->calendars->findUrl($practitionerId)];
    }

    /**
     * @return array{practitioner_id: string, ical_url: string}
     */
    public function setCalendarUrl(string $practitionerId, string $url): array
    {
        $this->assertPractitionerExists($practitionerId);

        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            throw new ValidationException(
                ['ical_url' => ['L\'URL du calendrier iCal doit être une URL http(s) valide.']]
            );
        }

        $this->calendars->saveUrl($practitionerId, $url);

        return ['practitioner_id' => $practitionerId, 'ical_url' => $url];
    }

    public function removeCalendar(string $practitionerId): void
    {
        $this->assertPractitionerExists($practitionerId);
        $this->calendars->delete($practitionerId);
    }

    private function assertPractitionerExists(string $practitionerId): void
    {
        if ($this->practitioners->findById($practitionerId) === null) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }
    }
}
