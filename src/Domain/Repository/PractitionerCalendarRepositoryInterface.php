<?php

declare(strict_types=1);

namespace App\Domain\Repository;

interface PractitionerCalendarRepositoryInterface
{
    public function findUrl(string $practitionerId): ?string;

    public function saveUrl(string $practitionerId, string $url): void;

    public function delete(string $practitionerId): void;
}
