<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Json;

use App\Domain\Repository\PractitionerCalendarRepositoryInterface;

class JsonPractitionerCalendarRepository implements PractitionerCalendarRepositoryInterface
{
    private const TABLE = 'practitioner_calendars';

    public function __construct(
        private readonly JsonDatabase $db
    ) {
    }

    public function findUrl(string $practitionerId): ?string
    {
        $data = $this->db->findById(self::TABLE, $practitionerId);
        $url = $data['ical_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function saveUrl(string $practitionerId, string $url): void
    {
        $this->db->update(self::TABLE, $practitionerId, [
            'practitioner_id' => $practitionerId,
            'ical_url' => $url,
        ]);
    }

    public function delete(string $practitionerId): void
    {
        $this->db->delete(self::TABLE, $practitionerId);
    }
}
