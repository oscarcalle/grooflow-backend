<?php

declare(strict_types=1);

/**
 * Préstamos (Finanzas): créditos + cronograma de cuotas (amortización / interés / seguro).
 *
 * Semántica de tasa: la columna `tasa_mensual` almacena la tasa ANUAL (%) por compatibilidad
 * de esquema. La API expone `tasaAnual`. En amortización francesa: r = tasaAnual/100/12.
 */

const GROOFLOW_PRESTAMOS_MODULE = 'Préstamos';
const GROOFLOW_PRESTAMOS_ESTADOS = ['ACTIVO', 'CANCELADO', 'LIQUIDADO', 'VENCIDO'];
const GROOFLOW_PRESTAMOS_TIPOS = ['TERCEROS', 'SOCIO'];
const GROOFLOW_PRESTAMOS_MONEDAS = ['SOLES', 'DOLARES'];
const GROOFLOW_PRESTAMOS_SEGURO_MODOS = ['auto', 'manual', 'none'];
const GROOFLOW_PRESTAMOS_PDF_MAX = 12 * 1024 * 1024; // 12 MB

const GROOFLOW_PRESTAMOS_MESES = [
    1 => 'Enero',
    2 => 'Febrero',
    3 => 'Marzo',
    4 => 'Abril',
    5 => 'Mayo',
    6 => 'Junio',
    7 => 'Julio',
    8 => 'Agosto',
    9 => 'Septiembre',
    10 => 'Octubre',
    11 => 'Noviembre',
    12 => 'Diciembre',
];

require_once __DIR__ . '/grooflow_blob_store.php';

function grooflow_prestamos_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_prestamos (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            nro_credito INT UNSIGNED NOT NULL,
            estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVO',
            motivo VARCHAR(190) NOT NULL,
            nombre VARCHAR(190) NOT NULL,
            tipo VARCHAR(30) NOT NULL DEFAULT 'TERCEROS',
            plazo_meses INT UNSIGNED NOT NULL,
            tasa_mensual DECIMAL(8,4) NOT NULL DEFAULT 0 COMMENT 'Tasa ANUAL % (nombre histórico)',
            monto DECIMAL(14,2) NOT NULL,
            moneda VARCHAR(20) NOT NULL DEFAULT 'SOLES',
            fecha_inicio DATE NULL,
            fecha_desembolso DATE NULL,
            periodo_gracia_meses INT UNSIGNED NOT NULL DEFAULT 0,
            tasa_seguro_mensual DECIMAL(8,6) NOT NULL DEFAULT 0.050000,
            seguro_modo VARCHAR(20) NOT NULL DEFAULT 'auto',
            seguro_fijo DECIMAL(14,2) NOT NULL DEFAULT 0,
            cronograma_pdf_nombre VARCHAR(255) NULL,
            cronograma_pdf_mime VARCHAR(80) NULL,
            cronograma_pdf_size INT UNSIGNED NULL,
            cronograma_pdf_hash VARCHAR(64) NULL,
            cronograma_pdf_at DATETIME NULL,
            notas TEXT NULL,
            created_by INT UNSIGNED NULL,
            created_by_nombre VARCHAR(190) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_gf_prestamo_nro (nro_credito),
            KEY idx_gf_prestamo_estado (estado),
            KEY idx_gf_prestamo_tipo (tipo),
            KEY idx_gf_prestamo_moneda (moneda),
            KEY idx_gf_prestamo_nombre (nombre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    grooflow_prestamos_ensure_columns($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_prestamos_pdf (
            prestamo_id BIGINT UNSIGNED NOT NULL,
            mime VARCHAR(80) NOT NULL DEFAULT 'application/pdf',
            size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
            data LONGBLOB NOT NULL,
            nombre VARCHAR(255) NOT NULL DEFAULT 'cronograma.pdf',
            hash VARCHAR(64) NOT NULL DEFAULT '',
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (prestamo_id),
            CONSTRAINT fk_gf_prestamo_pdf FOREIGN KEY (prestamo_id)
                REFERENCES grooflow_prestamos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_prestamos_cuotas (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            prestamo_id BIGINT UNSIGNED NOT NULL,
            nro_cuota INT UNSIGNED NOT NULL,
            fecha_vencimiento DATE NOT NULL,
            mes_vencimiento VARCHAR(40) NOT NULL,
            anio SMALLINT UNSIGNED NOT NULL,
            saldo_capital DECIMAL(14,2) NOT NULL DEFAULT 0,
            amortizacion DECIMAL(14,2) NOT NULL DEFAULT 0,
            interes DECIMAL(14,2) NOT NULL DEFAULT 0,
            seguro_desgravamen DECIMAL(14,2) NOT NULL DEFAULT 0,
            cuota DECIMAL(14,2) NOT NULL DEFAULT 0,
            pagado TINYINT(1) NOT NULL DEFAULT 0,
            pagado_at DATETIME NULL,
            pagado_by INT UNSIGNED NULL,
            pagado_by_nombre VARCHAR(190) NULL,
            nota VARCHAR(400) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_gf_prestamo_cuota (prestamo_id, nro_cuota),
            KEY idx_gf_prestamo_cuota_fecha (fecha_vencimiento),
            KEY idx_gf_prestamo_cuota_anio (anio),
            KEY idx_gf_prestamo_cuota_pagado (pagado),
            CONSTRAINT fk_gf_prestamo_cuota FOREIGN KEY (prestamo_id)
                REFERENCES grooflow_prestamos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Columnas de cuotas (migraciones ligeras)
    if (!grooflow_prestamos_column_exists($pdo, 'grooflow_prestamos_cuotas', 'locked')) {
        $pdo->exec('ALTER TABLE grooflow_prestamos_cuotas ADD COLUMN locked TINYINT(1) NOT NULL DEFAULT 0 AFTER nota');
    }
    if (!grooflow_prestamos_column_exists($pdo, 'grooflow_prestamos_cuotas', 'en_gracia')) {
        $pdo->exec('ALTER TABLE grooflow_prestamos_cuotas ADD COLUMN en_gracia TINYINT(1) NOT NULL DEFAULT 0 AFTER locked');
    }

    $done = true;
}

function grooflow_prestamos_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);

    return ((int) $stmt->fetchColumn()) > 0;
}

function grooflow_prestamos_ensure_columns(PDO $pdo): void
{
    $cols = [
        'fecha_desembolso' => 'DATE NULL AFTER fecha_inicio',
        'periodo_gracia_meses' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER fecha_desembolso',
        'gracia_tipo' => "VARCHAR(20) NOT NULL DEFAULT 'parcial' AFTER periodo_gracia_meses",
        'regla_vencimiento' => "VARCHAR(20) NOT NULL DEFAULT 'fijo' AFTER gracia_tipo",
        'tasa_seguro_mensual' => 'DECIMAL(8,6) NOT NULL DEFAULT 0.050000 AFTER regla_vencimiento',
        'seguro_modo' => "VARCHAR(20) NOT NULL DEFAULT 'auto' AFTER tasa_seguro_mensual",
        'seguro_modalidad' => "VARCHAR(20) NOT NULL DEFAULT 'incluido' AFTER seguro_modo",
        'seguro_fijo' => 'DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER seguro_modalidad',
        'saldo_inicial_corte' => 'DECIMAL(14,2) NULL AFTER seguro_fijo',
        'fecha_ultimo_vencimiento_previo' => 'DATE NULL AFTER saldo_inicial_corte',
        'fecha_cuota_corte' => 'DATE NULL AFTER fecha_ultimo_vencimiento_previo',
        'dias_interes_corte' => 'INT NULL AFTER fecha_cuota_corte',
        'cronograma_pdf_nombre' => 'VARCHAR(255) NULL AFTER dias_interes_corte',
        'cronograma_pdf_mime' => 'VARCHAR(80) NULL AFTER cronograma_pdf_nombre',
        'cronograma_pdf_size' => 'INT UNSIGNED NULL AFTER cronograma_pdf_mime',
        'cronograma_pdf_hash' => 'VARCHAR(64) NULL AFTER cronograma_pdf_size',
        'cronograma_pdf_at' => 'DATETIME NULL AFTER cronograma_pdf_hash',
        'cash_flow_sync' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER notas',
        'cash_flow_category' => "VARCHAR(120) NULL DEFAULT 'Préstamos' AFTER cash_flow_sync",
        'cash_flow_subcategory' => 'VARCHAR(120) NULL AFTER cash_flow_category',
        'cash_flow_concept' => 'VARCHAR(190) NULL AFTER cash_flow_subcategory',
    ];
    foreach ($cols as $name => $def) {
        if (!grooflow_prestamos_column_exists($pdo, 'grooflow_prestamos', $name)) {
            $pdo->exec("ALTER TABLE grooflow_prestamos ADD COLUMN {$name} {$def}");
        }
    }
}

function grooflow_prestamos_can(PDO $pdo, string $action): bool
{
    $ctx = grooflow_access_context($pdo);
    if (!empty($ctx['admin'])) {
        return true;
    }
    if (!empty($ctx['actions'][GROOFLOW_PRESTAMOS_MODULE][$action])) {
        return true;
    }
    if ($action === 'editar' && !empty($ctx['actions'][GROOFLOW_PRESTAMOS_MODULE]['configurar'])) {
        return true;
    }
    if ($action === 'ver' && (
        !empty($ctx['actions']['Finanzas']['ver'])
        || !empty($ctx['actions']['Tesorería']['ver'])
        || !empty($ctx['permissions']['Finanzas'])
        || !empty($ctx['permissions']['Tesorería'])
    )) {
        return true;
    }

    return false;
}

function grooflow_prestamos_require(PDO $pdo, string $action): void
{
    if (!grooflow_prestamos_can($pdo, $action)) {
        throw new RuntimeException('No tienes permiso para esta acción de Préstamos');
    }
}

function grooflow_prestamos_user(): array
{
    $user = api_current_user() ?? [];
    $userId = (int) ($user['id'] ?? 0);
    $userName = trim(((string) ($user['nombre'] ?? '')) . ' ' . ((string) ($user['apellido'] ?? '')));
    if ($userName === '') {
        $userName = (string) ($user['email'] ?? 'Usuario');
    }

    return [$user, $userId, $userName];
}

function grooflow_prestamos_str(mixed $v, int $max): string
{
    $s = trim((string) ($v ?? ''));

    return $s !== '' ? mb_substr($s, 0, $max) : '';
}

/**
 * @param array<string, mixed> $data
 * @param array<string, mixed>|null $row
 * @return array{sync:int,category:?string,subcategory:?string,concept:?string}
 */
function grooflow_prestamos_resolve_cash_flow(array $data, ?array $row): array
{
    $sync = array_key_exists('cashFlowSync', $data)
        ? (!empty($data['cashFlowSync']) ? 1 : 0)
        : (int) (($row['cash_flow_sync'] ?? 0) ? 1 : 0);
    $category = array_key_exists('cashFlowCategory', $data)
        ? (grooflow_prestamos_str($data['cashFlowCategory'], 120) ?: 'Préstamos')
        : (string) ($row['cash_flow_category'] ?? 'Préstamos');
    if ($category === '') {
        $category = 'Préstamos';
    }
    $subcategory = array_key_exists('cashFlowSubcategory', $data)
        ? (grooflow_prestamos_str($data['cashFlowSubcategory'], 120) ?: null)
        : ($row['cash_flow_subcategory'] ?? null);
    if (is_string($subcategory) && trim($subcategory) === '') {
        $subcategory = null;
    }
    $concept = array_key_exists('cashFlowConcept', $data)
        ? (grooflow_prestamos_str($data['cashFlowConcept'], 190) ?: null)
        : ($row['cash_flow_concept'] ?? null);
    if (is_string($concept) && trim($concept) === '') {
        $concept = null;
    }
    if ($sync === 1 && $concept === null) {
        $sync = 0;
    }

    return [
        'sync' => $sync,
        'category' => $category,
        'subcategory' => $subcategory,
        'concept' => $concept,
    ];
}

function grooflow_prestamos_money(mixed $v): float
{
    if (is_string($v)) {
        $v = str_replace(['S/', 'US$', '$', ' ', ','], ['', '', '', '', ''], $v);
    }

    return round((float) $v, 2);
}

function grooflow_prestamos_rate(mixed $v): float
{
    if (is_string($v)) {
        $v = str_replace(['%', ' '], '', $v);
        $v = str_replace(',', '.', $v);
    }

    return round((float) $v, 4);
}

function grooflow_prestamos_rate6(mixed $v): float
{
    if (is_string($v)) {
        $v = str_replace(['%', ' '], '', $v);
        $v = str_replace(',', '.', $v);
    }

    return round((float) $v, 6);
}

function grooflow_prestamos_normalize_seguro_modo(mixed $v): string
{
    $s = strtolower(trim((string) $v));
    if ($s === '' || $s === 'automatico' || $s === 'automático') {
        return 'auto';
    }
    if ($s === 'fijo' || $s === 'manual') {
        return 'manual';
    }
    if ($s === 'ninguno' || $s === 'none' || $s === 'sin') {
        return 'none';
    }
    if (!in_array($s, GROOFLOW_PRESTAMOS_SEGURO_MODOS, true)) {
        throw new GrooflowValidation(['seguroModo' => 'Modo de seguro debe ser auto, manual o none.']);
    }

    return $s;
}

/** Lee tasaAnual del payload; acepta tasaMensual como alias histórico. */
function grooflow_prestamos_resolve_tasa_anual(array $data, ?float $fallback = null): float
{
    if (array_key_exists('tasaAnual', $data)) {
        return grooflow_prestamos_rate($data['tasaAnual']);
    }
    if (array_key_exists('tasaMensual', $data)) {
        // Compat: clientes antiguos enviaban "tasaMensual" pero el valor ahora se interpreta como ANUAL.
        return grooflow_prestamos_rate($data['tasaMensual']);
    }
    if ($fallback !== null) {
        return round($fallback, 4);
    }

    return 0.0;
}

function grooflow_prestamos_date(?string $raw, string $field = 'fechaInicio'): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $raw, $m) === 1) {
        $raw = $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10));
    if (!$dt || $dt->format('Y-m-d') !== substr($raw, 0, 10)) {
        throw new GrooflowValidation([$field => 'Fecha inválida. Usa AAAA-MM-DD.']);
    }

    return $dt->format('Y-m-d');
}

