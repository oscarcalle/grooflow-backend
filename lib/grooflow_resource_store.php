<?php

declare(strict_types=1);

class GrooflowConflict extends RuntimeException {}
class GrooflowValidation extends InvalidArgumentException
{
    public function __construct(public array $errors) { parent::__construct('Revisa los campos indicados'); }
}

function grooflow_revision(mixed $value): string
{
    return hash('sha256', grooflow_json_encode($value));
}

function grooflow_lock_name(PDO $pdo, string $lockKey): string
{
    static $dbName = null;
    if ($dbName === null) {
        try {
            $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: 'gf');
        } catch (Throwable) {
            $dbName = 'gf';
        }
    }
    $raw = 'gf:' . $dbName . ':' . $lockKey;
    if (strlen($raw) <= 64) {
        return $raw;
    }

    return 'gf:' . substr(hash('sha256', $raw), 0, 48);
}

/**
 * Ejecuta `$work` de forma atómica serializando únicamente por `$lockKey`
 * (mediante MySQL GET_LOCK por recurso, con fallback al lock de fila).
 * Así, guardar `data:inventory` no bloquea a usuarios que guardan `data:pettyCash` u otros módulos.
 */
function grooflow_atomic(PDO $pdo, callable $work, string $lockKey = 'global'): mixed
{
    if ($pdo->inTransaction()) {
        return $work();
    }
    $advisoryName = grooflow_lock_name($pdo, $lockKey);
    $acquiredAdvisory = false;
    try {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 15)');
        $st->execute([$advisoryName]);
        $got = $st->fetchColumn();
        if ($got === 0 || $got === '0') {
            throw new GrooflowConflict('Otro usuario está guardando este módulo. Intenta nuevamente en unos segundos.');
        }
        $acquiredAdvisory = ($got === 1 || $got === '1');
    } catch (GrooflowConflict $e) {
        throw $e;
    } catch (Throwable) {
        $acquiredAdvisory = false;
    }

    $pdo->beginTransaction();
    try {
        if (! $acquiredAdvisory) {
            $pdo->query('SELECT id FROM grooflow_write_lock WHERE id = 1 FOR UPDATE')->fetchColumn();
        }
        $result = $work();
        // MySQL hace commit implícito con DDL (CREATE/ALTER). No llamar commit() si ya no hay TX.
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }

        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        if ($acquiredAdvisory) {
            try {
                $rel = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $rel->execute([$advisoryName]);
            } catch (Throwable) {
                /* noop: el lock se libera automáticamente al cerrar la conexión */
            }
        }
    }
}

function grooflow_validate_resource(string $key, mixed $value): void
{
    $errors = [];
    if (in_array($key, ['data:treasuryBankBalance', 'data:treasuryUsdBalance'], true)) {
        // Accept numeric (legacy) or object {PEN: number, USD: number}
        $isNumeric = is_numeric($value) && is_finite((float) $value);
        $isMultiCurrency = is_array($value) && !array_is_list($value)
            && array_key_exists('PEN', $value) && array_key_exists('USD', $value)
            && is_numeric($value['PEN']) && is_numeric($value['USD']);
        if (!$isNumeric && !$isMultiCurrency) $errors['value'] = 'Saldo inválido (número o {PEN, USD})';
    } elseif (str_starts_with($key, 'data:') && !in_array($key, ['data:monthlyClosures'], true) && !is_array($value)) {
        $errors['value'] = 'Se esperaba una lista o dataset';
    }
    if (in_array($key, ['data:fleet', 'data:inventory'], true)) {
        $main = $key === 'data:fleet' ? 'vehicles' : 'equipment';
        if (!is_array($value) || !isset($value[$main]) || !is_array($value[$main]) || !array_is_list($value[$main])) $errors[$main] = 'Lista obligatoria';
    }
    $lists = is_array($value) && array_is_list($value) ? ['value' => $value] : [];
    if (in_array($key, ['data:fleet', 'data:inventory'], true) && is_array($value)) {
        foreach ($value as $f => $rows) if (is_array($rows) && array_is_list($rows)) $lists[$f] = $rows;
    }
    foreach ($lists as $field => $rows) {
        $ids = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors["$field.$i"] = 'Registro inválido'; continue; }
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '' || isset($ids[$id])) $errors["$field.$i.id"] = 'Identificador obligatorio y único';
            $ids[$id] = true;
            foreach (['amount', 'laborCost', 'partsCost', 'quantity'] as $n) {
                if (isset($row[$n]) && (!is_numeric($row[$n]) || !is_finite((float) $row[$n]) || (float) $row[$n] < 0)) $errors["$field.$i.$n"] = 'Debe ser un número no negativo';
            }
            if ($key === 'data:transactions') {
                if (!isset($row['amount']) || (float) $row['amount'] <= 0) $errors["$field.$i.amount"] = 'Importe mayor que cero';
                if (!in_array($row['type'] ?? '', ['income', 'expense'], true)) $errors["$field.$i.type"] = 'Tipo inválido';
                if (trim((string) ($row['category'] ?? '')) === '') $errors["$field.$i.category"] = 'Categoría obligatoria';
                if (empty($row['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $row['date']) || strtotime((string) $row['date']) === false) $errors["$field.$i.date"] = 'Fecha inválida';
            }
            if (isset($row['currency']) && !in_array($row['currency'], ['PEN', 'USD'], true)) $errors["$field.$i.currency"] = 'Moneda no admitida';
        }
    }
    if ($errors) throw new GrooflowValidation($errors);
}

