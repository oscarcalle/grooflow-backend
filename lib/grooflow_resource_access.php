<?php

declare(strict_types=1);

/** Resource policy used by bootstrap, KV, collections and paginated lists. */
function grooflow_resource_modules(string $key, bool $write = false): array
{
    return match ($key) {
        'data:transactions' => $write ? ['Transacciones'] : ['Transacciones', 'Dashboard', 'Analítica', 'Flujo de Caja', 'Estado de Resultados', 'Reportes'],
        // Lectura: Caja Chica necesita el catálogo para validar RUC/DNI al registrar gastos.
        // Escritura: sigue limitada a módulos que administran el directorio.
        'data:providers' => $write
            ? ['Proveedores', 'Compras', 'Honorarios', 'Tesorería']
            : ['Proveedores', 'Compras', 'Honorarios', 'Tesorería', 'Caja Chica'],
        'data:products' => ['Productos', 'Compras'],
        'data:supplierProducts' => ['Productos', 'Compras', 'Proveedores'],
        'data:requests', 'data:requisitions' => ['Compras'],
        'data:invoices' => ['Cuentas por Pagar', 'Tesorería'],
        'data:pettyCash', 'data:pettyCashMeta', 'data:pettyCashPrintCounters' => ['Caja Chica'],
        'data:feeReceipts' => ['Honorarios', 'Tesorería'],
        'data:fleet' => ['Gestión Vehicular'],
        'data:inventory' => ['Gestión de Inventario'],
        'data:chartOfAccounts' => ['Contabilidad'],
        'data:reconciliation' => ['Conciliación'],
        'settings:asistencia', 'data:asistencia-snapshots', 'data:asistencia-operational' => ['Asistencia', 'Recursos Humanos'],
        'settings:rrhh' => ['Recursos Humanos'],
        'settings:turnos' => ['Turnos'],
        'settings:accidentes-trabajo' => ['Accidentes de Trabajo'],
        'settings:entrega-uniformes' => ['Entrega de Uniformes'],
        'settings:marketing-eventos' => ['Marketing Eventos'],
        'data:treasuryUsdBalance', 'data:treasuryInvoices', 'data:treasuryBankBalance', 'data:treasuryPaidHistory', 'data:treasurySubscriptions', 'data:treasuryBankMovements' => ['Tesorería'],
        'data:monthlyClosures' => ['Reportes'],
        // Escritura no-admin: solo Contabilidad (bloque accounting). Admin bypasea antes.
        'settings:system' => $write ? ['Contabilidad'] : ['*'],
        'settings:config', 'settings:theme', 'settings:alertThresholds', 'data:sedes', 'settings:alertReadState' => $write ? ['Configuración'] : ['*'],
        'maintenance:transactionsClearedAt' => $write ? [] : ['*'],
        'data:users', 'data:roles' => ['Usuarios'],
        default => [],
    };
}

function grooflow_access_context(PDO $pdo): array
{
    static $cache = [];
    $row = api_current_user() ?? [];
    $id = (int) ($row['id'] ?? 0);
    if (!isset($cache[$id])) {
        $profile = grooflow_user_to_app($pdo, $row);
        $actions = [];
        foreach (grooflow_nivel_menu_for_nivel($pdo, (int) ($row['nivel_id'] ?? 0))['items'] as $item) {
            if (!empty($item['asignado']) && !empty($item['permisos']['ver'])) $actions[$item['modulo_key']] = $item['permisos'];
        }
        $cache[$id] = [
            'actions' => $actions,
            'id' => (string) $id,
            'admin' => grooflow_caller_is_admin($pdo),
            'allSedes' => !empty($profile['allSedes']),
            'sedes' => $profile['sedes'] ?? [],
            'permissions' => grooflow_menu_permissions_for_nivel($pdo, (int) ($row['nivel_id'] ?? 0)),
            'role' => (string) ($profile['role'] ?? ''),
            'nivelNombre' => (string) ($profile['nivelNombre'] ?? ''),
            'roleLabel' => (string) ($profile['roleLabel'] ?? ''),
        ];
    }
    return $cache[$id];
}

/** Normaliza texto para comparar nivel/rol (sin acentos). */
function grooflow_petty_cash_identity_blob(array $ctx): string
{
    $raw = strtolower(trim(
        (string) ($ctx['role'] ?? '') . ' ' .
        (string) ($ctx['nivelNombre'] ?? '') . ' ' .
        (string) ($ctx['roleLabel'] ?? '')
    ));
    $map = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'];

    return strtr($raw, $map);
}

/** Ve fondos de otros responsables (Auditoría, Contabilidad, Jefes, Gerencia). */
function grooflow_petty_cash_can_view_all(array $ctx): bool
{
    if (!empty($ctx['admin'])) return true;
    $role = strtolower(trim((string) ($ctx['role'] ?? '')));
    if (in_array($role, ['auditoria', 'admin', 'super_admin', 'manager'], true)) return true;
    $blob = grooflow_petty_cash_identity_blob($ctx);
    foreach (['auditor', 'auditoria', 'contabilidad', 'contador', 'contadur', 'jefes', 'jefe', 'gerencia', 'gerente', 'manager'] as $hint) {
        if ($hint !== '' && str_contains($blob, $hint)) return true;
    }
    $perms = $ctx['permissions'] ?? [];
    if (!empty($perms['Auditoría']) && !empty($perms['Caja Chica'])) return true;
    // Perfil Contabilidad (menú Gestión) aunque el nivel no traiga la palabra en el nombre.
    if (!empty($perms['Contabilidad'])) return true;

    return false;
}

