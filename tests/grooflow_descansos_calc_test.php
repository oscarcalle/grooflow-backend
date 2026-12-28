<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/grooflow_descansos_calc.php';

function dm_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        throw new RuntimeException($msg);
    }
}

dm_assert(grooflow_dm_calendar_days('2026-01-10', '2026-01-14') === 5, 'Caso 1: 5 días');
$c2 = grooflow_dm_split_tramos(15, 7);
dm_assert($c2['empleador'] === 20 && $c2['desdeDia21'] === 2, 'Caso 2: 20 + 2');
$c3 = grooflow_dm_split_tramos(20, 4);
dm_assert($c3['desdeDia21'] === 4 && $c3['empleador'] === 20, 'Caso 3: 4 desde día 21');
$byYear = grooflow_dm_days_by_year([['start' => '2026-12-29', 'end' => '2027-01-03']]);
dm_assert(($byYear[2026] ?? 0) === 3 && ($byYear[2027] ?? 0) === 3, 'Caso 4: corte de año');
$unique = grooflow_dm_unique_days([
    ['start' => '2026-03-01', 'end' => '2026-03-05'],
    ['start' => '2026-03-03', 'end' => '2026-03-07'],
]);
dm_assert($unique === 7, 'Caso 5: no duplicar 3 días superpuestos');
dm_assert(grooflow_dm_unique_days([]) === 0, 'Caso 6: cita no suma días');
$c7 = grooflow_dm_split_tramos(20, 3);
dm_assert($c7['desdeDia21'] === 3, 'Caso 7: particular después de 20 días');
dm_assert(grooflow_dm_hours_late('2026-05-01', '2026-05-03 10:00:00') > 48, 'Caso 8: fuera de 48 horas');

echo "OK descansos calc\n";