function grooflow_read_resource(PDO $pdo, string $key): array
{
    grooflow_assert_resource($pdo, $key);
    $value = grooflow_project_resource(grooflow_access_context($pdo), $key, grooflow_kv_get($pdo, $key));
    return ['ok' => true, 'key' => $key, 'value' => $value, 'revision' => grooflow_revision($value)];
}

/**
 * Devuelve solo los hashes de revisión de las claves solicitadas (y permitidas)
 * en una sola llamada HTTP para polling ligero multi-módulo.
 *
 * @param list<string> $keys
 * @return array<string, string>
 */
function grooflow_read_revisions(PDO $pdo, array $keys): array
{
    $ctx = grooflow_access_context($pdo);
    $out = [];
    foreach ($keys as $key) {
        $key = trim((string) $key);
        if ($key === '' || !grooflow_resource_allowed($ctx, $key, false)) {
            continue;
        }
        $val = grooflow_project_resource($ctx, $key, grooflow_kv_get($pdo, $key));
        $out[$key] = grooflow_revision($val);
    }

    return $out;
}

function grooflow_kv_item_count(string $key, mixed $value): int
{
    if (!is_array($value)) {
        return 0;
    }
    if ($key === 'data:inventory') {
        return is_array($value['equipment'] ?? null) ? count($value['equipment']) : 0;
    }
    if ($key === 'data:fleet') {
        return is_array($value['vehicles'] ?? null) ? count($value['vehicles']) : 0;
    }
    if (array_is_list($value)) {
        return count($value);
    }

    return count($value);
}