/** Aprueba / dotación / refuerzo (Administrador, Auditoría y Gerencia). */
function grooflow_petty_cash_can_audit(array $ctx): bool
{
    if (!empty($ctx['admin'])) return true;
    $role = strtolower(trim((string) ($ctx['role'] ?? '')));
    if (in_array($role, ['auditoria', 'admin', 'super_admin', 'manager'], true)) return true;
    $blob = grooflow_petty_cash_identity_blob($ctx);
    foreach (['auditor', 'auditoria', 'gerencia', 'gerente', 'manager'] as $hint) {
        if (str_contains($blob, $hint)) return true;
    }
    $perms = $ctx['permissions'] ?? [];
    if (!empty($perms['Auditoría']) && !empty($perms['Caja Chica'])) return true;

    return false;
}

/**
 * Meta de caja chica (cierres / pre-cierres / dotaciones): no usa sede ni userId,
 * sino custodianId. Quien ve todos los fondos recibe el blob completo.
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $value
 * @return array<string, mixed>
 */
function grooflow_project_petty_cash_meta(array $ctx, array $value): array
{
    if (!empty($ctx['admin']) || grooflow_petty_cash_can_view_all($ctx)) {
        return $value;
    }
    $uid = (string) ($ctx['id'] ?? '');
    $out = $value;
    foreach (['weekClosures', 'weekPreClosures', 'fundDeliveries', 'weekReopens'] as $field) {
        if (!isset($value[$field]) || !is_array($value[$field])) {
            continue;
        }
        $out[$field] = array_values(array_filter(
            $value[$field],
            static function ($r) use ($uid) {
                if (!is_array($r)) {
                    return false;
                }
                $cid = trim((string) ($r['custodianId'] ?? ''));

                return $cid !== '' && $cid === $uid;
            }
        ));
    }

    return $out;
}

/**
 * @param list<mixed> $reopens
 * @return array<string, array<string, mixed>>
 */
function grooflow_petty_cash_reopen_index(array $reopens): array
{
    $out = [];
    foreach ($reopens as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = trim((string) ($row['custodianId'] ?? ''));
        $wk = trim((string) ($row['weekNumber'] ?? ''));
        if ($cid === '' || $wk === '') {
            continue;
        }
        $key = $cid . '|' . strtolower($wk);
        $prev = $out[$key] ?? null;
        if ($prev === null || strcmp((string) ($row['reopenedAt'] ?? ''), (string) ($prev['reopenedAt'] ?? '')) >= 0) {
            $out[$key] = $row;
        }
    }

    return $out;
}

function grooflow_petty_cash_find_reopen(array $reopenIndex, string $custodianId, string $weekNumber): ?array
{
    foreach ($reopenIndex as $reopen) {
        if (!is_array($reopen)) {
            continue;
        }
        if (trim((string) ($reopen['custodianId'] ?? '')) !== $custodianId) {
            continue;
        }
        if (grooflow_petty_cash_week_matches($weekNumber, (string) ($reopen['weekNumber'] ?? ''))) {
            return $reopen;
        }
    }

    return null;
}

/** Un cierre inferido no puede ganar a una reapertura explícita. */
function grooflow_petty_cash_reopen_wins_over_closure(array $reopen, array $closure): bool
{
    if (str_starts_with((string) ($closure['id'] ?? ''), 'recon-cl-')) {
        return true;
    }
    $reopenTs = strtotime((string) ($reopen['reopenedAt'] ?? ''));
    $closeTs = strtotime((string) ($closure['closedAt'] ?? ''));
    if ($reopenTs === false || $closeTs === false) {
        return true;
    }

    return $reopenTs >= $closeTs;
}

/**
 * Quita cierres cubiertos por una reapertura y descarta reaperturas ya superadas.
 *
 * @param array<string, mixed> $meta
 * @return array<string, mixed>
 */
