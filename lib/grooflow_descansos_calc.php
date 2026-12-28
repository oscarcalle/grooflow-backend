<?php

declare(strict_types=1);

/**
 * Cálculos de incapacidad: días calendario únicos, corte anual y tramo EsSalud.
 * Las citas médicas no entran en estos acumulados.
 */

function grooflow_dm_parse_date(string $raw): ?DateTimeImmutable
{
    $raw = trim($raw);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $raw);

    return $dt instanceof DateTimeImmutable ? $dt : null;
}

/** Días calendario inclusivos. */
function grooflow_dm_calendar_days(string $start, string $end): int
{
    $a = grooflow_dm_parse_date($start);
    $b = grooflow_dm_parse_date($end);
    if (!$a || !$b || $b < $a) {
        return 0;
    }

    return (int) $a->diff($b)->days + 1;
}

/**
 * @param list<array{start:string,end:string}> $periods
 * @return list<array{start:string,end:string}>
 */
function grooflow_dm_merge_periods(array $periods): array
{
    $norm = [];
    foreach ($periods as $p) {
        $start = (string) ($p['start'] ?? '');
        $end = (string) ($p['end'] ?? '');
        if (grooflow_dm_calendar_days($start, $end) <= 0) {
            continue;
        }
        $norm[] = ['start' => $start, 'end' => $end];
    }
    usort($norm, static fn ($x, $y) => strcmp($x['start'], $y['start']));
    $merged = [];
    foreach ($norm as $p) {
        if ($merged === []) {
            $merged[] = $p;
            continue;
        }
        $last = count($merged) - 1;
        $nextDay = grooflow_dm_parse_date($merged[$last]['end'])?->modify('+1 day')?->format('Y-m-d');
        if ($nextDay !== null && $p['start'] <= $nextDay) {
            if ($p['end'] > $merged[$last]['end']) {
                $merged[$last]['end'] = $p['end'];
            }
            continue;
        }
        $merged[] = $p;
    }

    return $merged;
}

/**
 * @param list<array{start:string,end:string}> $periods
 */
function grooflow_dm_unique_days(array $periods): int
{
    $days = 0;
    foreach (grooflow_dm_merge_periods($periods) as $p) {
        $days += grooflow_dm_calendar_days($p['start'], $p['end']);
    }

    return $days;
}

/**
 * @param list<array{start:string,end:string}> $periods
 * @return array<int,int> year => unique days
 */
function grooflow_dm_days_by_year(array $periods): array
{
    $out = [];
    foreach (grooflow_dm_merge_periods($periods) as $p) {
        $cursor = grooflow_dm_parse_date($p['start']);
        $end = grooflow_dm_parse_date($p['end']);
        if (!$cursor || !$end) {
            continue;
        }
        while ($cursor <= $end) {
            $year = (int) $cursor->format('Y');
            $out[$year] = ($out[$year] ?? 0) + 1;
            $cursor = $cursor->modify('+1 day');
        }
    }
    ksort($out);

    return $out;
}

/**
 * @return array{total:int,empleador:int,desdeDia21:int,antes:int,nuevos:int}
 */
function grooflow_dm_split_tramos(int $daysBefore, int $newDays, int $employerCap = 20): array
{
    $before = max(0, $daysBefore);
    $added = max(0, $newDays);
    $total = $before + $added;
    $empleador = min($employerCap, $total);
    $desde21 = max(0, $total - $employerCap);

    return [
        'antes' => $before,
        'nuevos' => $added,
        'total' => $total,
        'empleador' => $empleador,
        'desdeDia21' => $desde21,
    ];
}

function grooflow_dm_periods_overlap(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
{
    return $aStart <= $bEnd && $bStart <= $aEnd;
}

function grooflow_dm_hours_late(string $startDate, string $registeredAt): float
{
    $start = grooflow_dm_parse_date($startDate);
    if (!$start) {
        return 0;
    }
    $reg = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($registeredAt, 0, 19))
        ?: DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $registeredAt);
    if (!$reg) {
        $reg = new DateTimeImmutable($registeredAt);
    }
    $startAt = $start->setTime(0, 0, 0);
    $diff = $reg->getTimestamp() - $startAt->getTimestamp();

    return $diff / 3600;
}
