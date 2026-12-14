<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

interface IcalContentFetcherInterface
{
    /**
     * @throws \RuntimeException si le contenu ne peut pas être récupéré
     */
    public function fetch(string $url): string;
}