function grooflow_apply_petty_cash_meta_tombstones(array $meta): array
{
    $closures = isset($meta['weekClosures']) && is_array($meta['weekClosures']) ? $meta['weekClosures'] : [];
    $reopens = isset($meta['weekReopens']) && is_array($meta['weekReopens']) ? $meta['weekReopens'] : [];
    $reopenIndex = grooflow_petty_cash_reopen_index($reopens);
    $keptClosures = [];
    foreach ($closures as $closure) {
        if (!is_array($closure)) {
            continue;
        }
        $cid = trim((string) ($closure['custodianId'] ?? ''));
        $wk = trim((string) ($closure['weekNumber'] ?? ''));
        $reopen = ($cid !== '' && $wk !== '')
            ? grooflow_petty_cash_find_reopen($reopenIndex, $cid, $wk)
            : null;
        if ($reopen !== null && grooflow_petty_cash_reopen_wins_over_closure($reopen, $closure)) {
            continue;
        }
        $keptClosures[] = $closure;
    }

    $keptReopens = [];
    foreach ($reopenIndex as $reopen) {
        $cid = trim((string) ($reopen['custodianId'] ?? ''));
        $wk = trim((string) ($reopen['weekNumber'] ?? ''));
        $stillClosed = false;
        foreach ($keptClosures as $closure) {
            if (trim((string) ($closure['custodianId'] ?? '')) !== $cid) {
                continue;
            }
            if (grooflow_petty_cash_week_matches((string) ($closure['weekNumber'] ?? ''), $wk)) {
                $stillClosed = true;
                break;
            }
        }
        if (!$stillClosed) {
            $keptReopens[] = $reopen;
        }
    }

    $meta['weekClosures'] = array_values($keptClosures);
    $meta['weekReopens'] = array_values($keptReopens);

    return $meta;
}

/**
 * Conserva reaperturas vigentes aunque otra sesión reenvíe el cierre inferido.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 * @return array<string, mixed>
 */
function grooflow_sanitize_petty_cash_meta_write(array $before, array $after): array
{
    $beforeReopens = grooflow_petty_cash_reopen_index(
        isset($before['weekReopens']) && is_array($before['weekReopens']) ? $before['weekReopens'] : []
    );
    $afterReopens = isset($after['weekReopens']) && is_array($after['weekReopens']) ? $after['weekReopens'] : [];
    $afterReopenIndex = grooflow_petty_cash_reopen_index($afterReopens);
    $afterClosures = isset($after['weekClosures']) && is_array($after['weekClosures']) ? $after['weekClosures'] : [];

    foreach ($beforeReopens as $reopen) {
        $cid = trim((string) ($reopen['custodianId'] ?? ''));
        $wk = trim((string) ($reopen['weekNumber'] ?? ''));
        if ($cid === '' || $wk === '') {
            continue;
        }
        if (grooflow_petty_cash_find_reopen($afterReopenIndex, $cid, $wk) !== null) {
            continue;
        }
        $explicitClose = false;
        foreach ($afterClosures as $closure) {
            if (!is_array($closure)) {
                continue;
            }
            if (trim((string) ($closure['custodianId'] ?? '')) !== $cid) {
                continue;
            }
            if (!grooflow_petty_cash_week_matches((string) ($closure['weekNumber'] ?? ''), $wk)) {
                continue;
            }
            if (str_starts_with((string) ($closure['id'] ?? ''), 'recon-cl-')) {
                continue;
            }
            if (!grooflow_petty_cash_reopen_wins_over_closure($reopen, $closure)) {
                $explicitClose = true;
                break;
            }
        }
        if (!$explicitClose) {
            $afterReopens[] = $reopen;
        }
    }

    $after['weekReopens'] = array_values($afterReopens);

    return grooflow_apply_petty_cash_meta_tombstones($after);
}

function grooflow_petty_cash_row_in_scope(array $ctx, array $row): bool
{
    if (grooflow_petty_cash_can_view_all($ctx)) {
        if (!empty($ctx['allSedes'])) return true;
        // Dotaciones / ingresos globales llegan sin sede. Si exigimos sede o userId
        // propios, los perfiles elevados (Auditoría/Gerencia/Contabilidad) no ven ni
        // pueden persistir esas líneas (write-gate compara projected vs incoming).
        $loc = '';
        foreach (['workSede', 'sede', 'location', 'branchId', 'homeBase', 'homeSede'] as $field) {
            if (isset($row[$field]) && is_string($row[$field]) && trim($row[$field]) !== '') {
                $loc = trim($row[$field]);
                break;
            }
        }
        if ($loc === '') {
            return true;
        }

        return in_array($loc, $ctx['sedes'] ?? [], true);
    }
    $uid = (string) ($ctx['id'] ?? '');
    $cid = trim((string) ($row['custodianId'] ?? ''));
    if ($cid !== '') return $cid === $uid;
    $owner = trim((string) ($row['userId'] ?? ''));

    return $owner !== '' && $owner === $uid;
}

/**
 * Impide que un responsable auto-apruebe o edite movimientos ajenos.
 *
 * @param list<array<string, mixed>> $before
 * @param list<array<string, mixed>> $after
 */