function grooflow_prestamos_mes_label(DateTimeImmutable $dt): string
{
    $n = (int) $dt->format('n');
    $name = GROOFLOW_PRESTAMOS_MESES[$n] ?? $dt->format('m');

    return sprintf('%02d.- %s', $n, $name);
}

function grooflow_prestamos_normalize_estado(mixed $v): string
{
    $s = strtoupper(trim((string) $v));
    if ($s === '') {
        return 'ACTIVO';
    }
    if (!in_array($s, GROOFLOW_PRESTAMOS_ESTADOS, true)) {
        throw new GrooflowValidation(['estado' => 'Estado no válido.']);
    }

    return $s;
}

function grooflow_prestamos_normalize_tipo(mixed $v): string
{
    $s = strtoupper(trim((string) $v));
    if ($s === '') {
        return 'TERCEROS';
    }
    if (!in_array($s, GROOFLOW_PRESTAMOS_TIPOS, true)) {
        throw new GrooflowValidation(['tipo' => 'Tipo debe ser TERCEROS o SOCIO.']);
    }

    return $s;
}

function grooflow_prestamos_normalize_moneda(mixed $v): string
{
    $s = strtoupper(trim((string) $v));
    $s = str_replace(['Ó', 'USD', 'PEN', 'S/', 'US$'], ['O', 'DOLARES', 'SOLES', 'SOLES', 'DOLARES'], $s);
    if (str_contains($s, 'DOLAR')) {
        $s = 'DOLARES';
    }
    if (str_contains($s, 'SOLE')) {
        $s = 'SOLES';
    }
    if (!in_array($s, GROOFLOW_PRESTAMOS_MONEDAS, true)) {
        throw new GrooflowValidation(['moneda' => 'Moneda debe ser SOLES o DOLARES.']);
    }

    return $s;
}

/**
 * Resuelve la fecha de la primera cuota:
 * - Si hay fechaInicio → esa fecha es el 1.er vencimiento.
 * - Si no, desembolso + 1 mes.
 * - Si no hay ninguna → hoy + 1 mes.
 */
function grooflow_prestamos_primera_cuota(?string $fechaInicio, ?string $fechaDesembolso): string
{
    if ($fechaInicio) {
        return $fechaInicio;
    }
    $base = $fechaDesembolso
        ? (DateTimeImmutable::createFromFormat('!Y-m-d', $fechaDesembolso) ?: new DateTimeImmutable('today'))
        : new DateTimeImmutable('today');

    return $base->modify('+1 month')->format('Y-m-d');
}

/**
 * Tasa mensual legado (no SBS).
 * - tea_compuesta: (1+TEA)^(1/12)-1
 * - nominal_12: TEA/12
 */
function grooflow_prestamos_monthly_rate(float $tasaAnualPct, string $convencion = 'tea_compuesta'): float
{
    $tea = $tasaAnualPct / 100.0;
    if ($tea <= 0) {
        return 0.0;
    }
    $c = strtolower(trim($convencion));
    if ($c === 'nominal_12' || $c === 'nominal' || $c === 'div12') {
        return $tea / 12.0;
    }

    return pow(1.0 + $tea, 1.0 / 12.0) - 1.0;
}

function grooflow_prestamos_normalize_regla_vencimiento(mixed $v): string
{
    $s = strtolower(trim((string) $v));
    if ($s === 'habil' || $s === 'hábil' || $s === 'business' || $s === 'bbva') {
        return 'habil';
    }

    return 'fijo';
}

function grooflow_prestamos_normalize_gracia_tipo(mixed $v): string
{
    $s = strtolower(trim((string) $v));
    if ($s === 'total' || $s === 'capitaliza' || $s === 'capitalizacion') {
        return 'total';
    }

    return 'parcial';
}

function grooflow_prestamos_normalize_seguro_modalidad(mixed $v): string
{
    $s = strtolower(trim((string) $v));
    if ($s === 'adicional' || $s === 'extra' || $s === 'fuera') {
        return 'adicional';
    }

    return 'incluido';
}

/** @return list<string> Y-m-d feriados Perú (fijos + semana santa) para un año */
function grooflow_prestamos_feriados_peru(int $year): array
{
    $fijos = ['01-01', '05-01', '06-29', '07-28', '07-29', '08-30', '10-08', '11-01', '12-08', '12-09', '12-25'];
    $out = [];
    foreach ($fijos as $md) {
        $out[] = sprintf('%04d-%s', $year, $md);
    }
    $semanaSanta = [
        2024 => ['2024-03-28', '2024-03-29'],
        2025 => ['2025-04-17', '2025-04-18'],
        2026 => ['2026-04-02', '2026-04-03'],
        2027 => ['2027-03-25', '2027-03-26'],
        2028 => ['2028-04-13', '2028-04-14'],
        2029 => ['2029-03-29', '2029-03-30'],
        2030 => ['2030-04-18', '2030-04-19'],
        2031 => ['2031-04-10', '2031-04-11'],
        2032 => ['2032-03-25', '2032-03-26'],
    ];
    if (isset($semanaSanta[$year])) {
        foreach ($semanaSanta[$year] as $d) {
            $out[] = $d;
        }
    }

    return $out;
}

function grooflow_prestamos_is_business_day(DateTimeImmutable $d): bool
{
    $w = (int) $d->format('N'); // 1=lun .. 7=dom
    if ($w >= 6) {
        return false;
    }
    $ymd = $d->format('Y-m-d');
    $feriados = grooflow_prestamos_feriados_peru((int) $d->format('Y'));

    return !in_array($ymd, $feriados, true);
}

function grooflow_prestamos_next_business_day(DateTimeImmutable $d): DateTimeImmutable
{
    $cur = $d;
    while (!grooflow_prestamos_is_business_day($cur)) {
        $cur = $cur->modify('+1 day');
    }

    return $cur;
}

/** BBVA: sábado → lunes (+2), domingo → lunes (+1). El mes siguiente vuelve al día base. */
function grooflow_prestamos_adjust_weekend_to_monday(DateTimeImmutable $d): DateTimeImmutable
{
    $w = (int) $d->format('N'); // 6=sábado, 7=domingo
    if ($w === 6) {
        return $d->modify('+2 day');
    }
    if ($w === 7) {
        return $d->modify('+1 day');
    }

    return $d;
}

function grooflow_prestamos_add_months_keep_day(DateTimeImmutable $base, int $months, int $dayOfMonth): DateTimeImmutable
{
    $y = (int) $base->format('Y');
    $m = (int) $base->format('n') - 1 + $months;
    $y += intdiv($m, 12);
    $m = $m % 12;
    if ($m < 0) {
        $m += 12;
        $y--;
    }
    $last = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m + 1)))->modify('last day of this month')->format('j');
    $day = min($dayOfMonth, $last);

    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m + 1, $day));
}

function grooflow_prestamos_diff_days(DateTimeImmutable $a, DateTimeImmutable $b): int
{
    return (int) $a->diff($b)->format('%r%a');
}

function grooflow_prestamos_tep(float $tasaAnualPct, int $dias): float
{
    if ($dias <= 0 || $tasaAnualPct <= 0) {
        return 0.0;
    }

    return pow(1.0 + ($tasaAnualPct / 100.0), $dias / 360.0) - 1.0;
}

/**
 * Motor SBS Perú (default) o legado mensual.
 *
 * @param list<string|null>|null $fechasOverride
 * @return list<array<string, mixed>>
 */
