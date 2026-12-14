<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Model\TimeSlot;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Détecte si un créneau chevauche un événement d'un calendrier iCal (RFC 5545), sans aucune I/O.
 *
 * Périmètre géré :
 *  - DTSTART / DTEND / DURATION, en UTC ("Z"), avec TZID, en heure flottante, ou "journée entière" (VALUE=DATE) ;
 *  - événements récurrents RRULE : FREQ=DAILY|WEEKLY|MONTHLY|YEARLY avec INTERVAL, COUNT, UNTIL, et BYDAY pour WEEKLY ;
 *  - EXDATE (occurrences exclues) ;
 *  - STATUS:CANCELLED et TRANSP:TRANSPARENT ("disponible") ne bloquent pas.
 *
 * Hors périmètre (l'événement est alors traité comme non récurrent, sur sa première occurrence) :
 * RRULE exotiques (BYSETPOS, BYMONTHDAY multiples...), RDATE, RECURRENCE-ID (exceptions modifiées).
 */
final class IcalConflictDetector
{
    /** Garde-fou contre une règle de récurrence qui bouclerait trop longtemps. */
    private const MAX_ITERATIONS = 20000;

    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    /**
     * @throws InvalidArgumentException si le contenu n'est manifestement pas un calendrier iCal
     */
    public function hasConflict(string $icsContent, TimeSlot $slot): bool
    {
        if (!preg_match('/^BEGIN:VCALENDAR\s*$/mi', $icsContent)) {
            throw new InvalidArgumentException('Le contenu fourni n\'est pas un calendrier iCal (BEGIN:VCALENDAR absent).');
        }

        foreach ($this->extractEvents($icsContent) as $event) {
            try {
                if ($this->eventConflicts($event, $slot)) {
                    return true;
                }
            } catch (\Throwable) {
                // Un événement mal formé est ignoré : il ne doit pas invalider tout le calendrier.
                continue;
            }
        }

        return false;
    }

    /**
     * @return array<int, array<string, array{value: string, params: array<string, string>}[]>>
     */
    private function extractEvents(string $ics): array
    {
        // Dépliage des lignes (RFC 5545 §3.1) : une ligne commençant par espace/tab prolonge la précédente
        $unfolded = preg_replace('/\r?\n[ \t]/', '', $ics);
        $lines = preg_split('/\r\n|\n|\r/', (string) $unfolded) ?: [];

        $events = [];
        $current = null;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (strcasecmp($trimmed, 'BEGIN:VEVENT') === 0) {
                $current = [];
                continue;
            }
            if (strcasecmp($trimmed, 'END:VEVENT') === 0) {
                if ($current !== null) {
                    $events[] = $current;
                }
                $current = null;
                continue;
            }
            if ($current === null || $trimmed === '' || !str_contains($trimmed, ':')) {
                continue;
            }

            [$nameAndParams, $value] = explode(':', $trimmed, 2);
            $parts = explode(';', $nameAndParams);
            $name = strtoupper(array_shift($parts));
            $params = [];
            foreach ($parts as $part) {
                if (str_contains($part, '=')) {
                    [$k, $v] = explode('=', $part, 2);
                    $params[strtoupper($k)] = trim($v, '"');
                }
            }
            $current[$name][] = ['value' => $value, 'params' => $params];
        }

        return $events;
    }

    /**
     * @param array<string, array{value: string, params: array<string, string>}[]> $event
     */
    private function eventConflicts(array $event, TimeSlot $slot): bool
    {
        $status = strtoupper($event['STATUS'][0]['value'] ?? '');
        $transparency = strtoupper($event['TRANSP'][0]['value'] ?? '');
        if ($status === 'CANCELLED' || $transparency === 'TRANSPARENT') {
            return false;
        }

        if (!isset($event['DTSTART'][0])) {
            return false;
        }

        $defaultTz = $slot->startTime->getTimezone();
        [$start, $isAllDay] = $this->parseDate($event['DTSTART'][0], $defaultTz);
        $duration = $this->eventDuration($event, $start, $isAllDay, $defaultTz);
        if ($duration === null) {
            return false; // événement ponctuel de durée nulle : ne bloque rien
        }

        $excluded = $this->excludedStarts($event, $defaultTz);

        foreach ($this->occurrenceStarts($event, $start, $slot, $duration) as $occurrenceStart) {
            if (isset($excluded[$occurrenceStart->format('Ymd\THis')])) {
                continue;
            }
            $occurrenceEnd = $occurrenceStart->add($duration);
            if ($occurrenceStart < $slot->endTime && $slot->startTime < $occurrenceEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{value: string, params: array<string, string>} $prop
     * @return array{0: DateTimeImmutable, 1: bool} [date, estJournéeEntière]
     */
    private function parseDate(array $prop, DateTimeZone $defaultTz): array
    {
        $value = trim($prop['value']);
        $isDateOnly = strtoupper($prop['params']['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value) === 1;

        if ($isDateOnly) {
            $date = DateTimeImmutable::createFromFormat('!Ymd', substr($value, 0, 8), $defaultTz);
            if ($date === false) {
                throw new InvalidArgumentException('Date iCal invalide : ' . $value);
            }
            return [$date, true];
        }

        if (str_ends_with($value, 'Z')) {
            $date = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $value, new DateTimeZone('UTC'));
        } else {
            $tz = $defaultTz;
            if (isset($prop['params']['TZID'])) {
                try {
                    $tz = new DateTimeZone($prop['params']['TZID']);
                } catch (\Throwable) {
                    $tz = $defaultTz; // TZID inconnu (ex. nom Windows) : on retombe sur le fuseau du créneau
                }
            }
            $date = DateTimeImmutable::createFromFormat('Ymd\THis', $value, $tz);
        }

        if ($date === false) {
            throw new InvalidArgumentException('Date-heure iCal invalide : ' . $value);
        }

        return [$date, false];
    }

    /**
     * @param array<string, array{value: string, params: array<string, string>}[]> $event
     */
    private function eventDuration(array $event, DateTimeImmutable $start, bool $isAllDay, DateTimeZone $defaultTz): ?DateInterval
    {
        if (isset($event['DTEND'][0])) {
            [$end] = $this->parseDate($event['DTEND'][0], $defaultTz);
            if ($end <= $start) {
                return null;
            }
            return $start->diff($end);
        }

        if (isset($event['DURATION'][0])) {
            $raw = trim($event['DURATION'][0]['value']);
            $negative = str_starts_with($raw, '-');
            $raw = ltrim($raw, '+-');
            // DateInterval ne gère pas les semaines combinées : PnW est converti en jours
            if (preg_match('/^P(\d+)W$/', $raw, $m)) {
                $raw = 'P' . ((int) $m[1] * 7) . 'D';
            }
            $interval = new DateInterval($raw);
            return $negative ? null : $interval;
        }

        // Sans DTEND ni DURATION : une journée entière dure 1 jour, un instant ne dure rien (RFC 5545 §3.6.1)
        return $isAllDay ? new DateInterval('P1D') : null;
    }

    /**
     * @param array<string, array{value: string, params: array<string, string>}[]> $event
     * @return array<string, true> débuts d'occurrences exclus, au format Ymd\THis (heure murale)
     */
    private function excludedStarts(array $event, DateTimeZone $defaultTz): array
    {
        $excluded = [];
        foreach ($event['EXDATE'] ?? [] as $prop) {
            foreach (explode(',', $prop['value']) as $value) {
                try {
                    [$date] = $this->parseDate(['value' => $value, 'params' => $prop['params']], $defaultTz);
                    $excluded[$date->format('Ymd\THis')] = true;
                } catch (\Throwable) {
                }
            }
        }
        return $excluded;
    }

    /**
     * Génère les débuts d'occurrences, jusqu'à la fin du créneau demandé (au-delà, rien ne peut chevaucher).
     *
     * @param array<string, array{value: string, params: array<string, string>}[]> $event
     * @return \Generator<DateTimeImmutable>
     */
    private function occurrenceStarts(array $event, DateTimeImmutable $start, TimeSlot $slot, DateInterval $duration): \Generator
    {
        $rule = $this->parseRule($event['RRULE'][0]['value'] ?? null);
        if ($rule === null) {
            yield $start;
            return;
        }

        $interval = $rule['interval'];
        $count = $rule['count'];
        $until = $rule['until'];
        $emitted = 0;

        // Règle ancienne sans COUNT : on saute directement aux périodes proches du créneau demandé,
        // avec une marge couvrant la durée de l'événement. Avec COUNT il faut tout compter depuis DTSTART.
        $first = 0;
        if ($count === null && in_array($rule['freq'], ['DAILY', 'WEEKLY'], true) && $slot->startTime > $start) {
            $daysToSlot = intdiv($slot->startTime->getTimestamp() - $start->getTimestamp(), 86400);
            $durationDays = (int) ceil(($start->add($duration)->getTimestamp() - $start->getTimestamp()) / 86400);
            $periodDays = $interval * ($rule['freq'] === 'WEEKLY' ? 7 : 1);
            $first = max(0, intdiv($daysToSlot - $durationDays - 7, $periodDays));
        }

        for ($i = $first; $i < $first + self::MAX_ITERATIONS; $i++) {
            $candidates = match ($rule['freq']) {
                'DAILY' => [$start->modify('+' . ($i * $interval) . ' days')],
                'MONTHLY' => [$start->modify('+' . ($i * $interval) . ' months')],
                'YEARLY' => [$start->modify('+' . ($i * $interval) . ' years')],
                default => $this->weeklyCandidates($start, $i * $interval, $rule['byday']),
            };

            foreach ($candidates as $candidate) {
                if ($candidate < $start) {
                    continue; // jours de la première semaine antérieurs à DTSTART
                }
                if ($until !== null && $candidate > $until) {
                    return;
                }
                if ($count !== null && $emitted >= $count) {
                    return;
                }
                if ($candidate >= $slot->endTime) {
                    return; // les occurrences sont croissantes : aucune suivante ne peut chevaucher
                }
                $emitted++;
                yield $candidate;
            }
        }
    }

    /**
     * @param int[] $byDay jours ISO (1 = lundi ... 7 = dimanche), vide = jour de DTSTART
     * @return DateTimeImmutable[] occurrences de la semaine décalée de $weeksOffset, triées
     */
    private function weeklyCandidates(DateTimeImmutable $start, int $weeksOffset, array $byDay): array
    {
        $days = $byDay === [] ? [(int) $start->format('N')] : $byDay;
        sort($days);

        $weekStart = $start->modify('monday this week')->modify('+' . $weeksOffset . ' weeks');
        $time = $start->format('H:i:s');

        $result = [];
        foreach ($days as $isoDay) {
            $result[] = $weekStart->modify('+' . ($isoDay - 1) . ' days')->modify($time);
        }
        return $result;
    }

    /**
     * @return array{freq: string, interval: int, count: ?int, until: ?DateTimeImmutable, byday: int[]}|null
     */
    private function parseRule(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $parts = [];
        foreach (explode(';', $raw) as $pair) {
            if (str_contains($pair, '=')) {
                [$k, $v] = explode('=', $pair, 2);
                $parts[strtoupper(trim($k))] = trim($v);
            }
        }

        $freq = strtoupper($parts['FREQ'] ?? '');
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return null;
        }

        $byDay = [];
        if (isset($parts['BYDAY'])) {
            if ($freq !== 'WEEKLY') {
                return null; // BYDAY hors WEEKLY (ex. "2e mardi du mois") non géré : traité comme non récurrent
            }
            foreach (explode(',', $parts['BYDAY']) as $d) {
                $code = strtoupper(substr(trim($d), -2));
                if (!isset(self::WEEKDAYS[$code])) {
                    return null;
                }
                $byDay[] = self::WEEKDAYS[$code];
            }
        }
        if (isset($parts['BYSETPOS']) || isset($parts['BYMONTHDAY']) || isset($parts['BYMONTH']) || isset($parts['BYYEARDAY'])) {
            return null;
        }

        $until = null;
        if (isset($parts['UNTIL'])) {
            try {
                [$until] = $this->parseDate(['value' => $parts['UNTIL'], 'params' => []], new DateTimeZone('UTC'));
                if (preg_match('/^\d{8}$/', $parts['UNTIL'])) {
                    $until = $until->setTime(23, 59, 59); // UNTIL en date seule : inclusif sur toute la journée
                }
            } catch (\Throwable) {
                $until = null;
            }
        }

        return [
            'freq' => $freq,
            'interval' => max(1, (int) ($parts['INTERVAL'] ?? 1)),
            'count' => isset($parts['COUNT']) ? max(0, (int) $parts['COUNT']) : null,
            'until' => $until,
            'byday' => $byDay,
        ];
    }
}