function grooflow_assert_petty_cash_write(array $ctx, array $before, array $after): void
{
    $byId = [];
    foreach ($before as $row) {
        if (is_array($row) && isset($row['id'])) $byId[(string) $row['id']] = $row;
    }
    $canAudit = grooflow_petty_cash_can_audit($ctx);
    $canViewAll = grooflow_petty_cash_can_view_all($ctx);
    $uid = (string) ($ctx['id'] ?? '');

    foreach ($after as $row) {
        if (!is_array($row)) continue;
        $id = (string) ($row['id'] ?? '');
        $prev = $byId[$id] ?? null;
        $cid = trim((string) ($row['custodianId'] ?? ($prev['custodianId'] ?? '')));
        if ($cid === '') $cid = trim((string) ($row['userId'] ?? ($prev['userId'] ?? '')));

        if (!$canViewAll && $cid !== '' && $cid !== $uid) {
            throw new RuntimeException('Sin permiso para modificar movimientos de otro responsable');
        }

        $prevStatus = is_array($prev) ? (string) ($prev['status'] ?? '') : '';
        $nextStatus = (string) ($row['status'] ?? '');
        if ($prevStatus !== $nextStatus && in_array($nextStatus, ['approved', 'rejected'], true) && !$canAudit) {
            throw new RuntimeException('Sin permiso para aprobar o rechazar movimientos de caja chica');
        }
        if (
            !$canAudit
            && is_array($prev)
            && in_array($prevStatus, ['approved', 'rejected'], true)
        ) {
            $lockedFields = [
                'status', 'amount', 'type', 'date', 'description',
                'voucherNumber', 'voucherType', 'provider', 'providerRuc',
                'category', 'accountingAccount', 'costCenterId', 'weekNumber', 'currency',
            ];
            foreach ($lockedFields as $lf) {
                if (($prev[$lf] ?? null) != ($row[$lf] ?? null)) {
                    throw new RuntimeException('Sin permiso para alterar un movimiento ya auditado');
                }
            }
        }
    }
}

/** Normaliza weekNumber a clave comparable (YYYY-Www o legado numérico). */
function grooflow_petty_cash_week_sort_key(string $raw): int
{
    $text = trim($raw);
    if (preg_match('/^(\d{4})-W(\d{1,2})$/i', $text, $m)) {
        return ((int) $m[1]) * 100 + (int) $m[2];
    }
    if (preg_match('/^\d{1,2}$/', $text)) {
        return (int) $text;
    }

    return 0;
}

function grooflow_petty_cash_week_matches(string $a, string $b): bool
{
    $a = trim($a);
    $b = trim($b);
    if ($a === '' || $b === '') {
        return false;
    }
    if (strcasecmp($a, $b) === 0) {
        return true;
    }
    // Legado numérico vs canónico: comparar solo número de semana.
    $wa = preg_match('/^(?:\d{4}-W)?(\d{1,2})$/i', $a, $ma) ? (int) $ma[1] : null;
    $wb = preg_match('/^(?:\d{4}-W)?(\d{1,2})$/i', $b, $mb) ? (int) $mb[1] : null;
    if ($wa === null || $wb === null) {
        return false;
    }
    $aCanon = (bool) preg_match('/^\d{4}-W\d{1,2}$/i', $a);
    $bCanon = (bool) preg_match('/^\d{4}-W\d{1,2}$/i', $b);
    if ($aCanon && $bCanon) {
        return strcasecmp($a, $b) === 0;
    }

    return $wa === $wb;
}

/**
 * Índice custodianId|week → cierre.
 *
 * @param list<array<string, mixed>> $closures
 * @return array<string, array<string, mixed>>
 */
function grooflow_petty_cash_closure_index(array $closures): array
{
    $out = [];
    foreach ($closures as $c) {
        if (!is_array($c)) {
            continue;
        }
        $cid = trim((string) ($c['custodianId'] ?? ''));
        $wk = trim((string) ($c['weekNumber'] ?? ''));
        if ($cid === '' || $wk === '') {
            continue;
        }
        $out[$cid . '|' . strtolower($wk)] = $c;
    }

    return $out;
}

/**
 * Solo admin puede quitar cierres. Si quita uno, no debe quedar cierre posterior del mismo custodio.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 */