function grooflow_prestamos_build_schedule(
    float $monto,
    float $tasaAnualPct,
    int $plazo,
    string $primeraCuotaFecha,
    int $graciaMeses = 0,
    string $seguroModo = 'auto',
    float $tasaSeguroMensualPct = 0.0075,
    float $seguroFijo = 0.0,
    string $tasaConvencion = 'sbs',
    ?string $fechaDesembolso = null,
    string $reglaVencimiento = 'fijo',
    string $graciaTipo = 'parcial',
    string $seguroModalidad = 'incluido',
    ?array $fechasOverride = null,
    ?float $saldoInicialCorte = null,
    ?string $fechaUltimoVencimientoPrevio = null,
    ?string $fechaCuotaCorte = null,
    ?int $diasInteresCorte = null
): array {
    if ($plazo < 1 || $plazo > 360) {
        throw new GrooflowValidation(['plazoMeses' => 'El plazo debe estar entre 1 y 360 meses.']);
    }
    if ($monto <= 0) {
        throw new GrooflowValidation(['monto' => 'El monto debe ser mayor a 0.']);
    }
    $graciaMeses = max(0, min($graciaMeses, $plazo));
    $seguroModo = grooflow_prestamos_normalize_seguro_modo($seguroModo);
    $reglaVencimiento = grooflow_prestamos_normalize_regla_vencimiento($reglaVencimiento);
    $graciaTipo = grooflow_prestamos_normalize_gracia_tipo($graciaTipo);
    $seguroModalidad = grooflow_prestamos_normalize_seguro_modalidad($seguroModalidad);
    $conv = strtolower(trim($tasaConvencion));

    // Legado: meses comerciales fijos
    if ($conv === 'nominal_12' || $conv === 'tea_compuesta' || $conv === 'nominal' || $conv === 'div12') {
        return grooflow_prestamos_build_schedule_legacy(
            $monto,
            $tasaAnualPct,
            $plazo,
            $primeraCuotaFecha,
            $graciaMeses,
            $seguroModo,
            $tasaSeguroMensualPct,
            $seguroFijo,
            $conv
        );
    }

    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $primeraCuotaFecha)
        ?: new DateTimeImmutable('today');
    $dayOfMonth = (int) $first->format('j');

    $dues = [];
    for ($i = 0; $i < $plazo; $i++) {
        $ov = is_array($fechasOverride) ? ($fechasOverride[$i] ?? null) : null;
        if (is_string($ov) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ov) === 1) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ov) ?: $first;
            if ($reglaVencimiento === 'habil') {
                $d = grooflow_prestamos_adjust_weekend_to_monday($d);
            }
            $dues[] = $d;
            continue;
        }
        // Siempre desde el día base de la 1.ª cuota (no arrastra el lunes corrido).
        $d = grooflow_prestamos_add_months_keep_day($first, $i, $dayOfMonth);
        if ($reglaVencimiento === 'habil') {
            $d = grooflow_prestamos_adjust_weekend_to_monday($d);
        }
        $dues[] = $d;
    }

    // Tasa diaria combinada
    $ted = $tasaAnualPct > 0 ? (pow(1.0 + ($tasaAnualPct / 100.0), 1.0 / 360.0) - 1.0) : 0.0;
    $segDiaria = ($seguroModo === 'auto' && $tasaSeguroMensualPct > 0)
        ? (($tasaSeguroMensualPct / 100.0) / 30.0)
        : 0.0;
    $tasaCombinada = ($seguroModalidad === 'incluido' && $seguroModo === 'auto')
        ? ($ted + $segDiaria)
        : $ted;

    $hasCorte = ($saldoInicialCorte !== null && $saldoInicialCorte > 0);
    $diasIntCorteVal = ($diasInteresCorte !== null && $diasInteresCorte > 0) ? (int) $diasInteresCorte : null;
    $cutIdx = -1;
    if ($hasCorte && is_string($fechaCuotaCorte) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fechaCuotaCorte)) === 1) {
        $cutTarget = trim($fechaCuotaCorte);
        for ($i = 0; $i < $plazo; $i++) {
            if ($dues[$i]->format('Y-m-d') >= $cutTarget) {
                $cutIdx = $i;
                break;
            }
        }
    }

    $calcSeguroFn = static function (float $s, int $d) use ($seguroModo, $tasaSeguroMensualPct, $seguroFijo): float {
        if ($seguroModo === 'none' || $d <= 0 || $s <= 0) {
            return 0.0;
        }
        if ($seguroModo === 'manual') {
            return round($seguroFijo, 2);
        }
        return round($s * ($tasaSeguroMensualPct / 100.0) * ($d / 30.0), 2);
    };

    $solveCuotaByDiasFn = static function (float $saldoBase, array $diasList) use ($tasaCombinada): float {
        if ($saldoBase <= 0 || $diasList === []) {
            return 0.0;
        }
        $suma = 0.0;
        $acc = 0;
        foreach ($diasList as $d) {
            $acc += max(0, (int) $d);
            if ($tasaCombinada <= 0) {
                $suma += 1.0;
            } else {
                $suma += 1.0 / pow(1.0 + $tasaCombinada, $acc);
            }
        }
        return $suma > 0 ? round($saldoBase / $suma, 2) : 0.0;
    };

    $solveCuotaFn = static function (float $saldoBase, DateTimeImmutable $origen, int $fromIdx, int $toExclusive) use ($dues, $tasaCombinada): float {
        if ($saldoBase <= 0 || $toExclusive <= $fromIdx) {
            return 0.0;
        }
        $suma = 0.0;
        for ($i = $fromIdx; $i < $toExclusive; $i++) {
            $D = max(0, grooflow_prestamos_diff_days($origen, $dues[$i]));
            if ($tasaCombinada <= 0) {
                $suma += 1.0;
            } else {
                $suma += 1.0 / pow(1.0 + $tasaCombinada, $D);
            }
        }
        return $suma > 0 ? round($saldoBase / $suma, 2) : 0.0;
    };

    // Corte parcial en medio del cronograma: 0..cutIdx-1 original; cutIdx..plazo-1 desde saldoInicialCorte.
    if ($hasCorte && $cutIdx > 0) {
        $startOrig = $fechaDesembolso
            ? (DateTimeImmutable::createFromFormat('!Y-m-d', $fechaDesembolso) ?: $first->modify('-1 month'))
            : $first->modify('-1 month');

        $diasOrig = [];
        for ($i = 0; $i < $plazo; $i++) {
            $prev = $i === 0 ? $startOrig : $dues[$i - 1];
            $diasOrig[] = max(0, grooflow_prestamos_diff_days($prev, $dues[$i]));
        }

        $montoOrig = round($monto, 2);
        $saldoPostOrig = $montoOrig;
        for ($i = 0; $i < $graciaMeses; $i++) {
            $d = $diasOrig[$i];
            $interes = round($saldoPostOrig * grooflow_prestamos_tep($tasaAnualPct, $d), 2);
            $seguro = $calcSeguroFn($saldoPostOrig, $d);
            if ($graciaTipo === 'total') {
                $saldoPostOrig = round($saldoPostOrig + $interes + $seguro, 2);
            }
        }
        $amortOrigenOrig = $graciaMeses === 0 ? $startOrig : $dues[$graciaMeses - 1];
        $cOrig = $solveCuotaFn($saldoPostOrig, $amortOrigenOrig, $graciaMeses, $plazo);

        $rows = [];
        $saldoOrig = $montoOrig;
        for ($i = 0; $i < $cutIdx; $i++) {
            $d = $diasOrig[$i];
            $venc = $dues[$i];
            $enGracia = $i < $graciaMeses;
            $saldoInicio = $saldoOrig;
            $interes = round($saldoInicio * grooflow_prestamos_tep($tasaAnualPct, $d), 2);
            $seguro = $calcSeguroFn($saldoInicio, $d);
            $amort = 0.0;
            $cuotaTotal = 0.0;

            if ($enGracia) {
                if ($graciaTipo === 'total') {
                    $saldoOrig = round($saldoInicio + $interes + $seguro, 2);
                    $cuotaTotal = 0.0;
                } else {
                    $cuotaTotal = round($interes + $seguro, 2);
                    $saldoOrig = $saldoInicio;
                }
            } else {
                $amort = $seguroModalidad === 'incluido'
                    ? round($cOrig - $interes - $seguro, 2)
                    : round($cOrig - $interes, 2);
                if ($amort < 0) {
                    $amort = 0.0;
                }
                if ($amort > $saldoInicio) {
                    $amort = $saldoInicio;
                }
                $cuotaTotal = round($amort + $interes + $seguro, 2);
                $saldoOrig = round(max(0, $saldoInicio - $amort), 2);
            }

            $rows[] = [
                'nroCuota' => $i + 1,
                'fechaVencimiento' => $venc->format('Y-m-d'),
                'mesVencimiento' => grooflow_prestamos_mes_label($venc),
                'anio' => (int) $venc->format('Y'),
                'dias' => $d,
                'saldoCapital' => $saldoOrig,
                'amortizacion' => $amort,
                'interes' => $interes,
                'seguroDesgravamen' => $seguro,
                'cuota' => $cuotaTotal,
                'pagado' => false,
                'enGracia' => $enGracia,
            ];
        }

        // Tramo 2: corte / reprogramación (cutIdx .. plazo - 1)
        $prevCut = ($fechaUltimoVencimientoPrevio !== null && $fechaUltimoVencimientoPrevio !== '')
            ? (DateTimeImmutable::createFromFormat('!Y-m-d', $fechaUltimoVencimientoPrevio) ?: $dues[$cutIdx - 1])
            : $dues[$cutIdx - 1];

        $diasCorte = [];
        for ($i = $cutIdx; $i < $plazo; $i++) {
            $prev = $i === $cutIdx ? $prevCut : $dues[$i - 1];
            $diasCorte[] = max(0, grooflow_prestamos_diff_days($prev, $dues[$i]));
        }
        $diasIntCorteArr = [];
        foreach ($diasCorte as $k => $d) {
            $diasIntCorteArr[] = ($k === 0 && $diasIntCorteVal !== null) ? $diasIntCorteVal : $d;
        }

        $graciaRest = max(0, $graciaMeses - $cutIdx);
        $saldoCorteIni = round((float) $saldoInicialCorte, 2);
        $saldoPostCorte = $saldoCorteIni;
        for ($k = 0; $k < $graciaRest; $k++) {
            $dSeg = $diasCorte[$k];
            $dInt = $diasIntCorteArr[$k];
            $interes = round($saldoPostCorte * grooflow_prestamos_tep($tasaAnualPct, $dInt), 2);
            $seguro = $calcSeguroFn($saldoPostCorte, $dSeg);
            if ($graciaTipo === 'total') {
                $saldoPostCorte = round($saldoPostCorte + $interes + $seguro, 2);
            }
        }
        $cCorte = $solveCuotaByDiasFn($saldoPostCorte, array_slice($diasIntCorteArr, $graciaRest));

        $saldoCorte = $saldoCorteIni;
        $remLen = $plazo - $cutIdx;
        for ($k = 0; $k < $remLen; $k++) {
            $i = $cutIdx + $k;
            $d = $diasCorte[$k];
            $dInt = $diasIntCorteArr[$k];
            $venc = $dues[$i];
            $enGracia = $k < $graciaRest;
            $saldoInicio = $saldoCorte;
            $interes = round($saldoInicio * grooflow_prestamos_tep($tasaAnualPct, $dInt), 2);
            $seguro = $calcSeguroFn($saldoInicio, $d);
            $amort = 0.0;
            $cuotaTotal = 0.0;

            if ($enGracia) {
                if ($graciaTipo === 'total') {
                    $saldoCorte = round($saldoInicio + $interes + $seguro, 2);
                    $cuotaTotal = 0.0;
                } else {
                    $cuotaTotal = round($interes + $seguro, 2);
                    $saldoCorte = $saldoInicio;
                }
            } else {
                $isLast = ($i === $plazo - 1);
                if ($isLast) {
                    $amort = round($saldoInicio, 2);
                    $cuotaTotal = round($amort + $interes + $seguro, 2);
                } elseif ($seguroModalidad === 'incluido') {
                    $amort = round($cCorte - $interes - $seguro, 2);
                    if ($amort < 0) {
                        $amort = 0.0;
                    }
                    if ($amort > $saldoInicio) {
                        $amort = $saldoInicio;
                    }
                    $cuotaTotal = round($amort + $interes + $seguro, 2);
                } else {
                    $amort = round($cCorte - $interes, 2);
                    if ($amort < 0) {
                        $amort = 0.0;
                    }
                    if ($amort > $saldoInicio) {
                        $amort = $saldoInicio;
                    }
                    $cuotaTotal = round($amort + $interes + $seguro, 2);
                }
                $saldoCorte = round(max(0, $saldoInicio - $amort), 2);
            }

            $rows[] = [
                'nroCuota' => $i + 1,
                'fechaVencimiento' => $venc->format('Y-m-d'),
                'mesVencimiento' => grooflow_prestamos_mes_label($venc),
                'anio' => (int) $venc->format('Y'),
                'dias' => $d,
                'saldoCapital' => $saldoCorte,
                'amortizacion' => $amort,
                'interes' => $interes,
                'seguroDesgravamen' => $seguro,
                'cuota' => $cuotaTotal,
                'pagado' => false,
                'enGracia' => $enGracia,
            ];
        }

        return $rows;
    }

    $inicioComputo = $fechaUltimoVencimientoPrevio ?: $fechaDesembolso;
    $start = $inicioComputo
        ? (DateTimeImmutable::createFromFormat('!Y-m-d', $inicioComputo) ?: $first->modify('-1 month'))
        : $first->modify('-1 month');
    $capitalTramo = $hasCorte ? round((float) $saldoInicialCorte, 2) : round($monto, 2);

    $diasArr = [];
    for ($i = 0; $i < $plazo; $i++) {
        $prev = $i === 0 ? $start : $dues[$i - 1];
        $diasArr[] = max(0, grooflow_prestamos_diff_days($prev, $dues[$i]));
    }
    $diasIntArr = [];
    foreach ($diasArr as $i => $d) {
        $diasIntArr[] = ($hasCorte && $i === 0 && $diasIntCorteVal !== null) ? $diasIntCorteVal : $d;
    }

    $saldoPost = $capitalTramo;
    for ($i = 0; $i < $graciaMeses; $i++) {
        $dSeg = $diasArr[$i];
        $dInt = $diasIntArr[$i];
        $interes = round($saldoPost * grooflow_prestamos_tep($tasaAnualPct, $dInt), 2);
        $seguro = $calcSeguroFn($saldoPost, $dSeg);
        if ($graciaTipo === 'total') {
            $saldoPost = round($saldoPost + $interes + $seguro, 2);
        }
    }

    // Cuota fija: factores por días acumulados desde origen amortizable + TED(+seguro) diaria
    $C = $solveCuotaByDiasFn($saldoPost, array_slice($diasIntArr, $graciaMeses));

    $rows = [];
    $saldo = $capitalTramo;
    for ($i = 0; $i < $plazo; $i++) {
        $d = $diasArr[$i];
        $dInt = $diasIntArr[$i];
        $venc = $dues[$i];
        $enGracia = $i < $graciaMeses;
        $saldoInicio = $saldo;
        $interes = round($saldoInicio * grooflow_prestamos_tep($tasaAnualPct, $dInt), 2);
        $seguro = $calcSeguroFn($saldoInicio, $d);

        $amort = 0.0;
        $cuotaTotal = 0.0;
        if ($enGracia) {
            if ($graciaTipo === 'total') {
                $saldo = round($saldoInicio + $interes + $seguro, 2);
                $cuotaTotal = 0.0;
            } else {
                $cuotaTotal = round($interes + $seguro, 2);
                $saldo = $saldoInicio;
            }
        } else {
            $isLast = ($i === $plazo - 1);
            if ($isLast) {
                $amort = round($saldoInicio, 2);
                $cuotaTotal = round($amort + $interes + $seguro, 2);
            } elseif ($seguroModalidad === 'incluido') {
                $amort = round($C - $interes - $seguro, 2);
                if ($amort < 0) {
                    $amort = 0.0;
                }
                if ($amort > $saldoInicio) {
                    $amort = $saldoInicio;
                }
                $cuotaTotal = round($amort + $interes + $seguro, 2);
            } else {
                $amort = round($C - $interes, 2);
                if ($amort < 0) {
                    $amort = 0.0;
                }
                if ($amort > $saldoInicio) {
                    $amort = $saldoInicio;
                }
                $cuotaTotal = round($amort + $interes + $seguro, 2);
            }
            $saldo = round(max(0, $saldoInicio - $amort), 2);
        }

        $rows[] = [
            'nroCuota' => $i + 1,
            'fechaVencimiento' => $venc->format('Y-m-d'),
            'mesVencimiento' => grooflow_prestamos_mes_label($venc),
            'anio' => (int) $venc->format('Y'),
            'dias' => $d,
            // Saldo estilo banco: capital restante DESPUÉS de esta cuota
            'saldoCapital' => $saldo,
            'amortizacion' => $amort,
            'interes' => $interes,
            'seguroDesgravamen' => $seguro,
            'cuota' => $cuotaTotal,
            'pagado' => false,
            'enGracia' => $enGracia,
        ];
    }

    return $rows;
}

/** @return list<array<string, mixed>> */
function grooflow_prestamos_build_schedule_legacy(
    float $monto,
    float $tasaAnualPct,
    int $plazo,
    string $primeraCuotaFecha,
    int $graciaMeses,
    string $seguroModo,
    float $tasaSeguroMensualPct,
    float $seguroFijo,
    string $tasaConvencion
): array {
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $primeraCuotaFecha)
        ?: new DateTimeImmutable('today');
    $r = grooflow_prestamos_monthly_rate($tasaAnualPct, $tasaConvencion);
    $saldo = round($monto, 2);
    $periodosAmort = max(0, $plazo - $graciaMeses);
    $cuotaFija = null;
    $rows = [];
    for ($i = 1; $i <= $plazo; $i++) {
        $venc = $i === 1 ? $first : grooflow_prestamos_add_months_keep_day($first, $i - 1, (int) $first->format('j'));
        $interes = round($saldo * $r, 2);
        $enGracia = $i <= $graciaMeses;
        if ($enGracia) {
            $amort = 0.0;
            $cuotaBase = $interes;
        } else {
            if ($cuotaFija === null) {
                if ($periodosAmort <= 0) {
                    $cuotaFija = 0.0;
                } elseif ($r > 0) {
                    $factor = pow(1 + $r, $periodosAmort);
                    $cuotaFija = round($saldo * ($r * $factor) / ($factor - 1), 2);
                } else {
                    $cuotaFija = round($saldo / $periodosAmort, 2);
                }
            }
            if ($i === $plazo || $periodosAmort <= 1) {
                $amort = round($saldo, 2);
                $cuotaBase = round($amort + $interes, 2);
            } else {
                $amort = round($cuotaFija - $interes, 2);
                if ($amort < 0) {
                    $amort = 0.0;
                }
                if ($amort > $saldo) {
                    $amort = $saldo;
                }
                $cuotaBase = round($amort + $interes, 2);
            }
        }
        if ($seguroModo === 'none') {
            $seguro = 0.0;
        } elseif ($seguroModo === 'manual') {
            $seguro = round($seguroFijo, 2);
        } else {
            $seguro = round($saldo * ($tasaSeguroMensualPct / 100.0), 2);
        }
        $cuotaTotal = round($cuotaBase + $seguro, 2);
        $saldo = round(max(0, $saldo - $amort), 2);
        $rows[] = [
            'nroCuota' => $i,
            'fechaVencimiento' => $venc->format('Y-m-d'),
            'mesVencimiento' => grooflow_prestamos_mes_label($venc),
            'anio' => (int) $venc->format('Y'),
            'dias' => 30,
            // Saldo estilo banco: restante DESPUÉS de amortizar
            'saldoCapital' => $saldo,
            'amortizacion' => $amort,
            'interes' => $interes,
            'seguroDesgravamen' => $seguro,
            'cuota' => $cuotaTotal,
            'pagado' => false,
            'enGracia' => $enGracia,
        ];
    }

    return $rows;
}