function grooflow_record_kv_snapshot(
    PDO $pdo,
    string $key,
    int $userId,
    mixed $before,
    int $beforeCount,
    int $afterCount
): void {
    $tracked = [
        'data:inventory',
        'data:fleet',
        'data:transactions',
        'data:pettyCash',
        'data:pettyCashMeta',
        'data:providers',
        'settings:system',
        'settings:asistencia',
    ];
    if (!in_array($key, $tracked, true) || $before === null) {
        return;
    }
    try {
        $json = grooflow_json_encode($before);
        // Límite de seguridad de 4 MB por snapshot para no inflar la tabla.
        if (strlen($json) > 4 * 1024 * 1024) {
            return;
        }
        $pdo->prepare('
            INSERT INTO grooflow_kv_snapshots (k, usuario_id, before_count, after_count, snapshot)
            VALUES (?, ?, ?, ?, ?)
        ')->execute([$key, $userId > 0 ? $userId : null, $beforeCount, $afterCount, $json]);

        // Retener las últimas 15 versiones por clave.
        $keep = $pdo->prepare('
            SELECT id FROM grooflow_kv_snapshots
            WHERE k = ?
            ORDER BY id DESC
            LIMIT 15
        ');
        $keep->execute([$key]);
        $ids = array_map('intval', $keep->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if (count($ids) >= 15) {
            $minKeep = min($ids);
            $pdo->prepare('DELETE FROM grooflow_kv_snapshots WHERE k = ? AND id < ?')
                ->execute([$key, $minKeep]);
        }
    } catch (Throwable $e) {
        error_log('[grooflow kv snapshot] ' . $key . ': ' . $e->getMessage());
    }
}

function grooflow_write_resource(PDO $pdo, string $key, mixed $incoming, ?string $revision): array
{
    grooflow_assert_resource($pdo, $key, true);
    // Precalentar esquemas con DDL fuera de la TX: CREATE TABLE IF NOT EXISTS
    // hace commit implícito en MySQL y rompía el guardado (400 / "no active transaction").
    if (
        $key === 'settings:asistencia'
        || $key === 'data:asistencia-snapshots'
        || $key === 'data:asistencia-operational'
    ) {
        require_once __DIR__ . '/grooflow_asistencia.php';
        grooflow_asistencia_ensure_schema($pdo);
    }
    grooflow_ensure_schema($pdo);

    $result = grooflow_atomic($pdo, function () use ($pdo, $key, $incoming, $revision) {
        $ctx = grooflow_access_context($pdo);
        $full = grooflow_kv_get($pdo, $key);
        $visible = grooflow_project_resource($ctx, $key, $full);
        // Contabilidad no-admin: solo muta `accounting` (debe/haber Cashback, IGV, caja, etc.).
        if ($key === 'settings:system' && empty($ctx['admin'])) {
            $accIn = is_array($incoming) && isset($incoming['accounting']) && is_array($incoming['accounting'])
                ? $incoming['accounting']
                : null;
            if ($accIn === null) {
                throw new RuntimeException('Solo puedes actualizar enlaces contables (accounting).');
            }
            $base = is_array($full) ? $full : (is_array($visible) ? $visible : []);
            $incoming = $base;
            $incoming['accounting'] = array_merge(
                is_array($base['accounting'] ?? null) ? $base['accounting'] : [],
                $accIn
            );
        }
        if (grooflow_revision($incoming) === grooflow_revision($visible)) {
            return ['ok' => true, 'revision' => grooflow_revision($visible), 'unchanged' => true];
        }
        if ($revision === null || ! hash_equals(grooflow_revision($visible), $revision)) {
            throw new GrooflowConflict('Los datos cambiaron. Recarga antes de guardar; tu borrador se conserva.');
        }
        foreach (grooflow_required_actions($visible, $incoming) as $action) {
            grooflow_assert_resource_action($pdo, $key, $action);
        }
        grooflow_validate_resource($key, $incoming);
        if ($key === 'data:pettyCash') {
            $beforeList = is_array($visible) && array_is_list($visible) ? $visible : [];
            $afterList = is_array($incoming) && array_is_list($incoming) ? $incoming : [];
            grooflow_assert_petty_cash_write($ctx, $beforeList, $afterList);
            $metaFull = grooflow_kv_get($pdo, 'data:pettyCashMeta');
            if (is_array($metaFull)) {
                $metaFull = grooflow_apply_petty_cash_meta_tombstones($metaFull);
            }
            $closures = is_array($metaFull) && isset($metaFull['weekClosures']) && is_array($metaFull['weekClosures'])
                ? $metaFull['weekClosures']
                : [];
            grooflow_assert_petty_cash_not_in_closed_week($beforeList, $afterList, $closures);
            require_once __DIR__ . '/grooflow_receipts.php';
            grooflow_receipt_assert_petty_cash_not_in_cashback($pdo, $beforeList, $afterList);
        }
        if ($key === 'data:pettyCashMeta') {
            $visibleBefore = is_array($visible) ? $visible : [];
            $afterMeta = is_array($incoming) ? $incoming : [];
            $incoming = grooflow_sanitize_petty_cash_meta_write($visibleBefore, $afterMeta);
            grooflow_assert_petty_cash_meta_write($ctx, $visibleBefore, $incoming);
        }
        // Correlativos globales de recibo/planilla: nunca bajar el siguiente número (todas las sedes/usuarios).
        if ($key === 'data:pettyCashPrintCounters') {
            $incoming = grooflow_merge_petty_cash_print_counters(
                is_array($full) ? $full : [],
                is_array($incoming) ? $incoming : []
            );
        }
        $global = in_array($key, [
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
        ], true);
        $value = $incoming;
        if (! $ctx['admin'] && ! $ctx['allSedes'] && ! $global) {
            $projected = grooflow_project_resource($ctx, $key, $incoming);
            if (grooflow_revision($projected) !== grooflow_revision($incoming)) {
                throw new RuntimeException('Sin permiso para escribir datos fuera de tus sedes');
            }
            $value = grooflow_merge_scoped(is_array($full) ? $full : [], is_array($visible) ? $visible : [], $incoming);
        }
        if ($key === 'data:pettyCashMeta' && is_array($value)) {
            $value = grooflow_sanitize_petty_cash_meta_write(is_array($full) ? $full : [], $value);
        }
        if ($key === 'data:transactions') {
            grooflow_assert_open_months($pdo, is_array($full) ? $full : [], $value);
        }
        // Preservar apiToken/secretos si el cliente reenvía valor redactado (********) o vacío.
        $value = grooflow_prepare_kv_write($pdo, $key, $value);
        $actorId = (int) ($ctx['id'] ?? 0);
        $beforeCount = grooflow_kv_item_count($key, $full);
        $afterCount = grooflow_kv_item_count($key, $value);

        // Snapshot automático versionado (últimas 15 versiones por clave crítica).
        grooflow_record_kv_snapshot($pdo, $key, $actorId, $full, $beforeCount, $afterCount);

        // Respaldo adicional ante reducción en inventario.
        if ($key === 'data:inventory' && is_array($value) && $beforeCount > $afterCount && is_array($full)) {
            try {
                grooflow_kv_set($pdo, 'backup:inventory:before_shrink', [
                    'savedAt' => gmdate('c'),
                    'usuarioId' => $actorId,
                    'beforeEquipment' => $beforeCount,
                    'afterEquipment' => $afterCount,
                    'snapshot' => $full,
                ]);
            } catch (Throwable $e) {
                error_log('[grooflow inventory backup] ' . $e->getMessage());
            }
        }

        // Auditoría automática en servidor para recursos críticos.
        $auditedKeys = [
            'data:inventory',
            'data:fleet',
            'data:transactions',
            'data:pettyCash',
            'data:pettyCashMeta',
            'data:providers',
            'data:users',
            'data:roles',
            'settings:system',
            'settings:asistencia',
        ];
        if ($actorId > 0 && in_array($key, $auditedKeys, true)) {
            try {
                require_once __DIR__ . '/grooflow_audit.php';
                $meta = [
                    'entity' => str_replace(['data:', 'settings:'], '', $key),
                    'entity_id' => $key,
                    'beforeCount' => $beforeCount,
                    'afterCount' => $afterCount,
                ];
                if ($key === 'data:inventory' && is_array($value)) {
                    $meta['beforeCategories'] = is_array($full) && is_array($full['categoryConfig'] ?? null)
                        ? count($full['categoryConfig'])
                        : 0;
                    $meta['afterCategories'] = is_array($value['categoryConfig'] ?? null)
                        ? count($value['categoryConfig'])
                        : 0;
                }
                grooflow_audit_insert($pdo, ['id' => $actorId], 'kv.save', $meta);
            } catch (Throwable $e) {
                error_log('[grooflow kv audit] ' . $key . ': ' . $e->getMessage());
            }
        }
        grooflow_kv_set($pdo, $key, $value);
        $saved = grooflow_project_resource($ctx, $key, grooflow_kv_get($pdo, $key));

        return ['ok' => true, 'revision' => grooflow_revision($saved)];
    }, 'kv:' . $key);

    if (empty($result['unchanged']) && function_exists('grooflow_mgr_sync_after_write')) {
        grooflow_mgr_sync_after_write($pdo, $key);
    }
    unset($result['unchanged']);

    return $result;
}

function grooflow_assert_open_months(PDO $pdo, array $before, array $after): void
{
    $closures = grooflow_kv_get($pdo, 'data:monthlyClosures') ?? [];
    foreach ($closures as $month => $closure) {
        if (($closure['status'] ?? '') !== 'closed') continue;
        $inMonth = fn ($r) => substr((string) ($r['date'] ?? ''), 0, 7) === $month;
        $old = array_values(array_filter($before, $inMonth));
        $new = array_values(array_filter($after, $inMonth));
        usort($old, fn ($a, $b) => strcmp($a['id'], $b['id']));
        usort($new, fn ($a, $b) => strcmp($a['id'], $b['id']));
        if (grooflow_revision($old) !== grooflow_revision($new)) throw new GrooflowConflict('El mes ' . $month . ' está cerrado. Reábrelo antes de modificar movimientos.');
    }
}