function grooflow_assert_petty_cash_meta_write(array $ctx, array $before, array $after): void
{
    $canAudit = grooflow_petty_cash_can_audit($ctx);
    if (!$canAudit) {
        $beforeDeliveries = isset($before['fundDeliveries']) && is_array($before['fundDeliveries'])
            ? $before['fundDeliveries']
            : [];
        $afterDeliveries = isset($after['fundDeliveries']) && is_array($after['fundDeliveries'])
            ? $after['fundDeliveries']
            : [];
        if ($beforeDeliveries != $afterDeliveries) {
            throw new RuntimeException('Sin permiso para modificar entregas de fondo de caja chica');
        }
        $beforePre = isset($before['weekPreClosures']) && is_array($before['weekPreClosures'])
            ? $before['weekPreClosures']
            : [];
        $afterPre = isset($after['weekPreClosures']) && is_array($after['weekPreClosures'])
            ? $after['weekPreClosures']
            : [];
        if (count($afterPre) < count($beforePre)) {
            throw new RuntimeException('Sin permiso para eliminar pre-cierres de caja chica');
        }
    }

    $beforeClosures = isset($before['weekClosures']) && is_array($before['weekClosures'])
        ? $before['weekClosures']
        : [];
    $afterClosures = isset($after['weekClosures']) && is_array($after['weekClosures'])
        ? $after['weekClosures']
        : [];
    $beforeDeliveries = isset($before['fundDeliveries']) && is_array($before['fundDeliveries'])
        ? $before['fundDeliveries']
        : [];
    $afterDeliveries = isset($after['fundDeliveries']) && is_array($after['fundDeliveries'])
        ? $after['fundDeliveries']
        : [];
    $afterReopens = isset($after['weekReopens']) && is_array($after['weekReopens'])
        ? $after['weekReopens']
        : [];
    $hadHistory = count($beforeClosures) > 0 || count($beforeDeliveries) > 0;
    $wipedHistory = count($afterClosures) === 0 && count($afterDeliveries) === 0;
    if ($hadHistory && $wipedHistory && count($afterReopens) > 0) {
        throw new RuntimeException(
            'No se puede guardar una reapertura vaciando cierres y dotaciones de caja chica.'
        );
    }
    $beforeIdx = grooflow_petty_cash_closure_index($beforeClosures);
    $afterIdx = grooflow_petty_cash_closure_index($afterClosures);
    $removed = [];
    foreach ($beforeIdx as $key => $row) {
        if (!isset($afterIdx[$key])) {
            $removed[] = $row;
        }
    }
    if ($removed === []) {
        return;
    }
    if (empty($ctx['admin'])) {
        throw new RuntimeException('Solo el administrador de sistema puede revertir un cierre de semana');
    }
    foreach ($removed as $row) {
        $cid = trim((string) ($row['custodianId'] ?? ''));
        $wk = trim((string) ($row['weekNumber'] ?? ''));
        $sort = grooflow_petty_cash_week_sort_key($wk);
        foreach ($afterClosures as $other) {
            if (!is_array($other)) {
                continue;
            }
            if (trim((string) ($other['custodianId'] ?? '')) !== $cid) {
                continue;
            }
            $otherWk = trim((string) ($other['weekNumber'] ?? ''));
            if (grooflow_petty_cash_week_matches($otherWk, $wk)) {
                continue;
            }
            if (grooflow_petty_cash_week_sort_key($otherWk) > $sort) {
                throw new RuntimeException(
                    'No se puede revertir el cierre: hay semanas posteriores ya cerradas. Revierta primero la más reciente.'
                );
            }
        }
    }
}

/**
 * Compara campos operativos de un movimiento (ignora ruido de fechas ISO / timezone
 * al re-serializar desde el navegador).
 */
function grooflow_petty_cash_row_materially_equal(array $a, array $b): bool
{
    $keys = [
        'amount', 'amountBI', 'igv', 'igvRate', 'amountExempt', 'status', 'type',
        'weekNumber', 'custodianId', 'userId', 'category', 'description', 'providerName',
        'docNumber', 'docSeries', 'voucherNumber', 'receiptNumber', 'receiptType', 'docType',
        'location', 'area', 'isExtraExpense', 'accountingAccount', 'hasReceiptPhoto',
        'requester',
    ];
    foreach ($keys as $key) {
        $va = $a[$key] ?? null;
        $vb = $b[$key] ?? null;
        if (is_bool($va) || is_bool($vb)) {
            if ((bool) $va !== (bool) $vb) {
                return false;
            }
            continue;
        }
        if (is_numeric($va) && is_numeric($vb)) {
            if (abs((float) $va - (float) $vb) > 0.009) {
                return false;
            }
            continue;
        }
        $sa = is_scalar($va) || $va === null ? trim((string) ($va ?? '')) : json_encode($va);
        $sb = is_scalar($vb) || $vb === null ? trim((string) ($vb ?? '')) : json_encode($vb);
        if ($sa !== $sb) {
            return false;
        }
    }

    return true;
}

/**
 * Impide modificar movimientos de una semana ya cerrada (hay que revertir el cierre antes).
 * No usa json_encode completo: las fechas rehidratadas en el FE cambian el ISO y
 * provocaban falsos positivos que bloqueaban cualquier alta nueva.
 *
 * @param list<array<string, mixed>> $before
 * @param list<array<string, mixed>> $after
 * @param list<array<string, mixed>> $closures
 */
function grooflow_assert_petty_cash_not_in_closed_week(
    array $before,
    array $after,
    array $closures
): void {
    if ($closures === []) {
        return;
    }
    $closed = [];
    foreach ($closures as $c) {
        if (!is_array($c)) {
            continue;
        }
        $cid = trim((string) ($c['custodianId'] ?? ''));
        $wk = trim((string) ($c['weekNumber'] ?? ''));
        if ($cid === '' || $wk === '') {
            continue;
        }
        $closed[] = [$cid, $wk];
    }
    $isClosed = static function (string $cid, string $wk) use ($closed): bool {
        foreach ($closed as [$cCid, $cWk]) {
            if ($cCid === $cid && grooflow_petty_cash_week_matches($cWk, $wk)) {
                return true;
            }
        }

        return false;
    };

    $byId = [];
    foreach ($before as $row) {
        if (is_array($row) && isset($row['id'])) {
            $byId[(string) $row['id']] = $row;
        }
    }
    $afterIds = [];
    foreach ($after as $row) {
        if (!is_array($row) || !isset($row['id'])) {
            continue;
        }
        $id = (string) $row['id'];
        $afterIds[$id] = true;
        $prev = $byId[$id] ?? null;
        if (is_array($prev) && grooflow_petty_cash_row_materially_equal($prev, $row)) {
            continue;
        }
        $cid = trim((string) ($row['custodianId'] ?? ($prev['custodianId'] ?? '')));
        if ($cid === '') {
            $cid = trim((string) ($row['userId'] ?? ($prev['userId'] ?? '')));
        }
        $wk = trim((string) ($row['weekNumber'] ?? ($prev['weekNumber'] ?? '')));
        if ($cid !== '' && $wk !== '' && $isClosed($cid, $wk)) {
            throw new RuntimeException(
                'La semana está cerrada. Un administrador debe revertir el cierre antes de modificar movimientos.'
            );
        }
    }
    foreach ($byId as $id => $prev) {
        if (isset($afterIds[$id])) {
            continue;
        }
        $cid = trim((string) ($prev['custodianId'] ?? ''));
        if ($cid === '') {
            $cid = trim((string) ($prev['userId'] ?? ''));
        }
        $wk = trim((string) ($prev['weekNumber'] ?? ''));
        if ($cid !== '' && $wk !== '' && $isClosed($cid, $wk)) {
            throw new RuntimeException(
                'La semana está cerrada. Un administrador debe revertir el cierre antes de modificar movimientos.'
            );
        }
    }
}