function grooflow_prestamos_next_nro(PDO $pdo): int
{
    $n = (int) $pdo->query('SELECT COALESCE(MAX(nro_credito), 0) FROM grooflow_prestamos')->fetchColumn();

    return $n + 1;
}

function grooflow_prestamos_cuota_to_app(array $row): array
{
    return [
        'id' => (string) $row['id'],
        'prestamoId' => (string) $row['prestamo_id'],
        'nroCuota' => (int) $row['nro_cuota'],
        'fechaVencimiento' => (string) $row['fecha_vencimiento'],
        'mesVencimiento' => (string) $row['mes_vencimiento'],
        'anio' => (int) $row['anio'],
        'saldoCapital' => round((float) $row['saldo_capital'], 2),
        'amortizacion' => round((float) $row['amortizacion'], 2),
        'interes' => round((float) $row['interes'], 2),
        'seguroDesgravamen' => round((float) $row['seguro_desgravamen'], 2),
        'cuota' => round((float) $row['cuota'], 2),
        'pagado' => ((int) $row['pagado']) === 1,
        'pagadoAt' => $row['pagado_at'] ?? null,
        'pagadoByNombre' => $row['pagado_by_nombre'] ?? null,
        'pagadoByIniciales' => grooflow_prestamos_initials_from_name($row['pagado_by_nombre'] ?? null),
        'nota' => $row['nota'] ?? null,
        'locked' => ((int) ($row['locked'] ?? 0)) === 1,
        'enGracia' => ((int) ($row['en_gracia'] ?? 0)) === 1,
    ];
}

function grooflow_prestamos_initials_from_name(mixed $name): ?string
{
    $n = trim((string) ($name ?? ''));
    if ($n === '') {
        return null;
    }
    if (function_exists('grooflow_initials')) {
        return grooflow_initials($n);
    }
    $parts = preg_split('/\s+/', $n) ?: [$n];
    $out = '';
    foreach ($parts as $part) {
        $out .= function_exists('mb_substr') ? mb_substr($part, 0, 1) : substr($part, 0, 1);
        if (strlen($out) >= 2) {
            break;
        }
    }

    return strtoupper($out !== '' ? $out : substr($n, 0, 2));
}

