<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Infrastructure\Calendar\HttpIcalContentFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttpIcalContentFetcherTest extends TestCase
{
    #[DataProvider('schemasInterdits')]
    public function testSeulsLesSchemasHttpSontAcceptes(string $url): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Seules les URL http(s)');

        (new HttpIcalContentFetcher())->fetch($url);
    }

    public static function schemasInterdits(): array
    {
        return [
            'fichier local' => ['file:///etc/passwd'],
            'ftp' => ['ftp://exemple.test/agenda.ics'],
            'php wrapper' => ['php://filter/resource=/etc/passwd'],
            'sans schéma' => ['/etc/passwd'],
        ];
    }

    public function testHoteInjoignableLeveUneException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('injoignable');

        // Port 9 sur la boucle locale : connexion refusée immédiatement
        (new HttpIcalContentFetcher(1))->fetch('http://127.0.0.1:9/agenda.ics');
    }
}