/**
 * Une correlativos de recibo/planilla de caja chica.
 * Conserva series no vacías del incoming y nunca reduce el siguiente número.
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $incoming
 * @return array{simpleReceiptSerie: string, simpleReceiptNext: int, mobilitySerie: string, mobilityNext: int}
 */
function grooflow_merge_petty_cash_print_counters(array $existing, array $incoming): array
{
    $serie = static function (array $a, array $b, string $key, string $fallback): string {
        $next = trim((string) ($b[$key] ?? ''));
        if ($next !== '') {
            return $next;
        }
        $prev = trim((string) ($a[$key] ?? ''));

        return $prev !== '' ? $prev : $fallback;
    };
    $nextNum = static function (array $a, array $b, string $key): int {
        $prev = (int) ($a[$key] ?? 1);
        $curr = (int) ($b[$key] ?? 1);

        return max(1, $prev, $curr);
    };

    return [
        'simpleReceiptSerie' => $serie($existing, $incoming, 'simpleReceiptSerie', 'RCC'),
        'simpleReceiptNext' => $nextNum($existing, $incoming, 'simpleReceiptNext'),
        'mobilitySerie' => $serie($existing, $incoming, 'mobilitySerie', 'MOV'),
        'mobilityNext' => $nextNum($existing, $incoming, 'mobilityNext'),
    ];
}

function grooflow_resource_allowed(array $ctx, string $key, bool $write = false): bool
{
    if (!empty($ctx['admin'])) return true;
    // User/role administration must never be inferred from a menu assignment.
    if (in_array($key, ['data:users', 'data:roles'], true)) return !$write;
    // Catálogos globales solo admin (salvo Asistencia / enlaces contables).
    if ($write && $key === 'settings:system') {
        // Contabilidad puede persistir solo el bloque `accounting` (ver grooflow_write_resource).
        return grooflow_caller_can_write_accounting_settings($ctx);
    }
    if ($write && in_array($key, ['settings:rrhh', 'data:sedes'], true)) return false;
    if ($write && $key === 'settings:asistencia') {
        return grooflow_caller_can_write_asistencia_settings($ctx);
    }
    foreach (grooflow_resource_modules($key, $write) as $module) {
        if ($module === '*' || ($ctx['permissions'][$module] ?? false) === true) return true;
    }
    return false;
}

/** Contabilidad con alta/edición/config puede guardar enlaces de plan de cuentas. */
function grooflow_caller_can_write_accounting_settings(array $ctx): bool
{
    if (($ctx['permissions']['Contabilidad'] ?? false) !== true) {
        return false;
    }
    $actions = $ctx['actions']['Contabilidad'] ?? null;
    if (! is_array($actions)) {
        return true;
    }
    foreach (['editar', 'agregar', 'configurar'] as $action) {
        if (! empty($actions[$action])) {
            return true;
        }
    }

    return false;
}

/** Gerencia / RRHH con Asistencia pueden persistir organigrama, sede y staff. */
function grooflow_caller_can_write_asistencia_settings(array $ctx): bool
{
    foreach (['Asistencia', 'Recursos Humanos'] as $module) {
        if (($ctx['permissions'][$module] ?? false) !== true) {
            continue;
        }
        $actions = $ctx['actions'][$module] ?? null;
        if (! is_array($actions)) {
            // Módulo asignado sin mapa de acciones → permitir (compat perfiles legacy).
            return true;
        }
        foreach (['editar', 'agregar', 'configurar', 'eliminar'] as $action) {
            if (! empty($actions[$action])) {
                return true;
            }
        }
    }

    return false;
}

function grooflow_assert_resource(PDO $pdo, string $key, bool $write = false): void
{
    if (!grooflow_resource_allowed(grooflow_access_context($pdo), $key, $write)) {
        throw new RuntimeException('Sin permiso para ' . ($write ? 'modificar ' : 'consultar ') . $key);
    }
}

function grooflow_assert_module(PDO $pdo, array $modules): void
{
    $ctx = grooflow_access_context($pdo);
    if ($ctx['admin']) return;
    foreach ($modules as $module) {
        if (($ctx['permissions'][$module] ?? false) === true) return;
    }
    throw new RuntimeException('Sin permiso para esta operación');
}