/** @return list<array<string, mixed>> */
function grooflow_prestamos_load_cuotas(PDO $pdo, int $prestamoId): array
{
    $stmt = $pdo->prepare('
        SELECT * FROM grooflow_prestamos_cuotas
        WHERE prestamo_id = ?
        ORDER BY nro_cuota ASC
    ');
    $stmt->execute([$prestamoId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out[] = grooflow_prestamos_cuota_to_app($row);
    }

    return $out;
}

function grooflow_prestamos_summary_from_cuotas(array $cuotas): array
{
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
    $pagadas = 0;
    $pendientes = 0;
    $primeraPendiente = null;
    $proximaVigente = null;
    $saldo = 0.0;
    $totalCuotas = 0.0;
    $totalInteres = 0.0;
    $totalAmort = 0.0;
    foreach ($cuotas as $c) {
        $totalCuotas += (float) $c['cuota'];
        $totalInteres += (float) $c['interes'];
        $totalAmort += (float) $c['amortizacion'];
        if (!empty($c['pagado'])) {
            $pagadas++;
        } else {
            $pendientes++;
            if ($primeraPendiente === null) {
                $primeraPendiente = $c;
            }
            $fecha = (string) ($c['fechaVencimiento'] ?? '');
            if ($proximaVigente === null && $fecha !== '' && $fecha >= $today) {
                $proximaVigente = $c;
            }
            if ($saldo <= 0) {
                // saldoCapital = saldo DESPUÉS de amortizar; pendiente actual = saldo al inicio
                $saldo = (float) $c['saldoCapital'] + (float) $c['amortizacion'];
            }
        }
    }
    if ($pendientes === 0 && $cuotas) {
        $saldo = 0.0;
    }
    // Priorizar la cuota vigente por vencer (>= hoy); si todas están vencidas, usar la primera pendiente.
    $proxima = $proximaVigente ?? $primeraPendiente;

    return [
        'cuotasPagadas' => $pagadas,
        'cuotasPendientes' => $pendientes,
        'proximaCuota' => $proxima,
        'saldoCapital' => round($saldo, 2),
        'totalCuotas' => round($totalCuotas, 2),
        'totalInteres' => round($totalInteres, 2),
        'totalAmortizacion' => round($totalAmort, 2),
    ];
}

function grooflow_prestamos_row_to_app(PDO $pdo, array $row, bool $withCuotas = true): array
{
    $id = (int) $row['id'];
    $cuotas = $withCuotas ? grooflow_prestamos_load_cuotas($pdo, $id) : [];
    $summary = grooflow_prestamos_summary_from_cuotas($cuotas);
    $estado = (string) $row['estado'];
    if ($estado === 'ACTIVO' && $summary['cuotasPendientes'] === 0 && $cuotas) {
        $estado = 'LIQUIDADO';
    }

    // `tasa_mensual` guarda la tasa ANUAL (nombre histórico de columna).
    $tasaAnual = round((float) $row['tasa_mensual'], 4);
    $hasPdf = !empty($row['cronograma_pdf_nombre']) || !empty($row['cronograma_pdf_hash']);

    return [
        'id' => (string) $id,
        'nroCredito' => (int) $row['nro_credito'],
        'estado' => $estado,
        'motivo' => (string) $row['motivo'],
        'nombre' => (string) $row['nombre'],
        'tipo' => (string) $row['tipo'],
        'plazoMeses' => (int) $row['plazo_meses'],
        'plazo' => ((int) $row['plazo_meses']) . ' MESES',
        'tasaAnual' => $tasaAnual,
        'tasaMensual' => round($tasaAnual / 12.0, 4), // display opcional (efectiva mensual ≈ anual/12)
        'monto' => round((float) $row['monto'], 2),
        'moneda' => (string) $row['moneda'],
        'fechaInicio' => $row['fecha_inicio'] ?? null,
        'fechaDesembolso' => $row['fecha_desembolso'] ?? null,
        'saldoInicialCorte' => isset($row['saldo_inicial_corte']) && $row['saldo_inicial_corte'] !== null
            ? round((float) $row['saldo_inicial_corte'], 2)
            : null,
        'fechaUltimoVencimientoPrevio' => $row['fecha_ultimo_vencimiento_previo'] ?? null,
        'fechaCuotaCorte' => $row['fecha_cuota_corte'] ?? null,
        'diasInteresCorte' => isset($row['dias_interes_corte']) && $row['dias_interes_corte'] !== null
            ? (int) $row['dias_interes_corte']
            : null,
        'periodoGraciaMeses' => (int) ($row['periodo_gracia_meses'] ?? 0),
        'graciaTipo' => (string) ($row['gracia_tipo'] ?? 'parcial'),
        'reglaVencimiento' => (string) ($row['regla_vencimiento'] ?? 'fijo'),
        'tasaSeguroMensual' => round((float) ($row['tasa_seguro_mensual'] ?? 0.0075), 6),
        'seguroModo' => (string) ($row['seguro_modo'] ?? 'auto'),
        'seguroModalidad' => (string) ($row['seguro_modalidad'] ?? 'incluido'),
        'seguroFijo' => round((float) ($row['seguro_fijo'] ?? 0), 2),
        'seguroMensual' => round((float) ($row['seguro_fijo'] ?? 0), 2),
        'hasCronogramaPdf' => $hasPdf,
        'cronogramaPdf' => $hasPdf ? [
            'nombre' => $row['cronograma_pdf_nombre'] ?? null,
            'mime' => $row['cronograma_pdf_mime'] ?? null,
            'size' => isset($row['cronograma_pdf_size']) ? (int) $row['cronograma_pdf_size'] : null,
            'hash' => $row['cronograma_pdf_hash'] ?? null,
            'uploadedAt' => $row['cronograma_pdf_at'] ?? null,
        ] : null,
        'notas' => $row['notas'] ?? null,
        'cashFlowSync' => ((int) ($row['cash_flow_sync'] ?? 0)) === 1,
        'cashFlowCategory' => $row['cash_flow_category'] ?? 'Préstamos',
        'cashFlowSubcategory' => $row['cash_flow_subcategory'] ?? null,
        'cashFlowConcept' => $row['cash_flow_concept'] ?? null,
        'createdByNombre' => $row['created_by_nombre'] ?? null,
        'createdAt' => $row['created_at'] ?? null,
        'updatedAt' => $row['updated_at'] ?? null,
        'cuotas' => $cuotas,
        'cuotasPagadas' => $summary['cuotasPagadas'],
        'cuotasPendientes' => $summary['cuotasPendientes'],
        'saldoCapital' => $summary['saldoCapital'],
        'totalCuotas' => $summary['totalCuotas'],
        'totalInteres' => $summary['totalInteres'],
        'totalAmortizacion' => $summary['totalAmortizacion'],
        'proximoVencimiento' => $summary['proximaCuota']['fechaVencimiento'] ?? null,
        'proximaCuotaNro' => $summary['proximaCuota']['nroCuota'] ?? null,
        'proximaCuotaMonto' => $summary['proximaCuota']['cuota'] ?? null,
    ];
}

function grooflow_prestamos_find(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM grooflow_prestamos WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Préstamo no encontrado');
    }

    return $row;
}

function grooflow_prestamos_capabilities(PDO $pdo): array
{
    return [
        'canView' => grooflow_prestamos_can($pdo, 'ver'),
        'canAdd' => grooflow_prestamos_can($pdo, 'agregar'),
        'canEdit' => grooflow_prestamos_can($pdo, 'editar'),
        'canDelete' => grooflow_prestamos_can($pdo, 'eliminar'),
        'canConfigure' => grooflow_prestamos_can($pdo, 'configurar'),
        'estados' => GROOFLOW_PRESTAMOS_ESTADOS,
        'tipos' => GROOFLOW_PRESTAMOS_TIPOS,
        'monedas' => GROOFLOW_PRESTAMOS_MONEDAS,
    ];
}

function grooflow_prestamos_stats(PDO $pdo): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'ver');
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $ym = (new DateTimeImmutable('today'))->format('Y-m');

    $activos = (int) $pdo->query("SELECT COUNT(*) FROM grooflow_prestamos WHERE estado = 'ACTIVO'")->fetchColumn();
    $total = (int) $pdo->query('SELECT COUNT(*) FROM grooflow_prestamos')->fetchColumn();

    $saldoStmt = $pdo->query("
        SELECT p.moneda,
               COALESCE(SUM(
                 CASE
                   WHEN c.id IS NULL THEN 0
                   WHEN c.pagado = 0 AND c.nro_cuota = (
                     SELECT MIN(c2.nro_cuota) FROM grooflow_prestamos_cuotas c2
                     WHERE c2.prestamo_id = p.id AND c2.pagado = 0
                   ) THEN (c.saldo_capital + c.amortizacion)
                   ELSE 0
                 END
               ), 0) saldo
        FROM grooflow_prestamos p
        LEFT JOIN grooflow_prestamos_cuotas c ON c.prestamo_id = p.id
        WHERE p.estado = 'ACTIVO'
        GROUP BY p.moneda
    ");
    $saldoPorMoneda = ['SOLES' => 0.0, 'DOLARES' => 0.0];
    foreach ($saldoStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $m = (string) $row['moneda'];
        $saldoPorMoneda[$m] = round((float) $row['saldo'], 2);
    }

    $cuotasMes = $pdo->prepare("
        SELECT p.moneda, COUNT(*) n, COALESCE(SUM(c.cuota),0) monto
        FROM grooflow_prestamos_cuotas c
        JOIN grooflow_prestamos p ON p.id = c.prestamo_id
        WHERE c.pagado = 0 AND DATE_FORMAT(c.fecha_vencimiento, '%Y-%m') = ?
          AND p.estado = 'ACTIVO'
        GROUP BY p.moneda
    ");
    $cuotasMes->execute([$ym]);
    $mesPorMoneda = ['SOLES' => ['n' => 0, 'monto' => 0.0], 'DOLARES' => ['n' => 0, 'monto' => 0.0]];
    foreach ($cuotasMes->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $mesPorMoneda[(string) $row['moneda']] = [
            'n' => (int) $row['n'],
            'monto' => round((float) $row['monto'], 2),
        ];
    }

    $vencidas = $pdo->prepare("
        SELECT COUNT(*) FROM grooflow_prestamos_cuotas c
        JOIN grooflow_prestamos p ON p.id = c.prestamo_id
        WHERE c.pagado = 0 AND c.fecha_vencimiento < ? AND p.estado = 'ACTIVO'
    ");
    $vencidas->execute([$today]);
    $nVencidas = (int) $vencidas->fetchColumn();

    $prox7 = $pdo->prepare("
        SELECT COUNT(*) FROM grooflow_prestamos_cuotas c
        JOIN grooflow_prestamos p ON p.id = c.prestamo_id
        WHERE c.pagado = 0 AND c.fecha_vencimiento BETWEEN ? AND DATE_ADD(?, INTERVAL 7 DAY)
          AND p.estado = 'ACTIVO'
    ");
    $prox7->execute([$today, $today]);
    $nProx7 = (int) $prox7->fetchColumn();

    $porTipo = [];
    $tipoStmt = $pdo->query("
        SELECT tipo, COUNT(*) n FROM grooflow_prestamos
        WHERE estado = 'ACTIVO' GROUP BY tipo ORDER BY n DESC
    ");
    foreach ($tipoStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $porTipo[] = ['tipo' => (string) $row['tipo'], 'n' => (int) $row['n']];
    }

    return [
        'activos' => $activos,
        'total' => $total,
        'saldoPorMoneda' => $saldoPorMoneda,
        'cuotasMes' => $mesPorMoneda,
        'cuotasVencidas' => $nVencidas,
        'cuotasProximos7' => $nProx7,
        'porTipo' => $porTipo,
        'periodo' => $ym,
    ];
}

/** @return list<array<string, mixed>> */
function grooflow_prestamos_list(PDO $pdo, array $query): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'ver');

    $where = ['1=1'];
    $params = [];
    $q = trim((string) ($query['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(p.nombre LIKE ? OR p.motivo LIKE ? OR CAST(p.nro_credito AS CHAR) LIKE ?)';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $estado = strtoupper(trim((string) ($query['estado'] ?? '')));
    if ($estado !== '' && $estado !== 'TODOS') {
        $where[] = 'p.estado = ?';
        $params[] = $estado;
    }
    $tipo = strtoupper(trim((string) ($query['tipo'] ?? '')));
    if ($tipo !== '' && $tipo !== 'TODOS') {
        $where[] = 'p.tipo = ?';
        $params[] = $tipo;
    }
    $moneda = strtoupper(trim((string) ($query['moneda'] ?? '')));
    if ($moneda !== '' && $moneda !== 'TODAS') {
        $where[] = 'p.moneda = ?';
        $params[] = grooflow_prestamos_normalize_moneda($moneda);
    }

    $sql = 'SELECT p.* FROM grooflow_prestamos p WHERE ' . implode(' AND ', $where)
        . ' ORDER BY p.estado ASC, p.nro_credito ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out[] = grooflow_prestamos_row_to_app($pdo, $row, true);
    }

    return $out;
}

/** @return list<array<string, mixed>> */
function grooflow_prestamos_list_cuotas(PDO $pdo, array $query): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'ver');

    $where = ['1=1'];
    $params = [];
    $q = trim((string) ($query['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(p.nombre LIKE ? OR p.motivo LIKE ? OR CAST(p.nro_credito AS CHAR) LIKE ?)';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $estado = strtoupper(trim((string) ($query['estado'] ?? '')));
    if ($estado !== '' && $estado !== 'TODOS') {
        $where[] = 'p.estado = ?';
        $params[] = $estado;
    }
    $tipo = strtoupper(trim((string) ($query['tipo'] ?? '')));
    if ($tipo !== '' && $tipo !== 'TODOS') {
        $where[] = 'p.tipo = ?';
        $params[] = $tipo;
    }
    $moneda = strtoupper(trim((string) ($query['moneda'] ?? '')));
    if ($moneda !== '' && $moneda !== 'TODAS') {
        $where[] = 'p.moneda = ?';
        $params[] = grooflow_prestamos_normalize_moneda($moneda);
    }
    $anio = (int) ($query['anio'] ?? 0);
    if ($anio > 2000) {
        $where[] = 'c.anio = ?';
        $params[] = $anio;
    }
    $mes = (int) ($query['mes'] ?? 0);
    if ($mes >= 1 && $mes <= 12) {
        $where[] = 'MONTH(c.fecha_vencimiento) = ?';
        $params[] = $mes;
    }
    $pagado = strtolower(trim((string) ($query['pagado'] ?? '')));
    if ($pagado === '1' || $pagado === 'pagado' || $pagado === 'si') {
        $where[] = 'c.pagado = 1';
    } elseif ($pagado === '0' || $pagado === 'pendiente' || $pagado === 'no') {
        $where[] = 'c.pagado = 0';
    }
    $vista = strtolower(trim((string) ($query['vista'] ?? '')));
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    if ($vista === 'vencidas') {
        $where[] = 'c.pagado = 0 AND c.fecha_vencimiento < ?';
        $params[] = $today;
    } elseif ($vista === 'mes') {
        $where[] = "DATE_FORMAT(c.fecha_vencimiento, '%Y-%m') = ?";
        $params[] = (new DateTimeImmutable('today'))->format('Y-m');
    } elseif ($vista === 'proximas') {
        $where[] = 'c.pagado = 0 AND c.fecha_vencimiento BETWEEN ? AND DATE_ADD(?, INTERVAL 30 DAY)';
        $params[] = $today;
        $params[] = $today;
    }

    $sql = '
        SELECT c.*, p.nro_credito, p.estado AS prestamo_estado, p.motivo, p.nombre, p.tipo,
               p.plazo_meses, p.tasa_mensual, p.monto AS prestamo_monto, p.moneda, p.fecha_inicio
        FROM grooflow_prestamos_cuotas c
        JOIN grooflow_prestamos p ON p.id = c.prestamo_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY c.fecha_vencimiento ASC, p.nro_credito ASC, c.nro_cuota ASC
        LIMIT 2000
    ';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $cuota = grooflow_prestamos_cuota_to_app($row);
        $out[] = $cuota + [
            'nroCredito' => (int) $row['nro_credito'],
            'estado' => (string) $row['prestamo_estado'],
            'motivo' => (string) $row['motivo'],
            'nombre' => (string) $row['nombre'],
            'tipo' => (string) $row['tipo'],
            'plazo' => ((int) $row['plazo_meses']) . ' MESES',
            'plazoMeses' => (int) $row['plazo_meses'],
            'tasaAnual' => round((float) $row['tasa_mensual'], 4),
            'tasaMensual' => round(((float) $row['tasa_mensual']) / 12.0, 4),
            'monto' => round((float) $row['prestamo_monto'], 2),
            'moneda' => (string) $row['moneda'],
            'fechaInicio' => $row['fecha_inicio'] ?? null,
            'pagadoLabel' => ((int) $row['pagado']) === 1 ? 'PAGADO' : 'PENDIENTE',
        ];
    }

    return $out;
}

function grooflow_prestamos_insert_cuotas(PDO $pdo, int $prestamoId, array $cuotas): void
{
    $hasLocked = grooflow_prestamos_column_exists($pdo, 'grooflow_prestamos_cuotas', 'locked');
    $hasGracia = grooflow_prestamos_column_exists($pdo, 'grooflow_prestamos_cuotas', 'en_gracia');
    $cols = 'prestamo_id, nro_cuota, fecha_vencimiento, mes_vencimiento, anio,
            saldo_capital, amortizacion, interes, seguro_desgravamen, cuota, pagado,
            pagado_at, pagado_by, pagado_by_nombre';
    $vals = '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?';
    if ($hasLocked) {
        $cols .= ', locked';
        $vals .= ', ?';
    }
    if ($hasGracia) {
        $cols .= ', en_gracia';
        $vals .= ', ?';
    }
    $stmt = $pdo->prepare("INSERT INTO grooflow_prestamos_cuotas ({$cols}) VALUES ({$vals})");
    foreach ($cuotas as $c) {
        $pagado = !empty($c['pagado']) ? 1 : 0;
        $pagadoAt = $pagado ? ($c['pagadoAt'] ?? $c['fechaPago'] ?? null) : null;
        $params = [
            $prestamoId,
            (int) $c['nroCuota'],
            (string) $c['fechaVencimiento'],
            (string) $c['mesVencimiento'],
            (int) $c['anio'],
            round((float) $c['saldoCapital'], 2),
            round((float) $c['amortizacion'], 2),
            round((float) $c['interes'], 2),
            round((float) ($c['seguroDesgravamen'] ?? 0), 2),
            round((float) $c['cuota'], 2),
            $pagado,
            $pagadoAt,
            $pagado ? ($c['pagadoBy'] ?? null) : null,
            $pagado ? ($c['pagadoByNombre'] ?? null) : null,
        ];
        if ($hasLocked) {
            $params[] = !empty($c['locked']) ? 1 : 0;
        }
        if ($hasGracia) {
            $params[] = !empty($c['enGracia']) ? 1 : 0;
        }
        $stmt->execute($params);
    }
}

/**
 * @return array<int, array{pagado:bool,pagadoAt:?string,pagadoBy:?int,pagadoByNombre:?string}>
 */
function grooflow_prestamos_load_pagos_by_nro(PDO $pdo, int $prestamoId): array
{
    $stmt = $pdo->prepare('
        SELECT nro_cuota, pagado, pagado_at, pagado_by, pagado_by_nombre
        FROM grooflow_prestamos_cuotas
        WHERE prestamo_id = ? AND pagado = 1
    ');
    $stmt->execute([$prestamoId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $out[(int) $r['nro_cuota']] = [
            'pagado' => true,
            'pagadoAt' => $r['pagado_at'] ?? null,
            'pagadoBy' => isset($r['pagado_by']) ? (int) $r['pagado_by'] : null,
            'pagadoByNombre' => $r['pagado_by_nombre'] ?? null,
        ];
    }

    return $out;
}

/** @param list<array<string,mixed>> $schedule */
function grooflow_prestamos_merge_pagos_into_schedule(array $schedule, array $pagosByNro): array
{
    foreach ($schedule as &$c) {
        $nro = (int) ($c['nroCuota'] ?? 0);
        if ($nro > 0 && isset($pagosByNro[$nro])) {
            $p = $pagosByNro[$nro];
            $c['pagado'] = true;
            $c['pagadoAt'] = $p['pagadoAt'];
            $c['pagadoBy'] = $p['pagadoBy'];
            $c['pagadoByNombre'] = $p['pagadoByNombre'];
        }
    }
    unset($c);

    return $schedule;
}

function grooflow_prestamos_create(PDO $pdo, array $data): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'agregar');
    [, $userId, $userName] = grooflow_prestamos_user();

    $nro = (int) ($data['nroCredito'] ?? 0);
    if ($nro <= 0) {
        $nro = grooflow_prestamos_next_nro($pdo);
    }
    $motivo = grooflow_prestamos_str($data['motivo'] ?? '', 190);
    $nombre = grooflow_prestamos_str($data['nombre'] ?? '', 190);
    if ($motivo === '') {
        throw new GrooflowValidation(['motivo' => 'Indica el motivo del crédito.']);
    }
    if ($nombre === '') {
        throw new GrooflowValidation(['nombre' => 'Indica el nombre del deudor.']);
    }
    $tipo = grooflow_prestamos_normalize_tipo($data['tipo'] ?? 'TERCEROS');
    $plazo = (int) ($data['plazoMeses'] ?? 0);
    if ($plazo <= 0 && preg_match('/(\d+)/', (string) ($data['plazo'] ?? ''), $m) === 1) {
        $plazo = (int) $m[1];
    }
    $tasa = grooflow_prestamos_resolve_tasa_anual($data, 0.0);
    $monto = grooflow_prestamos_money($data['monto'] ?? 0);
    $moneda = grooflow_prestamos_normalize_moneda($data['moneda'] ?? 'SOLES');
    $estado = grooflow_prestamos_normalize_estado($data['estado'] ?? 'ACTIVO');
    $fechaDesembolso = grooflow_prestamos_date($data['fechaDesembolso'] ?? null, 'fechaDesembolso');
    $fechaInicio = grooflow_prestamos_date($data['fechaInicio'] ?? null, 'fechaInicio');
    $gracia = max(0, (int) ($data['periodoGraciaMeses'] ?? $data['graciaMeses'] ?? 0));
    $graciaTipo = grooflow_prestamos_normalize_gracia_tipo($data['graciaTipo'] ?? 'parcial');
    $reglaVencimiento = grooflow_prestamos_normalize_regla_vencimiento($data['reglaVencimiento'] ?? 'fijo');
    $seguroModo = grooflow_prestamos_normalize_seguro_modo($data['seguroModo'] ?? 'auto');
    $seguroModalidad = grooflow_prestamos_normalize_seguro_modalidad($data['seguroModalidad'] ?? 'incluido');
    $tasaSeguro = array_key_exists('tasaSeguroMensual', $data)
        ? grooflow_prestamos_rate6($data['tasaSeguroMensual'])
        : 0.0075;
    $seguroFijo = grooflow_prestamos_money($data['seguroFijo'] ?? $data['seguroMensual'] ?? 0);
    $saldoInicialCorte = array_key_exists('saldoInicialCorte', $data) && $data['saldoInicialCorte'] !== null && $data['saldoInicialCorte'] !== ''
        ? grooflow_prestamos_money($data['saldoInicialCorte'])
        : null;
    $fechaUltimoVencimientoPrevio = array_key_exists('fechaUltimoVencimientoPrevio', $data)
        ? grooflow_prestamos_date($data['fechaUltimoVencimientoPrevio'] ?? null, 'fechaUltimoVencimientoPrevio')
        : null;
    $fechaCuotaCorte = array_key_exists('fechaCuotaCorte', $data)
        ? grooflow_prestamos_date($data['fechaCuotaCorte'] ?? null, 'fechaCuotaCorte')
        : null;
    $diasInteresCorte = (array_key_exists('diasInteresCorte', $data) && $data['diasInteresCorte'] !== null && $data['diasInteresCorte'] !== '' && (int) $data['diasInteresCorte'] > 0)
        ? (int) $data['diasInteresCorte']
        : null;
    $notas = grooflow_prestamos_str($data['notas'] ?? '', 2000) ?: null;
    $primeraCuota = grooflow_prestamos_primera_cuota($fechaInicio, $fechaDesembolso);
    if ($fechaInicio === null) {
        $fechaInicio = $primeraCuota;
    }

    $dup = $pdo->prepare('SELECT id FROM grooflow_prestamos WHERE nro_credito = ? LIMIT 1');
    $dup->execute([$nro]);
    if ($dup->fetchColumn()) {
        throw new GrooflowValidation(['nroCredito' => 'Ya existe un crédito con ese número.']);
    }

    $cuotasInput = $data['cuotas'] ?? null;
    if (is_array($cuotasInput) && $cuotasInput !== []) {
        $schedule = [];
        foreach ($cuotasInput as $i => $c) {
            if (!is_array($c)) {
                continue;
            }
            $fecha = grooflow_prestamos_date($c['fechaVencimiento'] ?? null);
            if ($fecha === null) {
                continue;
            }
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha) ?: new DateTimeImmutable($fecha);
            $schedule[] = [
                'nroCuota' => (int) ($c['nroCuota'] ?? ($i + 1)),
                'fechaVencimiento' => $fecha,
                'mesVencimiento' => (string) ($c['mesVencimiento'] ?? grooflow_prestamos_mes_label($dt)),
                'anio' => (int) ($c['anio'] ?? $dt->format('Y')),
                'dias' => isset($c['dias']) ? (int) $c['dias'] : null,
                'saldoCapital' => grooflow_prestamos_money($c['saldoCapital'] ?? 0),
                'amortizacion' => grooflow_prestamos_money($c['amortizacion'] ?? 0),
                'interes' => grooflow_prestamos_money($c['interes'] ?? 0),
                'seguroDesgravamen' => grooflow_prestamos_money($c['seguroDesgravamen'] ?? 0),
                'cuota' => grooflow_prestamos_money($c['cuota'] ?? 0),
                'locked' => !empty($c['locked']),
                'enGracia' => !empty($c['enGracia']),
                'pagado' => !empty($c['pagado']),
                'fechaPago' => grooflow_prestamos_date($c['fechaPago'] ?? null),
                'montoPagado' => isset($c['montoPagado']) ? grooflow_prestamos_money($c['montoPagado']) : null,
            ];
        }
        if ($plazo <= 0) {
            $plazo = count($schedule);
        }
    } else {
        $tasaConvencion = (string) ($data['tasaConvencion'] ?? 'sbs');
        $schedule = grooflow_prestamos_build_schedule(
            $monto,
            $tasa,
            $plazo,
            $primeraCuota,
            $gracia,
            $seguroModo,
            $tasaSeguro,
            $seguroFijo,
            $tasaConvencion,
            $fechaDesembolso,
            $reglaVencimiento,
            $graciaTipo,
            $seguroModalidad,
            null,
            $saldoInicialCorte,
            $fechaUltimoVencimientoPrevio,
            $fechaCuotaCorte,
            $diasInteresCorte
        );
    }

    $pdo->beginTransaction();
    try {
        $cashFlow = grooflow_prestamos_resolve_cash_flow($data, null);
        $ins = $pdo->prepare('
            INSERT INTO grooflow_prestamos (
                nro_credito, estado, motivo, nombre, tipo, plazo_meses, tasa_mensual,
                monto, moneda, fecha_inicio, fecha_desembolso, periodo_gracia_meses,
                gracia_tipo, regla_vencimiento,
                tasa_seguro_mensual, seguro_modo, seguro_modalidad, seguro_fijo,
                saldo_inicial_corte, fecha_ultimo_vencimiento_previo, fecha_cuota_corte, dias_interes_corte,
                notas, cash_flow_sync, cash_flow_category, cash_flow_subcategory, cash_flow_concept,
                created_by, created_by_nombre
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $ins->execute([
            $nro, $estado, $motivo, $nombre, $tipo, $plazo, $tasa,
            $monto, $moneda, $fechaInicio, $fechaDesembolso, $gracia,
            $graciaTipo, $reglaVencimiento,
            $tasaSeguro, $seguroModo, $seguroModalidad, $seguroFijo,
            $saldoInicialCorte, $fechaUltimoVencimientoPrevio, $fechaCuotaCorte, $diasInteresCorte,
            $notas,
            $cashFlow['sync'], $cashFlow['category'], $cashFlow['subcategory'], $cashFlow['concept'],
            $userId ?: null, $userName,
        ]);
        $id = (int) $pdo->lastInsertId();
        grooflow_prestamos_insert_cuotas($pdo, $id, $schedule);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return grooflow_prestamos_row_to_app($pdo, grooflow_prestamos_find($pdo, $id), true);
}

function grooflow_prestamos_update(PDO $pdo, int $id, array $data): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    $row = grooflow_prestamos_find($pdo, $id);

    $motivo = array_key_exists('motivo', $data)
        ? grooflow_prestamos_str($data['motivo'], 190)
        : (string) $row['motivo'];
    $nombre = array_key_exists('nombre', $data)
        ? grooflow_prestamos_str($data['nombre'], 190)
        : (string) $row['nombre'];
    if ($motivo === '' || $nombre === '') {
        throw new GrooflowValidation(['motivo' => 'Motivo y nombre son obligatorios.']);
    }
    $tipo = array_key_exists('tipo', $data)
        ? grooflow_prestamos_normalize_tipo($data['tipo'])
        : (string) $row['tipo'];
    $estado = array_key_exists('estado', $data)
        ? grooflow_prestamos_normalize_estado($data['estado'])
        : (string) $row['estado'];
    $moneda = array_key_exists('moneda', $data)
        ? grooflow_prestamos_normalize_moneda($data['moneda'])
        : (string) $row['moneda'];
    $tasa = (array_key_exists('tasaAnual', $data) || array_key_exists('tasaMensual', $data))
        ? grooflow_prestamos_resolve_tasa_anual($data, (float) $row['tasa_mensual'])
        : (float) $row['tasa_mensual'];
    $monto = array_key_exists('monto', $data)
        ? grooflow_prestamos_money($data['monto'])
        : (float) $row['monto'];
    $plazo = array_key_exists('plazoMeses', $data)
        ? (int) $data['plazoMeses']
        : (int) $row['plazo_meses'];
    if ($plazo <= 0 && preg_match('/(\d+)/', (string) ($data['plazo'] ?? ''), $m) === 1) {
        $plazo = (int) $m[1];
    }
    $fechaInicio = array_key_exists('fechaInicio', $data)
        ? (grooflow_prestamos_date($data['fechaInicio']) ?? $row['fecha_inicio'])
        : $row['fecha_inicio'];
    $fechaDesembolso = array_key_exists('fechaDesembolso', $data)
        ? grooflow_prestamos_date($data['fechaDesembolso'], 'fechaDesembolso')
        : ($row['fecha_desembolso'] ?? null);
    $gracia = array_key_exists('periodoGraciaMeses', $data) || array_key_exists('graciaMeses', $data)
        ? max(0, (int) ($data['periodoGraciaMeses'] ?? $data['graciaMeses'] ?? 0))
        : (int) ($row['periodo_gracia_meses'] ?? 0);
    $graciaTipo = array_key_exists('graciaTipo', $data)
        ? grooflow_prestamos_normalize_gracia_tipo($data['graciaTipo'])
        : grooflow_prestamos_normalize_gracia_tipo($row['gracia_tipo'] ?? 'parcial');
    $reglaVencimiento = array_key_exists('reglaVencimiento', $data)
        ? grooflow_prestamos_normalize_regla_vencimiento($data['reglaVencimiento'])
        : grooflow_prestamos_normalize_regla_vencimiento($row['regla_vencimiento'] ?? 'fijo');
    $seguroModo = array_key_exists('seguroModo', $data)
        ? grooflow_prestamos_normalize_seguro_modo($data['seguroModo'])
        : (string) ($row['seguro_modo'] ?? 'auto');
    $seguroModalidad = array_key_exists('seguroModalidad', $data)
        ? grooflow_prestamos_normalize_seguro_modalidad($data['seguroModalidad'])
        : grooflow_prestamos_normalize_seguro_modalidad($row['seguro_modalidad'] ?? 'incluido');
    $tasaSeguro = array_key_exists('tasaSeguroMensual', $data)
        ? grooflow_prestamos_rate6($data['tasaSeguroMensual'])
        : (float) ($row['tasa_seguro_mensual'] ?? 0.0075);
    $seguroFijo = (array_key_exists('seguroFijo', $data) || array_key_exists('seguroMensual', $data))
        ? grooflow_prestamos_money($data['seguroFijo'] ?? $data['seguroMensual'] ?? 0)
        : (float) ($row['seguro_fijo'] ?? 0);
    if (array_key_exists('saldoInicialCorte', $data)) {
        $saldoInicialCorte = ($data['saldoInicialCorte'] === null || $data['saldoInicialCorte'] === '')
            ? null
            : grooflow_prestamos_money($data['saldoInicialCorte']);
    } else {
        $saldoInicialCorte = isset($row['saldo_inicial_corte']) && $row['saldo_inicial_corte'] !== null
            ? (float) $row['saldo_inicial_corte']
            : null;
    }
    if (array_key_exists('fechaUltimoVencimientoPrevio', $data)) {
        $fechaUltimoVencimientoPrevio = ($data['fechaUltimoVencimientoPrevio'] === null || $data['fechaUltimoVencimientoPrevio'] === '')
            ? null
            : grooflow_prestamos_date($data['fechaUltimoVencimientoPrevio'], 'fechaUltimoVencimientoPrevio');
    } else {
        $fechaUltimoVencimientoPrevio = $row['fecha_ultimo_vencimiento_previo'] ?? null;
    }
    if (array_key_exists('fechaCuotaCorte', $data)) {
        $fechaCuotaCorte = ($data['fechaCuotaCorte'] === null || $data['fechaCuotaCorte'] === '')
            ? null
            : grooflow_prestamos_date($data['fechaCuotaCorte'], 'fechaCuotaCorte');
    } else {
        $fechaCuotaCorte = $row['fecha_cuota_corte'] ?? null;
    }
    if (array_key_exists('diasInteresCorte', $data)) {
        $diasInteresCorte = ($data['diasInteresCorte'] === null || $data['diasInteresCorte'] === '' || (int) $data['diasInteresCorte'] <= 0)
            ? null
            : (int) $data['diasInteresCorte'];
    } else {
        $diasInteresCorte = isset($row['dias_interes_corte']) && $row['dias_interes_corte'] !== null
            ? (int) $row['dias_interes_corte']
            : null;
    }
    $notas = array_key_exists('notas', $data)
        ? (grooflow_prestamos_str($data['notas'], 2000) ?: null)
        : ($row['notas'] ?? null);
    $cashFlow = grooflow_prestamos_resolve_cash_flow($data, $row);

    $nro = array_key_exists('nroCredito', $data) ? (int) $data['nroCredito'] : (int) $row['nro_credito'];
    if ($nro !== (int) $row['nro_credito']) {
        $dup = $pdo->prepare('SELECT id FROM grooflow_prestamos WHERE nro_credito = ? AND id <> ? LIMIT 1');
        $dup->execute([$nro, $id]);
        if ($dup->fetchColumn()) {
            throw new GrooflowValidation(['nroCredito' => 'Ya existe un crédito con ese número.']);
        }
    }

    $upd = $pdo->prepare('
        UPDATE grooflow_prestamos SET
            nro_credito = ?, estado = ?, motivo = ?, nombre = ?, tipo = ?,
            plazo_meses = ?, tasa_mensual = ?, monto = ?, moneda = ?,
            fecha_inicio = ?, fecha_desembolso = ?, periodo_gracia_meses = ?,
            gracia_tipo = ?, regla_vencimiento = ?,
            tasa_seguro_mensual = ?, seguro_modo = ?, seguro_modalidad = ?, seguro_fijo = ?,
            saldo_inicial_corte = ?, fecha_ultimo_vencimiento_previo = ?, fecha_cuota_corte = ?, dias_interes_corte = ?,
            notas = ?,
            cash_flow_sync = ?, cash_flow_category = ?, cash_flow_subcategory = ?, cash_flow_concept = ?
        WHERE id = ?
    ');
    $upd->execute([
        $nro, $estado, $motivo, $nombre, $tipo, $plazo, $tasa, $monto, $moneda,
        $fechaInicio, $fechaDesembolso, $gracia, $graciaTipo, $reglaVencimiento,
        $tasaSeguro, $seguroModo, $seguroModalidad, $seguroFijo,
        $saldoInicialCorte, $fechaUltimoVencimientoPrevio, $fechaCuotaCorte, $diasInteresCorte,
        $notas,
        $cashFlow['sync'], $cashFlow['category'], $cashFlow['subcategory'], $cashFlow['concept'],
        $id,
    ]);

    return grooflow_prestamos_row_to_app($pdo, grooflow_prestamos_find($pdo, $id), true);
}

function grooflow_prestamos_delete(PDO $pdo, int $id): void
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'eliminar');
    grooflow_prestamos_find($pdo, $id);
    grooflow_prestamos_forget_pdf($pdo, $id);
    $pdo->prepare('DELETE FROM grooflow_prestamos WHERE id = ?')->execute([$id]);
}

/** Programa el borrado del PDF en object storage (si aplica) al eliminar el registro. */
function grooflow_prestamos_forget_pdf(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('SELECT data FROM grooflow_prestamos_pdf WHERE prestamo_id = ?');
    $stmt->execute([$id]);
    $stored = $stmt->fetchColumn();
    if (is_string($stored)) {
        grooflow_blob_forget($stored);
    }
}

function grooflow_prestamos_regenerar(PDO $pdo, int $id, array $data): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    $row = grooflow_prestamos_find($pdo, $id);

    $clearPagos = !empty($data['clearPagos']);
    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM grooflow_prestamos_cuotas WHERE prestamo_id = ? AND pagado = 1');
    $cntStmt->execute([$id]);
    $paid = (int) $cntStmt->fetchColumn();
    if ($paid > 0 && empty($data['force']) && $clearPagos) {
        throw new RuntimeException('Hay cuotas pagadas. Marca force=true para regenerar borrando marcas de pago.');
    }

    // Preservar marcas de pago por nro_cuota (salvo clearPagos explícito).
    $pagosByNro = $clearPagos ? [] : grooflow_prestamos_load_pagos_by_nro($pdo, $id);

    $monto = array_key_exists('monto', $data) ? grooflow_prestamos_money($data['monto']) : (float) $row['monto'];
    $tasa = (array_key_exists('tasaAnual', $data) || array_key_exists('tasaMensual', $data))
        ? grooflow_prestamos_resolve_tasa_anual($data, (float) $row['tasa_mensual'])
        : (float) $row['tasa_mensual'];
    $plazo = array_key_exists('plazoMeses', $data) ? (int) $data['plazoMeses'] : (int) $row['plazo_meses'];
    $fechaDesembolso = array_key_exists('fechaDesembolso', $data)
        ? grooflow_prestamos_date($data['fechaDesembolso'], 'fechaDesembolso')
        : ($row['fecha_desembolso'] ?? null);
    $fechaInicio = array_key_exists('fechaInicio', $data)
        ? grooflow_prestamos_date($data['fechaInicio'], 'fechaInicio')
        : ($row['fecha_inicio'] ?? null);
    $gracia = array_key_exists('periodoGraciaMeses', $data) || array_key_exists('graciaMeses', $data)
        ? max(0, (int) ($data['periodoGraciaMeses'] ?? $data['graciaMeses'] ?? 0))
        : (int) ($row['periodo_gracia_meses'] ?? 0);
    $graciaTipo = array_key_exists('graciaTipo', $data)
        ? grooflow_prestamos_normalize_gracia_tipo($data['graciaTipo'])
        : grooflow_prestamos_normalize_gracia_tipo($row['gracia_tipo'] ?? 'parcial');
    $reglaVencimiento = array_key_exists('reglaVencimiento', $data)
        ? grooflow_prestamos_normalize_regla_vencimiento($data['reglaVencimiento'])
        : grooflow_prestamos_normalize_regla_vencimiento($row['regla_vencimiento'] ?? 'fijo');
    $seguroModo = array_key_exists('seguroModo', $data)
        ? grooflow_prestamos_normalize_seguro_modo($data['seguroModo'])
        : (string) ($row['seguro_modo'] ?? 'auto');
    $seguroModalidad = array_key_exists('seguroModalidad', $data)
        ? grooflow_prestamos_normalize_seguro_modalidad($data['seguroModalidad'])
        : grooflow_prestamos_normalize_seguro_modalidad($row['seguro_modalidad'] ?? 'incluido');
    $tasaSeguro = array_key_exists('tasaSeguroMensual', $data)
        ? grooflow_prestamos_rate6($data['tasaSeguroMensual'])
        : (float) ($row['tasa_seguro_mensual'] ?? 0.0075);
    $seguroFijo = (array_key_exists('seguroFijo', $data) || array_key_exists('seguroMensual', $data))
        ? grooflow_prestamos_money($data['seguroFijo'] ?? $data['seguroMensual'] ?? 0)
        : (float) ($row['seguro_fijo'] ?? 0);
    if (array_key_exists('saldoInicialCorte', $data)) {
        $saldoInicialCorte = ($data['saldoInicialCorte'] === null || $data['saldoInicialCorte'] === '')
            ? null
            : grooflow_prestamos_money($data['saldoInicialCorte']);
    } else {
        $saldoInicialCorte = isset($row['saldo_inicial_corte']) && $row['saldo_inicial_corte'] !== null
            ? (float) $row['saldo_inicial_corte']
            : null;
    }
    if (array_key_exists('fechaUltimoVencimientoPrevio', $data)) {
        $fechaUltimoVencimientoPrevio = ($data['fechaUltimoVencimientoPrevio'] === null || $data['fechaUltimoVencimientoPrevio'] === '')
            ? null
            : grooflow_prestamos_date($data['fechaUltimoVencimientoPrevio'], 'fechaUltimoVencimientoPrevio');
    } else {
        $fechaUltimoVencimientoPrevio = $row['fecha_ultimo_vencimiento_previo'] ?? null;
    }
    if (array_key_exists('fechaCuotaCorte', $data)) {
        $fechaCuotaCorte = ($data['fechaCuotaCorte'] === null || $data['fechaCuotaCorte'] === '')
            ? null
            : grooflow_prestamos_date($data['fechaCuotaCorte'], 'fechaCuotaCorte');
    } else {
        $fechaCuotaCorte = $row['fecha_cuota_corte'] ?? null;
    }
    if (array_key_exists('diasInteresCorte', $data)) {
        $diasInteresCorte = ($data['diasInteresCorte'] === null || $data['diasInteresCorte'] === '' || (int) $data['diasInteresCorte'] <= 0)
            ? null
            : (int) $data['diasInteresCorte'];
    } else {
        $diasInteresCorte = isset($row['dias_interes_corte']) && $row['dias_interes_corte'] !== null
            ? (int) $row['dias_interes_corte']
            : null;
    }
    $primeraCuota = grooflow_prestamos_primera_cuota($fechaInicio, $fechaDesembolso);
    if ($fechaInicio === null) {
        $fechaInicio = $primeraCuota;
    }

    $cuotasInput = $data['cuotas'] ?? null;
    if (is_array($cuotasInput) && $cuotasInput !== []) {
        $schedule = [];
        foreach ($cuotasInput as $i => $c) {
            if (!is_array($c)) {
                continue;
            }
            $fecha = grooflow_prestamos_date($c['fechaVencimiento'] ?? null);
            if ($fecha === null) {
                continue;
            }
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha) ?: new DateTimeImmutable($fecha);
            $schedule[] = [
                'nroCuota' => (int) ($c['nroCuota'] ?? ($i + 1)),
                'fechaVencimiento' => $fecha,
                'mesVencimiento' => (string) ($c['mesVencimiento'] ?? grooflow_prestamos_mes_label($dt)),
                'anio' => (int) ($c['anio'] ?? $dt->format('Y')),
                'dias' => isset($c['dias']) ? (int) $c['dias'] : null,
                'saldoCapital' => grooflow_prestamos_money($c['saldoCapital'] ?? 0),
                'amortizacion' => grooflow_prestamos_money($c['amortizacion'] ?? 0),
                'interes' => grooflow_prestamos_money($c['interes'] ?? 0),
                'seguroDesgravamen' => grooflow_prestamos_money($c['seguroDesgravamen'] ?? 0),
                'cuota' => grooflow_prestamos_money($c['cuota'] ?? 0),
                'locked' => !empty($c['locked']),
                'enGracia' => !empty($c['enGracia']),
                'pagado' => !empty($c['pagado']),
                'pagadoAt' => $c['pagadoAt'] ?? $c['fechaPago'] ?? null,
                'pagadoBy' => $c['pagadoBy'] ?? null,
                'pagadoByNombre' => $c['pagadoByNombre'] ?? null,
            ];
        }
        if ($schedule === []) {
            throw new GrooflowValidation(['cuotas' => 'No se pudo importar ninguna cuota válida.']);
        }
        if ($plazo <= 0) {
            $plazo = count($schedule);
        }
    } else {
        $tasaConvencion = (string) ($data['tasaConvencion'] ?? 'sbs');
        $fechasOverride = null;
        if (!empty($data['respetarFechas']) && is_array($data['cuotasFechas'] ?? null)) {
            $fechasOverride = $data['cuotasFechas'];
        }
        $schedule = grooflow_prestamos_build_schedule(
            $monto,
            $tasa,
            $plazo,
            $primeraCuota,
            $gracia,
            $seguroModo,
            $tasaSeguro,
            $seguroFijo,
            $tasaConvencion,
            $fechaDesembolso,
            $reglaVencimiento,
            $graciaTipo,
            $seguroModalidad,
            $fechasOverride,
            $saldoInicialCorte,
            $fechaUltimoVencimientoPrevio,
            $fechaCuotaCorte,
            $diasInteresCorte
        );
    }

    if ($pagosByNro !== []) {
        $schedule = grooflow_prestamos_merge_pagos_into_schedule($schedule, $pagosByNro);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM grooflow_prestamos_cuotas WHERE prestamo_id = ?')->execute([$id]);
        $pdo->prepare('
            UPDATE grooflow_prestamos SET
                monto = ?, tasa_mensual = ?, plazo_meses = ?, fecha_inicio = ?,
                fecha_desembolso = ?, periodo_gracia_meses = ?,
                gracia_tipo = ?, regla_vencimiento = ?,
                tasa_seguro_mensual = ?, seguro_modo = ?, seguro_modalidad = ?, seguro_fijo = ?,
                saldo_inicial_corte = ?, fecha_ultimo_vencimiento_previo = ?, fecha_cuota_corte = ?, dias_interes_corte = ?
            WHERE id = ?
        ')->execute([
            $monto, $tasa, $plazo, $fechaInicio, $fechaDesembolso, $gracia,
            $graciaTipo, $reglaVencimiento,
            $tasaSeguro, $seguroModo, $seguroModalidad, $seguroFijo,
            $saldoInicialCorte, $fechaUltimoVencimientoPrevio, $fechaCuotaCorte, $diasInteresCorte,
            $id,
        ]);
        grooflow_prestamos_insert_cuotas($pdo, $id, $schedule);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return grooflow_prestamos_row_to_app($pdo, grooflow_prestamos_find($pdo, $id), true);
}

function grooflow_prestamos_update_cuota(PDO $pdo, int $cuotaId, array $data): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    $stmt = $pdo->prepare('SELECT * FROM grooflow_prestamos_cuotas WHERE id = ? LIMIT 1');
    $stmt->execute([$cuotaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Cuota no encontrada');
    }

    $amort = array_key_exists('amortizacion', $data)
        ? grooflow_prestamos_money($data['amortizacion'])
        : (float) $row['amortizacion'];
    $interes = array_key_exists('interes', $data)
        ? grooflow_prestamos_money($data['interes'])
        : (float) $row['interes'];
    $seguro = array_key_exists('seguroDesgravamen', $data)
        ? grooflow_prestamos_money($data['seguroDesgravamen'])
        : (float) $row['seguro_desgravamen'];
    $saldo = array_key_exists('saldoCapital', $data)
        ? grooflow_prestamos_money($data['saldoCapital'])
        : (float) $row['saldo_capital'];
    $cuota = array_key_exists('cuota', $data)
        ? grooflow_prestamos_money($data['cuota'])
        : round($amort + $interes + $seguro, 2);
    $fecha = array_key_exists('fechaVencimiento', $data)
        ? (grooflow_prestamos_date($data['fechaVencimiento']) ?? (string) $row['fecha_vencimiento'])
        : (string) $row['fecha_vencimiento'];
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha) ?: new DateTimeImmutable($fecha);
    $mes = (string) ($data['mesVencimiento'] ?? grooflow_prestamos_mes_label($dt));
    $anio = (int) ($data['anio'] ?? $dt->format('Y'));
    $nota = array_key_exists('nota', $data)
        ? (grooflow_prestamos_str($data['nota'], 400) ?: null)
        : ($row['nota'] ?? null);

    $upd = $pdo->prepare('
        UPDATE grooflow_prestamos_cuotas SET
            fecha_vencimiento = ?, mes_vencimiento = ?, anio = ?,
            saldo_capital = ?, amortizacion = ?, interes = ?, seguro_desgravamen = ?,
            cuota = ?, nota = ?
        WHERE id = ?
    ');
    $upd->execute([$fecha, $mes, $anio, $saldo, $amort, $interes, $seguro, $cuota, $nota, $cuotaId]);

    $stmt->execute([$cuotaId]);
    $fresh = $stmt->fetch(PDO::FETCH_ASSOC);

    return grooflow_prestamos_cuota_to_app($fresh ?: $row);
}

function grooflow_prestamos_marcar_cuota(PDO $pdo, int $cuotaId, array $data): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    [, $userId, $userName] = grooflow_prestamos_user();

    $stmt = $pdo->prepare('SELECT * FROM grooflow_prestamos_cuotas WHERE id = ? LIMIT 1');
    $stmt->execute([$cuotaId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Cuota no encontrada');
    }

    $pagado = false;
    if (array_key_exists('pagado', $data)) {
        $raw = $data['pagado'];
        if ($raw === true || $raw === 1 || $raw === '1' || $raw === 'true' || $raw === 'TRUE') {
            $pagado = true;
        } elseif ($raw === false || $raw === 0 || $raw === '0' || $raw === 'false' || $raw === 'FALSE') {
            $pagado = false;
        } else {
            $pagado = !empty($raw);
        }
    } elseif (isset($data['pagadoLabel'])) {
        $pagado = strtoupper(trim((string) $data['pagadoLabel'])) === 'PAGADO';
    } else {
        // Sin body JSON: alternar estado actual (fallback robusto).
        $pagado = ((int) ($row['pagado'] ?? 0)) !== 1;
    }

    if ($pagado) {
        $upd = $pdo->prepare('
            UPDATE grooflow_prestamos_cuotas
            SET pagado = 1, pagado_at = NOW(), pagado_by = ?, pagado_by_nombre = ?
            WHERE id = ?
        ');
        $upd->execute([$userId ?: null, $userName, $cuotaId]);
    } else {
        $upd = $pdo->prepare('
            UPDATE grooflow_prestamos_cuotas
            SET pagado = 0, pagado_at = NULL, pagado_by = NULL, pagado_by_nombre = NULL
            WHERE id = ?
        ');
        $upd->execute([$cuotaId]);
    }

    // Si no quedan pendientes, marcar crédito liquidado.
    $pend = $pdo->prepare('SELECT COUNT(*) FROM grooflow_prestamos_cuotas WHERE prestamo_id = ? AND pagado = 0');
    $pend->execute([(int) $row['prestamo_id']]);
    if ((int) $pend->fetchColumn() === 0) {
        $pdo->prepare("UPDATE grooflow_prestamos SET estado = 'LIQUIDADO' WHERE id = ? AND estado = 'ACTIVO'")
            ->execute([(int) $row['prestamo_id']]);
    } else {
        $pdo->prepare("UPDATE grooflow_prestamos SET estado = 'ACTIVO' WHERE id = ? AND estado = 'LIQUIDADO'")
            ->execute([(int) $row['prestamo_id']]);
    }

    $stmt->execute([$cuotaId]);
    $fresh = $stmt->fetch(PDO::FETCH_ASSOC);

    return grooflow_prestamos_cuota_to_app($fresh ?: $row);
}

/** @return array{bin: string, mime: string, nombre: string, size: int, hash: string} */
function grooflow_prestamos_decode_pdf(array $body): array
{
    $dataUrl = trim((string) ($body['file'] ?? $body['dataUrl'] ?? ''));
    $nombre = grooflow_prestamos_str($body['nombre'] ?? $body['fileName'] ?? 'cronograma.pdf', 255);
    if ($nombre === '') {
        $nombre = 'cronograma.pdf';
    }
    if (!str_ends_with(strtolower($nombre), '.pdf')) {
        $nombre .= '.pdf';
    }
    if ($dataUrl === '') {
        throw new GrooflowValidation(['file' => 'Adjunta el PDF del cronograma (dataUrl).']);
    }
    if (!preg_match('#^data:([a-z0-9.+/-]+);base64,(.+)$#si', $dataUrl, $m)) {
        throw new GrooflowValidation(['file' => 'El archivo no tiene un formato dataUrl válido.']);
    }
    $mime = strtolower(trim($m[1]));
    if ($mime !== 'application/pdf' && $mime !== 'application/x-pdf') {
        throw new GrooflowValidation(['file' => 'Solo se permiten archivos PDF.']);
    }
    $bin = base64_decode($m[2], true);
    if ($bin === false || $bin === '') {
        throw new GrooflowValidation(['file' => 'No se pudo leer el PDF.']);
    }
    $size = strlen($bin);
    if ($size > GROOFLOW_PRESTAMOS_PDF_MAX) {
        throw new GrooflowValidation(['file' => 'El PDF supera el tamaño máximo (12 MB).']);
    }
    if (substr($bin, 0, 4) !== '%PDF') {
        throw new GrooflowValidation(['file' => 'El contenido no parece un PDF válido.']);
    }

    return [
        'bin' => $bin,
        'mime' => 'application/pdf',
        'nombre' => $nombre,
        'size' => $size,
        'hash' => hash('sha256', $bin),
    ];
}

function grooflow_prestamos_put_pdf(PDO $pdo, int $id, array $body): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    grooflow_prestamos_find($pdo, $id);
    $file = grooflow_prestamos_decode_pdf($body);
    // Con object storage configurado, el PDF va al bucket y en MySQL solo queda la referencia.
    $previous = $pdo->prepare('SELECT data FROM grooflow_prestamos_pdf WHERE prestamo_id = ?');
    $previous->execute([$id]);
    $previousStored = $previous->fetchColumn();
    $stored = grooflow_blob_store('prestamos/' . $id, $file['bin'], (string) $file['mime']);

    $pdo->beginTransaction();
    try {
        $pdo->prepare('
            INSERT INTO grooflow_prestamos_pdf (prestamo_id, mime, size_bytes, data, nombre, hash)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                mime = VALUES(mime),
                size_bytes = VALUES(size_bytes),
                data = VALUES(data),
                nombre = VALUES(nombre),
                hash = VALUES(hash),
                updated_at = CURRENT_TIMESTAMP
        ')->execute([
            $id,
            $file['mime'],
            $file['size'],
            $stored,
            $file['nombre'],
            $file['hash'],
        ]);
        $pdo->prepare('
            UPDATE grooflow_prestamos SET
                cronograma_pdf_nombre = ?,
                cronograma_pdf_mime = ?,
                cronograma_pdf_size = ?,
                cronograma_pdf_hash = ?,
                cronograma_pdf_at = NOW()
            WHERE id = ?
        ')->execute([
            $file['nombre'],
            $file['mime'],
            $file['size'],
            $file['hash'],
            $id,
        ]);
        $pdo->commit();
        if (is_string($previousStored) && $previousStored !== $stored) {
            grooflow_blob_forget($previousStored);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'nombre' => $file['nombre'],
        'mime' => $file['mime'],
        'size' => $file['size'],
        'hash' => $file['hash'],
        'dataUrl' => 'data:application/pdf;base64,' . base64_encode($file['bin']),
    ];
}

function grooflow_prestamos_get_pdf(PDO $pdo, int $id): array
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'ver');
    grooflow_prestamos_find($pdo, $id);
    $stmt = $pdo->prepare('SELECT * FROM grooflow_prestamos_pdf WHERE prestamo_id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Este crédito no tiene PDF de cronograma.');
    }

    return [
        'nombre' => (string) $row['nombre'],
        'mime' => (string) $row['mime'],
        'size' => (int) $row['size_bytes'],
        'hash' => (string) $row['hash'],
        'dataUrl' => 'data:' . $row['mime'] . ';base64,' . base64_encode(grooflow_blob_load($row['data'])),
        'updatedAt' => $row['updated_at'] ?? null,
    ];
}

