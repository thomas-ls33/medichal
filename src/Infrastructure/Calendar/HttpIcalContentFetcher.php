<?php

declare(strict_types=1);

namespace App\Infrastructure\Calendar;

class HttpIcalContentFetcher implements IcalContentFetcherInterface
{
    private const MAX_BYTES = 5_000_000;

    public function __construct(
        private readonly int $timeoutSeconds = 3
    ) {
    }

    public function fetch(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('Seules les URL http(s) sont acceptées pour un calendrier iCal.');
        }

        $context = stream_context_create(['http' => [
            'timeout' => $this->timeoutSeconds,
            'follow_location' => 0, // pas de redirection : évite de contourner la restriction de schéma
            'header' => "Accept: text/calendar\r\n",
        ]]);

        $content = @file_get_contents($url, false, $context, 0, self::MAX_BYTES);
        if ($content === false) {
            throw new \RuntimeException('Calendrier iCal injoignable : ' . $url);
        }

        return $content;
    }
}