/**
 * Como grooflow_assert_module, pero exige una acción de escritura explícita
 * (según el método HTTP) en al menos uno de los módulos. Tener el módulo solo
 * con «ver» ya no permite mutar.
 *
 * @param list<string> $modules
 */
function grooflow_assert_module_write(PDO $pdo, array $modules, string $method): void
{
    if (!grooflow_module_write_allowed(grooflow_access_context($pdo), $modules, $method)) {
        throw new RuntimeException('Sin permiso de escritura para esta operación');
    }
}

/** @param list<string> $modules */
function grooflow_module_write_allowed(array $ctx, array $modules, string $method): bool
{
    if (!empty($ctx['admin'])) return true;
    $method = strtoupper($method);
    $accepted = match ($method) {
        'DELETE' => ['eliminar', 'configurar'],
        'PUT', 'PATCH' => ['editar', 'configurar'],
        default => ['agregar', 'editar', 'configurar'],
    };
    foreach ($modules as $module) {
        $perms = $ctx['actions'][$module] ?? [];
        foreach ($accepted as $action) {
            if (!empty($perms[$action])) return true;
        }
    }
    return false;
}

function grooflow_row_in_scope(array $ctx, array $row): bool
{
    if (!empty($ctx['admin']) || !empty($ctx['allSedes'])) return true;
    // Work location is authoritative for an inter-branch assignment.
    foreach (['workSede', 'sede', 'location', 'branchId', 'homeBase', 'homeSede'] as $field) {
        if (isset($row[$field]) && is_string($row[$field]) && trim($row[$field]) !== '') {
            return in_array(trim($row[$field]), $ctx['sedes'], true);
        }
    }
    return isset($row['userId']) && (string) $row['userId'] === $ctx['id'];
}

/** Scope records before counting, searching or paging; global catalogues are explicit. */
function grooflow_project_resource(array $ctx, string $key, mixed $value): mixed
{
    if ($ctx['admin']) return $value;
    if ($key === 'data:users') {
        // Elevados de caja chica necesitan el directorio para elegir responsables.
        if (grooflow_petty_cash_can_view_all($ctx)) return $value;

        return array_values(array_filter(is_array($value) ? $value : [], fn ($u) => (string) ($u['id'] ?? '') === $ctx['id']));
    }
    if ($key === 'data:roles') return $value; // Permission definitions contain no credentials.
    if (str_starts_with($key, 'settings:')) $value = grooflow_redact_secret_fields($value);
    // Catálogos y ajustes globales compartidos (no filtrar por sede).
    // settings:system incluye providers.categories/areas usados en Proveedores por todos los perfiles.
    if ($ctx['allSedes'] || in_array($key, [
        'data:treasuryBankBalance',
        'data:treasuryUsdBalance',
        'data:providers',
        'data:products',
        'data:chartOfAccounts',
        'data:pettyCashPrintCounters',
        'settings:config',
        'settings:system',
        'settings:asistencia',
        'settings:theme',
        'settings:alertThresholds',
        'settings:alertReadState',
    ], true)) {
        return $value;
    }
    if ($key === 'data:sedes') return array_values(array_filter(is_array($value) ? $value : [], fn ($s) => in_array(is_string($s) ? $s : ($s['name'] ?? $s['nombre'] ?? ''), $ctx['sedes'], true)));
    if (!is_array($value)) return null;
    if ($key === 'data:fleet' || $key === 'data:inventory') {
        $main = $key === 'data:fleet' ? 'vehicles' : 'equipment';
        $ref = $key === 'data:fleet' ? 'vehicleId' : 'equipmentId';
        $rows = array_values(array_filter($value[$main] ?? [], fn ($r) => grooflow_row_in_scope($ctx, $r)));
        $ids = array_column($rows, 'id');
        $out = $value;
        $out[$main] = $rows;
        foreach (['maintenance', 'fuelEntries', 'inspections'] as $field) {
            if (isset($value[$field])) $out[$field] = array_values(array_filter($value[$field], fn ($r) => in_array($r[$ref] ?? null, $ids, true)));
        }
        return $out;
    }
    if ($key === 'data:pettyCash' && array_is_list($value)) {
        return array_values(array_filter($value, fn ($r) => is_array($r) && grooflow_petty_cash_row_in_scope($ctx, $r)));
    }
    if ($key === 'data:pettyCashMeta') {
        $meta = is_array($value) ? grooflow_apply_petty_cash_meta_tombstones($value) : [];

        return grooflow_project_petty_cash_meta($ctx, $meta);
    }
    if (array_is_list($value)) return array_values(array_filter($value, fn ($r) => is_array($r) && grooflow_row_in_scope($ctx, $r)));
    // Object datasets: expose scoped record arrays only; credentials and global settings stay server-owned.
    $out = [];
    foreach ($value as $field => $child) {
        if (is_array($child) && array_is_list($child)) {
            $out[$field] = array_values(array_filter($child, fn ($r) => is_array($r) && grooflow_row_in_scope($ctx, $r)));
        } elseif (is_array($child) && in_array((string) $field, $ctx['sedes'], true)) {
            $out[$field] = $child;
        }
    }
    return $out;
}