function grooflow_prestamos_delete_pdf(PDO $pdo, int $id): void
{
    grooflow_prestamos_ensure_schema($pdo);
    grooflow_prestamos_require($pdo, 'editar');
    grooflow_prestamos_find($pdo, $id);
    grooflow_prestamos_forget_pdf($pdo, $id);
    $pdo->prepare('DELETE FROM grooflow_prestamos_pdf WHERE prestamo_id = ?')->execute([$id]);
    $pdo->prepare('
        UPDATE grooflow_prestamos SET
            cronograma_pdf_nombre = NULL,
            cronograma_pdf_mime = NULL,
            cronograma_pdf_size = NULL,
            cronograma_pdf_hash = NULL,
            cronograma_pdf_at = NULL
        WHERE id = ?
    ')->execute([$id]);
}

function grooflow_prestamos_dispatch(PDO $pdo, string $path, string $method): bool
{
    if ($path !== '/prestamos' && !str_starts_with($path, '/prestamos/')) {
        return false;
    }

    try {
        if ($path === '/prestamos/capabilities' && $method === 'GET') {
            api_json_response(['ok' => true] + grooflow_prestamos_capabilities($pdo));

            return true;
        }
        if ($path === '/prestamos/stats' && $method === 'GET') {
            api_json_response(['ok' => true, 'stats' => grooflow_prestamos_stats($pdo)]);

            return true;
        }
        if ($path === '/prestamos/cuotas' && $method === 'GET') {
            api_json_response(['ok' => true, 'items' => grooflow_prestamos_list_cuotas($pdo, $_GET)]);

            return true;
        }
        if ($path === '/prestamos' && $method === 'GET') {
            api_json_response(['ok' => true, 'items' => grooflow_prestamos_list($pdo, $_GET)]);

            return true;
        }
        if ($path === '/prestamos' && $method === 'POST') {
            $item = grooflow_prestamos_create($pdo, api_request_json());
            grooflow_audit_safe($pdo, 'prestamos.create', 'prestamo', $item['id'] ?? null, ['nombre' => $item['nombre'] ?? null, 'monto' => $item['monto'] ?? null]);
            api_json_response(['ok' => true, 'item' => $item]);

            return true;
        }
        if (preg_match('#^/prestamos/(\d+)$#', $path, $m) && $method === 'GET') {
            grooflow_prestamos_ensure_schema($pdo);
            grooflow_prestamos_require($pdo, 'ver');
            api_json_response([
                'ok' => true,
                'item' => grooflow_prestamos_row_to_app($pdo, grooflow_prestamos_find($pdo, (int) $m[1]), true),
            ]);

            return true;
        }
        if (preg_match('#^/prestamos/(\d+)$#', $path, $m) && $method === 'PUT') {
            $item = grooflow_prestamos_update($pdo, (int) $m[1], api_request_json());
            grooflow_audit_safe($pdo, 'prestamos.update', 'prestamo', (int) $m[1], ['estado' => $item['estado'] ?? null]);
            api_json_response(['ok' => true, 'item' => $item]);

            return true;
        }
        if (preg_match('#^/prestamos/(\d+)$#', $path, $m) && $method === 'DELETE') {
            $before = null;
            try {
                $before = grooflow_prestamos_row_to_app($pdo, grooflow_prestamos_find($pdo, (int) $m[1]), false);
            } catch (Throwable) {
                // Si no existe, delete() devolverá el error correspondiente.
            }
            grooflow_prestamos_delete($pdo, (int) $m[1]);
            grooflow_audit_safe($pdo, 'prestamos.delete', 'prestamo', (int) $m[1], ['snapshot' => $before]);
            api_json_response(['ok' => true]);

            return true;
        }
        if (preg_match('#^/prestamos/(\d+)/regenerar$#', $path, $m) && $method === 'POST') {
            $item = grooflow_prestamos_regenerar($pdo, (int) $m[1], api_request_json());
            grooflow_audit_safe($pdo, 'prestamos.regenerar', 'prestamo', (int) $m[1]);
            api_json_response(['ok' => true, 'item' => $item]);

            return true;
        }
        if (preg_match('#^/prestamos/(\d+)/cronograma-pdf$#', $path, $m)) {
            $pid = (int) $m[1];
            if ($method === 'GET') {
                api_json_response(['ok' => true, 'item' => grooflow_prestamos_get_pdf($pdo, $pid)]);

                return true;
            }
            if ($method === 'PUT' || $method === 'POST') {
                $item = grooflow_prestamos_put_pdf($pdo, $pid, api_request_json());
                grooflow_audit_safe($pdo, 'prestamos.pdf_upload', 'prestamo', $pid, ['nombre' => $item['nombre'] ?? null, 'hash' => $item['hash'] ?? null]);
                api_json_response(['ok' => true, 'item' => $item]);

                return true;
            }
            if ($method === 'DELETE') {
                grooflow_prestamos_delete_pdf($pdo, $pid);
                grooflow_audit_safe($pdo, 'prestamos.pdf_delete', 'prestamo', $pid);
                api_json_response(['ok' => true]);

                return true;
            }
        }
        if (preg_match('#^/prestamos/cuotas/(\d+)$#', $path, $m) && $method === 'PUT') {
            $item = grooflow_prestamos_update_cuota($pdo, (int) $m[1], api_request_json());
            grooflow_audit_safe($pdo, 'prestamos.cuota_update', 'prestamo_cuota', (int) $m[1], ['cuota' => $item['cuota'] ?? null]);
            api_json_response(['ok' => true, 'item' => $item]);

            return true;
        }
        if (preg_match('#^/prestamos/cuotas/(\d+)/marcar$#', $path, $m) && $method === 'POST') {
            $item = grooflow_prestamos_marcar_cuota($pdo, (int) $m[1], api_request_json());
            grooflow_audit_safe($pdo, 'prestamos.cuota_marcar', 'prestamo_cuota', (int) $m[1], ['pagado' => $item['pagado'] ?? null]);
            api_json_response(['ok' => true, 'item' => $item]);

            return true;
        }

        api_json_response(['ok' => false, 'error' => 'Ruta de préstamos no encontrada'], 404);

        return true;
    } catch (GrooflowValidation $e) {
        api_json_response(['ok' => false, 'error' => $e->getMessage(), 'errors' => $e->errors], 422);

        return true;
    } catch (Throwable $e) {
        $status = ($e instanceof RuntimeException && str_contains(mb_strtolower($e->getMessage()), 'permiso')) ? 403 : 400;
        api_json_response(['ok' => false, 'error' => $e->getMessage()], $status);

        return true;
    }
}