/** Merge a scoped replacement without deleting or overwriting another branch. */
function grooflow_merge_scoped(array $full, array $visible, array $incoming): array
{
    if (array_is_list($full) && array_is_list($incoming)) {
        $visibleIds = array_map(fn ($r) => (string) ($r['id'] ?? ''), $visible);
        $hidden = array_values(array_filter($full, fn ($r) => !in_array((string) ($r['id'] ?? ''), $visibleIds, true)));
        $hiddenIds = array_map(fn ($r) => (string) ($r['id'] ?? ''), $hidden);
        foreach ($incoming as $row) {
            if (in_array((string) ($row['id'] ?? ''), $hiddenIds, true)) throw new RuntimeException('Sin permiso para sobrescribir un registro de otra sede');
        }
        return [...$hidden, ...$incoming];
    }
    $out = $full;
    foreach ($incoming as $field => $child) {
        if (!array_key_exists($field, $visible)) throw new RuntimeException('Sin permiso para modificar el campo ' . $field);
        if (is_array($child) && is_array($full[$field] ?? null)) {
            $out[$field] = grooflow_merge_scoped($full[$field], $visible[$field], $child);
        } elseif ($child !== $visible[$field]) {
            throw new RuntimeException('Sin permiso para modificar configuración compartida');
        }
    }
    return $out;
}

/**
 * ¿El contexto de acceso permite la acción CRUD sobre la clave KV?
 * Usado por grooflow_assert_resource_action (y tests).
 */
function grooflow_resource_action_allowed(array $ctx, string $key, string $action): bool
{
    if (!empty($ctx['admin'])) {
        return true;
    }
    foreach (grooflow_resource_modules($key, $action !== 'ver') as $module) {
        if (($ctx['actions'][$module][$action] ?? false) === true) {
            return true;
        }
        // Configurar sede/organigrama implica poder editar el blob de Asistencia.
        if (
            $action === 'editar'
            && $key === 'settings:asistencia'
            && (($ctx['actions'][$module]['configurar'] ?? false) === true)
        ) {
            return true;
        }
        // Contabilidad: configurar/editar enlaces de plan de cuentas en settings:system.
        if (
            $action === 'editar'
            && $key === 'settings:system'
            && $module === 'Contabilidad'
            && (
                ($ctx['actions'][$module]['configurar'] ?? false) === true
                || ($ctx['actions'][$module]['editar'] ?? false) === true
                || ($ctx['actions'][$module]['agregar'] ?? false) === true
            )
        ) {
            return true;
        }
        // Alta operativa (checklist, mant., combustible / movimientos de inventario)
        // siempre actualiza la ficha padre (km, última inspección, estado…). Quien puede
        // «agregar» debe poder completar ese guardado sin tener «editar» de maestro.
        // Caja chica: al registrar un gasto el FE reenvía toda la lista; el ruido de fechas
        // marca filas previas como «editar» aunque solo se agregó una.
        if (
            $action === 'editar'
            && in_array($key, ['data:fleet', 'data:inventory', 'data:pettyCash'], true)
            && (($ctx['actions'][$module]['agregar'] ?? false) === true)
        ) {
            return true;
        }
    }

    return false;
}

function grooflow_assert_resource_action(PDO $pdo, string $key, string $action): void
{
    if (!grooflow_resource_action_allowed(grooflow_access_context($pdo), $key, $action)) {
        throw new RuntimeException('Sin permiso para la acción ' . $action);
    }
}

function grooflow_required_actions(mixed $before, mixed $after): array
{
    if (! is_array($before) || ! is_array($after)) {
        return ['editar'];
    }

    // Listas de registros (transacciones, ítems, vehículos, …).
    if (array_is_list($before) && array_is_list($after)) {
        $old = [];
        $new = [];
        $actions = [];
        foreach ($before as $r) {
            $old[(string) ($r['id'] ?? '')] = $r;
        }
        foreach ($after as $r) {
            $new[(string) ($r['id'] ?? '')] = $r;
        }
        foreach ($new as $id => $r) {
            if (! isset($old[$id])) {
                $actions[] = 'agregar';
            } elseif ($old[$id] != $r) {
                $actions[] = 'editar';
            }
        }
        foreach ($old as $id => $_) {
            if (! isset($new[$id])) {
                $actions[] = 'eliminar';
            }
        }

        return array_values(array_unique($actions));
    }

    // Objetos anidados (data:fleet, data:inventory, …): derivar CRUD de listas hijas.
    $actions = [];
    $keys = array_unique([...array_keys($before), ...array_keys($after)]);
    foreach ($keys as $key) {
        $b = $before[$key] ?? null;
        $a = $after[$key] ?? null;
        if (is_array($b) && is_array($a) && array_is_list($b) && array_is_list($a)) {
            $actions = array_merge($actions, grooflow_required_actions($b, $a));
        } elseif ($b != $a) {
            $actions[] = 'editar';
        }
    }

    return array_values(array_unique($actions));
}
