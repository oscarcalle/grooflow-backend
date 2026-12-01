<?php

declare(strict_types=1);

/**
 * Asistencia normalizada (MySQL):
 * - settings:asistencia → meta + staff + requirements + sede_profiles + sede_mappings
 *   (+ cost_center_sede_mappings_json en meta)
 * - data:asistencia-snapshots → snapshots diarios
 * - data:asistencia-operational → contexto de alertas
 *
 * El blob KV se mantiene por compatibilidad; las tablas son la fuente relacional.
 */

require_once __DIR__ . '/grooflow_schema.php';

function grooflow_asistencia_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    // Evitar DDL dentro de una TX abierta (commit implícito de MySQL).
    if ($pdo->inTransaction()) {
        $done = true;

        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_meta (
            id VARCHAR(40) NOT NULL,
            buk_json JSON NULL,
            area_keywords_json JSON NULL,
            cost_center_sede_mappings_json JSON NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Instalaciones previas: columna de overrides CC → sede.
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM grooflow_asistencia_meta')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $have = [];
        foreach ($cols as $r) {
            $have[strtolower((string) ($r['Field'] ?? ''))] = true;
        }
        if (! isset($have['cost_center_sede_mappings_json'])) {
            $pdo->exec(
                'ALTER TABLE grooflow_asistencia_meta ADD COLUMN cost_center_sede_mappings_json JSON NULL AFTER area_keywords_json'
            );
        }
        if (! isset($have['dispositivo_sede_mappings_json'])) {
            $pdo->exec(
                'ALTER TABLE grooflow_asistencia_meta ADD COLUMN dispositivo_sede_mappings_json JSON NULL AFTER cost_center_sede_mappings_json'
            );
        }
    } catch (Throwable $e) {
        // ignore race / already exists
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_staff (
            id VARCHAR(80) NOT NULL,
            sede_name VARCHAR(160) NOT NULL,
            full_name VARCHAR(190) NOT NULL,
            cargo_label VARCHAR(160) NOT NULL DEFAULT '',
            area VARCHAR(80) NOT NULL DEFAULT 'administracion',
            rut VARCHAR(40) NULL,
            usuario_id INT UNSIGNED NULL,
            is_critical TINYINT(1) NOT NULL DEFAULT 0,
            is_manager TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            payload JSON NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_asist_staff_sede (sede_name),
            KEY idx_asist_staff_rut (rut),
            KEY idx_asist_staff_usuario (usuario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_requirements (
            id VARCHAR(80) NOT NULL,
            sede_name VARCHAR(160) NOT NULL,
            area_group VARCHAR(40) NOT NULL DEFAULT 'global',
            cargo_label VARCHAR(160) NOT NULL DEFAULT '',
            required_count INT NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            payload JSON NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_asist_req_sede (sede_name),
            KEY idx_asist_req_area (area_group)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_sede_profiles (
            sede_name VARCHAR(160) NOT NULL,
            buk_recinto_code VARCHAR(80) NULL,
            payload JSON NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (sede_name),
            KEY idx_asist_profile_recinto (buk_recinto_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_sede_mappings (
            sede_name VARCHAR(160) NOT NULL,
            buk_recinto_code VARCHAR(80) NOT NULL,
            buk_recinto_name VARCHAR(160) NULL,
            payload JSON NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (sede_name),
            KEY idx_asist_map_recinto (buk_recinto_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_snapshots (
            id VARCHAR(120) NOT NULL,
            date_ymd CHAR(10) NOT NULL,
            sede_name VARCHAR(160) NOT NULL,
            captured_at DATETIME NOT NULL,
            source ENUM('manual', 'auto') NOT NULL DEFAULT 'manual',
            working_count INT NOT NULL DEFAULT 0,
            absent_count INT NOT NULL DEFAULT 0,
            late_count INT NOT NULL DEFAULT 0,
            critical_absent_count INT NOT NULL DEFAULT 0,
            total_required INT NOT NULL DEFAULT 0,
            total_present INT NOT NULL DEFAULT 0,
            buk_records_on_date INT NOT NULL DEFAULT 0,
            payload JSON NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_asist_snap_day_sede (date_ymd, sede_name),
            KEY idx_asist_snap_date (date_ymd),
            KEY idx_asist_snap_sede (sede_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_operational (
            id VARCHAR(40) NOT NULL,
            date_ymd CHAR(10) NOT NULL,
            cache_fetched_at BIGINT NULL,
            buk_enabled TINYINT(1) NOT NULL DEFAULT 0,
            payload JSON NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_asistencia_buk_records (
            merge_key VARCHAR(160) NOT NULL,
            buk_id BIGINT NULL,
            trab_id BIGINT NULL,
            rut_trabajador VARCHAR(40) NULL,
            dia_entrada VARCHAR(20) NULL,
            dia_entrada_ymd CHAR(10) NULL,
            recinto_codigo VARCHAR(80) NULL,
            nombre_recinto VARCHAR(160) NULL,
            area VARCHAR(160) NULL,
            especialidad VARCHAR(160) NULL,
            entrada DATETIME NULL,
            salida DATETIME NULL,
            payload JSON NOT NULL,
            fetched_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (merge_key),
            KEY idx_asist_buk_dia_ymd (dia_entrada_ymd),
            KEY idx_asist_buk_rut_dia (rut_trabajador, dia_entrada_ymd),
            KEY idx_asist_buk_recinto_dia (recinto_codigo, dia_entrada_ymd),
            KEY idx_asist_buk_id (buk_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $done = true;
}

function grooflow_asistencia_table_count(PDO $pdo, string $table): int
{
    $table = str_replace('`', '', $table);
    try {
        return (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

function grooflow_asistencia_has_normalized_data(PDO $pdo): bool
{
    return grooflow_asistencia_table_count($pdo, 'grooflow_asistencia_meta') > 0
        || grooflow_asistencia_table_count($pdo, 'grooflow_asistencia_staff') > 0
        || grooflow_asistencia_table_count($pdo, 'grooflow_asistencia_requirements') > 0
        || grooflow_asistencia_table_count($pdo, 'grooflow_asistencia_sede_profiles') > 0
        || grooflow_asistencia_table_count($pdo, 'grooflow_asistencia_sede_mappings') > 0;
}

/** @return array<string, mixed> */
function grooflow_asistencia_compose_settings(PDO $pdo): array
{
    $settings = [
        'buk' => [
            'apiBaseUrl' => 'https://app.ctrlit.cl/ctrl/api/v2',
            'apiToken' => '',
            'enabled' => false,
            'autoRefreshEnabled' => false,
            'autoRefreshIntervalMinutes' => 15,
            'autoRefreshWindowStart' => '06:00',
            'autoRefreshWindowEnd' => '22:00',
            'marcacionesPipelineEnabled' => true,
            'marcacionesPipelineIntervalMinutes' => 15,
        ],
        'requirements' => [],
        'staff' => [],
        'sedeProfiles' => [],
        'areaKeywords' => [
            'medica' => [],
            'peluqueria' => [],
        ],
        'sedeMappings' => [],
        'costCenterSedeMappings' => [],
        'dispositivoSedeMappings' => [],
    ];

    $meta = $pdo->query(
        "SELECT buk_json, area_keywords_json, cost_center_sede_mappings_json, dispositivo_sede_mappings_json
         FROM grooflow_asistencia_meta WHERE id = 'default' LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if (is_array($meta)) {
        $buk = grooflow_json_decode(isset($meta['buk_json']) ? (string) $meta['buk_json'] : null);
        if (is_array($buk)) {
            $settings['buk'] = array_merge($settings['buk'], $buk);
        }
        $kw = grooflow_json_decode(isset($meta['area_keywords_json']) ? (string) $meta['area_keywords_json'] : null);
        if (is_array($kw)) {
            $settings['areaKeywords'] = $kw;
        }
        $ccMaps = grooflow_json_decode(
            isset($meta['cost_center_sede_mappings_json']) ? (string) $meta['cost_center_sede_mappings_json'] : null
        );
        if (is_array($ccMaps)) {
            $settings['costCenterSedeMappings'] = $ccMaps;
        }
        $devMaps = grooflow_json_decode(
            isset($meta['dispositivo_sede_mappings_json']) ? (string) $meta['dispositivo_sede_mappings_json'] : null
        );
        if (is_array($devMaps)) {
            $settings['dispositivoSedeMappings'] = $devMaps;
        }
    }

    $staffRows = $pdo->query('SELECT payload FROM grooflow_asistencia_staff ORDER BY sort_order, full_name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($staffRows as $row) {
        $item = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($item)) {
            $settings['staff'][] = $item;
        }
    }

    $reqRows = $pdo->query('SELECT payload FROM grooflow_asistencia_requirements ORDER BY sort_order, cargo_label')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($reqRows as $row) {
        $item = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($item)) {
            $settings['requirements'][] = $item;
        }
    }

    $profileRows = $pdo->query('SELECT payload FROM grooflow_asistencia_sede_profiles ORDER BY sede_name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($profileRows as $row) {
        $item = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($item)) {
            $settings['sedeProfiles'][] = $item;
        }
    }

    $mapRows = $pdo->query('SELECT payload FROM grooflow_asistencia_sede_mappings ORDER BY sede_name')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($mapRows as $row) {
        $item = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($item)) {
            $settings['sedeMappings'][] = $item;
        }
    }

    return $settings;
}

/** @param array<string, mixed> $settings */
function grooflow_asistencia_sync_settings_tables(PDO $pdo, array $settings): void
{
    $buk = isset($settings['buk']) && is_array($settings['buk']) ? $settings['buk'] : [];
    $keywords = isset($settings['areaKeywords']) && is_array($settings['areaKeywords']) ? $settings['areaKeywords'] : [];
    $ccMaps = isset($settings['costCenterSedeMappings']) && is_array($settings['costCenterSedeMappings'])
        ? $settings['costCenterSedeMappings']
        : [];
    $devMaps = isset($settings['dispositivoSedeMappings']) && is_array($settings['dispositivoSedeMappings'])
        ? $settings['dispositivoSedeMappings']
        : [];

    $metaStmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_meta
            (id, buk_json, area_keywords_json, cost_center_sede_mappings_json, dispositivo_sede_mappings_json)
        VALUES (\'default\', ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            buk_json = VALUES(buk_json),
            area_keywords_json = VALUES(area_keywords_json),
            cost_center_sede_mappings_json = VALUES(cost_center_sede_mappings_json),
            dispositivo_sede_mappings_json = VALUES(dispositivo_sede_mappings_json)
    ');
    $metaStmt->execute([
        grooflow_json_encode($buk),
        grooflow_json_encode($keywords),
        grooflow_json_encode($ccMaps),
        grooflow_json_encode($devMaps),
    ]);

    // Staff
    $keepStaff = [];
    $staffStmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_staff
            (id, sede_name, full_name, cargo_label, area, rut, usuario_id, is_critical, is_manager, sort_order, payload)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            sede_name = VALUES(sede_name),
            full_name = VALUES(full_name),
            cargo_label = VALUES(cargo_label),
            area = VALUES(area),
            rut = VALUES(rut),
            usuario_id = VALUES(usuario_id),
            is_critical = VALUES(is_critical),
            is_manager = VALUES(is_manager),
            sort_order = VALUES(sort_order),
            payload = VALUES(payload)
    ');
    $staffList = isset($settings['staff']) && is_array($settings['staff']) ? $settings['staff'] : [];
    foreach ($staffList as $item) {
        if (! is_array($item)) {
            continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $keepStaff[] = $id;
        $usuarioId = null;
        if (isset($item['usuarioId']) && ctype_digit((string) $item['usuarioId'])) {
            $usuarioId = (int) $item['usuarioId'];
        } elseif (isset($item['userId']) && ctype_digit((string) $item['userId'])) {
            $usuarioId = (int) $item['userId'];
        }
        $staffStmt->execute([
            $id,
            (string) ($item['sedeName'] ?? ''),
            (string) ($item['fullName'] ?? ''),
            (string) ($item['cargoLabel'] ?? ''),
            (string) ($item['area'] ?? 'administracion'),
            isset($item['rut']) ? (string) $item['rut'] : null,
            $usuarioId,
            ! empty($item['isCritical']) ? 1 : 0,
            ! empty($item['isManager']) ? 1 : 0,
            (int) ($item['sortOrder'] ?? 0),
            grooflow_json_encode($item),
        ]);
    }
    if ($keepStaff === []) {
        $pdo->exec('DELETE FROM grooflow_asistencia_staff');
    } else {
        $ph = implode(',', array_fill(0, count($keepStaff), '?'));
        $pdo->prepare('DELETE FROM grooflow_asistencia_staff WHERE id NOT IN (' . $ph . ')')->execute($keepStaff);
    }

    // Requirements
    $keepReq = [];
    $reqStmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_requirements
            (id, sede_name, area_group, cargo_label, required_count, sort_order, payload)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            sede_name = VALUES(sede_name),
            area_group = VALUES(area_group),
            cargo_label = VALUES(cargo_label),
            required_count = VALUES(required_count),
            sort_order = VALUES(sort_order),
            payload = VALUES(payload)
    ');
    $reqList = isset($settings['requirements']) && is_array($settings['requirements']) ? $settings['requirements'] : [];
    foreach ($reqList as $item) {
        if (! is_array($item)) {
            continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $keepReq[] = $id;
        $reqStmt->execute([
            $id,
            (string) ($item['sedeName'] ?? ''),
            (string) ($item['areaGroup'] ?? 'global'),
            (string) ($item['cargoLabel'] ?? ''),
            (int) ($item['requiredCount'] ?? 0),
            (int) ($item['sortOrder'] ?? 0),
            grooflow_json_encode($item),
        ]);
    }
    if ($keepReq === []) {
        $pdo->exec('DELETE FROM grooflow_asistencia_requirements');
    } else {
        $ph = implode(',', array_fill(0, count($keepReq), '?'));
        $pdo->prepare('DELETE FROM grooflow_asistencia_requirements WHERE id NOT IN (' . $ph . ')')->execute($keepReq);
    }

    // Sede profiles
    $keepProfiles = [];
    $profStmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_sede_profiles (sede_name, buk_recinto_code, payload)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE buk_recinto_code = VALUES(buk_recinto_code), payload = VALUES(payload)
    ');
    $profiles = isset($settings['sedeProfiles']) && is_array($settings['sedeProfiles']) ? $settings['sedeProfiles'] : [];
    foreach ($profiles as $item) {
        if (! is_array($item)) {
            continue;
        }
        $sede = trim((string) ($item['sedeName'] ?? ''));
        if ($sede === '') {
            continue;
        }
        $keepProfiles[] = $sede;
        $profStmt->execute([
            $sede,
            isset($item['bukRecintoCode']) ? (string) $item['bukRecintoCode'] : null,
            grooflow_json_encode($item),
        ]);
    }
    if ($keepProfiles === []) {
        $pdo->exec('DELETE FROM grooflow_asistencia_sede_profiles');
    } else {
        $ph = implode(',', array_fill(0, count($keepProfiles), '?'));
        $pdo->prepare('DELETE FROM grooflow_asistencia_sede_profiles WHERE sede_name NOT IN (' . $ph . ')')->execute($keepProfiles);
    }

    // Sede mappings
    $keepMaps = [];
    $mapStmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_sede_mappings (sede_name, buk_recinto_code, buk_recinto_name, payload)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            buk_recinto_code = VALUES(buk_recinto_code),
            buk_recinto_name = VALUES(buk_recinto_name),
            payload = VALUES(payload)
    ');
    $maps = isset($settings['sedeMappings']) && is_array($settings['sedeMappings']) ? $settings['sedeMappings'] : [];
    foreach ($maps as $item) {
        if (! is_array($item)) {
            continue;
        }
        $sede = trim((string) ($item['sedeName'] ?? ''));
        $code = trim((string) ($item['bukRecintoCode'] ?? ''));
        if ($sede === '' || $code === '') {
            continue;
        }
        $keepMaps[] = $sede;
        $mapStmt->execute([
            $sede,
            $code,
            isset($item['bukRecintoName']) ? (string) $item['bukRecintoName'] : null,
            grooflow_json_encode($item),
        ]);
    }
    if ($keepMaps === []) {
        $pdo->exec('DELETE FROM grooflow_asistencia_sede_mappings');
    } else {
        $ph = implode(',', array_fill(0, count($keepMaps), '?'));
        $pdo->prepare('DELETE FROM grooflow_asistencia_sede_mappings WHERE sede_name NOT IN (' . $ph . ')')->execute($keepMaps);
    }
}

/** Migra blob KV → tablas si aún no hay filas normalizadas. */
function grooflow_asistencia_migrate_from_kv_blob(PDO $pdo, mixed $blob): void
{
    if (! is_array($blob) || grooflow_asistencia_has_normalized_data($pdo)) {
        return;
    }
    grooflow_asistencia_sync_settings_tables($pdo, $blob);
}

function grooflow_asistencia_get_settings(PDO $pdo): ?array
{
    grooflow_asistencia_ensure_schema($pdo);

    $stmt = $pdo->prepare('SELECT value FROM grooflow_kv WHERE k = ? LIMIT 1');
    $stmt->execute(['settings:asistencia']);
    $raw = $stmt->fetchColumn();
    $blob = $raw === false || $raw === null
        ? null
        : grooflow_json_decode(is_string($raw) ? $raw : (string) $raw);

    if (is_array($blob)) {
        grooflow_asistencia_migrate_from_kv_blob($pdo, $blob);
    }

    if (grooflow_asistencia_has_normalized_data($pdo)) {
        $composed = grooflow_asistencia_compose_settings($pdo);
        // Preferir token Buk del blob si las tablas lo tienen vacío (legacy).
        if (is_array($blob) && is_array($blob['buk'] ?? null)) {
            $blobToken = trim((string) ($blob['buk']['apiToken'] ?? ''));
            $compToken = trim((string) ($composed['buk']['apiToken'] ?? ''));
            if ($compToken === '' && $blobToken !== '') {
                $composed['buk'] = array_merge($composed['buk'], $blob['buk']);
            }
        }
        // Legacy: overrides CC en blob KV si meta aún no los tiene.
        if (
            is_array($blob)
            && is_array($blob['costCenterSedeMappings'] ?? null)
            && ($composed['costCenterSedeMappings'] ?? []) === []
            && $blob['costCenterSedeMappings'] !== []
        ) {
            $composed['costCenterSedeMappings'] = $blob['costCenterSedeMappings'];
        }
        // Legacy: mapa dispositivo → sede desde blob si meta aún no lo tiene.
        if (
            is_array($blob)
            && is_array($blob['dispositivoSedeMappings'] ?? null)
            && ($composed['dispositivoSedeMappings'] ?? []) === []
            && $blob['dispositivoSedeMappings'] !== []
        ) {
            $composed['dispositivoSedeMappings'] = $blob['dispositivoSedeMappings'];
        }

        return $composed;
    }

    return is_array($blob) ? $blob : null;
}

/** @param array<string, mixed> $settings */
function grooflow_asistencia_set_settings(PDO $pdo, array $settings): void
{
    grooflow_asistencia_ensure_schema($pdo);

    // Nunca pisar token Buk real con vacío / máscara (********).
    require_once __DIR__ . '/grooflow_proxy.php';
    $incomingBuk = isset($settings['buk']) && is_array($settings['buk']) ? $settings['buk'] : [];
    $incomingTok = grooflow_normalize_buk_token((string) ($incomingBuk['apiToken'] ?? ''));
    if ($incomingTok === '' || grooflow_buk_token_is_redacted($incomingTok)) {
        $prevTok = '';
        try {
            $metaStmt = $pdo->query("SELECT buk_json FROM grooflow_asistencia_meta WHERE id = 'default' LIMIT 1");
            $metaRaw = $metaStmt ? $metaStmt->fetchColumn() : false;
            if (is_string($metaRaw) && $metaRaw !== '') {
                $metaBuk = grooflow_json_decode($metaRaw);
                if (is_array($metaBuk)) {
                    $prevTok = grooflow_normalize_buk_token((string) ($metaBuk['apiToken'] ?? ''));
                }
            }
        } catch (Throwable $e) {
            $prevTok = '';
        }
        if ($prevTok === '' || grooflow_buk_token_is_redacted($prevTok)) {
            $kvStmt = $pdo->prepare('SELECT value FROM grooflow_kv WHERE k = ? LIMIT 1');
            $kvStmt->execute(['settings:asistencia']);
            $kvRaw = $kvStmt->fetchColumn();
            if (is_string($kvRaw) && $kvRaw !== '') {
                $kvBlob = grooflow_json_decode($kvRaw);
                if (is_array($kvBlob) && is_array($kvBlob['buk'] ?? null)) {
                    $prevTok = grooflow_normalize_buk_token((string) ($kvBlob['buk']['apiToken'] ?? ''));
                }
            }
        }
        if ($prevTok !== '' && ! grooflow_buk_token_is_redacted($prevTok)) {
            $incomingBuk['apiToken'] = $prevTok;
            $settings['buk'] = $incomingBuk;
        } else {
            unset($incomingBuk['apiToken']);
            $settings['buk'] = $incomingBuk;
        }
    }

    grooflow_asistencia_sync_settings_tables($pdo, $settings);

    $stmt = $pdo->prepare('
        INSERT INTO grooflow_kv (k, value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE value = VALUES(value)
    ');
    $stmt->execute(['settings:asistencia', grooflow_json_encode($settings)]);
}

/** @return list<array<string, mixed>> */
function grooflow_asistencia_list_snapshots(PDO $pdo): array
{
    grooflow_asistencia_ensure_schema($pdo);
    $rows = $pdo->query('
        SELECT payload FROM grooflow_asistencia_snapshots
        ORDER BY date_ymd DESC, sede_name ASC
        LIMIT 500
    ')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $row) {
        $item = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($item)) {
            $out[] = $item;
        }
    }

    return $out;
}

/** @param list<mixed> $items */
function grooflow_asistencia_replace_snapshots(PDO $pdo, array $items): void
{
    grooflow_asistencia_ensure_schema($pdo);
    $keep = [];
    $stmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_snapshots
            (id, date_ymd, sede_name, captured_at, source, working_count, absent_count, late_count,
             critical_absent_count, total_required, total_present, buk_records_on_date, payload)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            captured_at = VALUES(captured_at),
            source = VALUES(source),
            working_count = VALUES(working_count),
            absent_count = VALUES(absent_count),
            late_count = VALUES(late_count),
            critical_absent_count = VALUES(critical_absent_count),
            total_required = VALUES(total_required),
            total_present = VALUES(total_present),
            buk_records_on_date = VALUES(buk_records_on_date),
            payload = VALUES(payload)
    ');

    foreach ($items as $item) {
        if (! is_array($item)) {
            continue;
        }
        $dateYmd = trim((string) ($item['dateYmd'] ?? ''));
        $sede = trim((string) ($item['sedeName'] ?? ''));
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '' && $dateYmd !== '' && $sede !== '') {
            $id = $dateYmd . ':' . $sede;
            $item['id'] = $id;
        }
        if ($id === '' || $dateYmd === '' || $sede === '') {
            continue;
        }
        $keep[] = $id;
        $capturedAt = (string) ($item['capturedAt'] ?? date('c'));
        $capturedSql = date('Y-m-d H:i:s', strtotime($capturedAt) ?: time());
        $source = (($item['source'] ?? 'manual') === 'auto') ? 'auto' : 'manual';
        $stmt->execute([
            $id,
            $dateYmd,
            $sede,
            $capturedSql,
            $source,
            (int) ($item['workingCount'] ?? 0),
            (int) ($item['absentCount'] ?? 0),
            (int) ($item['lateCount'] ?? 0),
            (int) ($item['criticalAbsentCount'] ?? 0),
            (int) ($item['totalRequired'] ?? 0),
            (int) ($item['totalPresent'] ?? 0),
            (int) ($item['bukRecordsOnDate'] ?? 0),
            grooflow_json_encode($item),
        ]);
    }

    if ($keep === []) {
        $pdo->exec('DELETE FROM grooflow_asistencia_snapshots');
    } else {
        $ph = implode(',', array_fill(0, count($keep), '?'));
        $pdo->prepare('DELETE FROM grooflow_asistencia_snapshots WHERE id NOT IN (' . $ph . ')')->execute($keep);
    }

    $kv = $pdo->prepare('
        INSERT INTO grooflow_kv (k, value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE value = VALUES(value)
    ');
    $kv->execute(['data:asistencia-snapshots', grooflow_json_encode($items)]);
}

function grooflow_asistencia_get_operational(PDO $pdo): ?array
{
    grooflow_asistencia_ensure_schema($pdo);
    $row = $pdo->query("SELECT payload FROM grooflow_asistencia_operational WHERE id = 'current' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (! is_array($row)) {
        return null;
    }
    $item = grooflow_json_decode((string) ($row['payload'] ?? ''));

    return is_array($item) ? $item : null;
}

/** @param array<string, mixed> $ctx */
function grooflow_asistencia_set_operational(PDO $pdo, array $ctx): void
{
    grooflow_asistencia_ensure_schema($pdo);
    $stmt = $pdo->prepare('
        INSERT INTO grooflow_asistencia_operational (id, date_ymd, cache_fetched_at, buk_enabled, payload)
        VALUES (\'current\', ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            date_ymd = VALUES(date_ymd),
            cache_fetched_at = VALUES(cache_fetched_at),
            buk_enabled = VALUES(buk_enabled),
            payload = VALUES(payload)
    ');
    $stmt->execute([
        (string) ($ctx['dateYmd'] ?? date('Y-m-d')),
        isset($ctx['cacheFetchedAt']) && is_numeric($ctx['cacheFetchedAt']) ? (int) $ctx['cacheFetchedAt'] : null,
        ! empty($ctx['bukEnabled']) ? 1 : 0,
        grooflow_json_encode($ctx),
    ]);

    $kv = $pdo->prepare('
        INSERT INTO grooflow_kv (k, value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE value = VALUES(value)
    ');
    $kv->execute(['data:asistencia-operational', grooflow_json_encode($ctx)]);
}

/** Rellena permisos HR faltantes en roles ya existentes. */
function grooflow_asistencia_backfill_role_permissions(PDO $pdo): void
{
    $rows = $pdo->query('SELECT id, permissions FROM grooflow_roles')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $upd = $pdo->prepare('UPDATE grooflow_roles SET permissions = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    foreach ($rows as $row) {
        $perms = grooflow_json_decode((string) ($row['permissions'] ?? ''));
        if (! is_array($perms)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        $changed = false;
        $defaults = match ($id) {
            'super_admin', 'manager' => [
                'Asistencia' => true,
                'Turnos' => true,
                'Accidentes de Trabajo' => true,
                'Entrega de Uniformes' => true,
            ],
            'auditoria' => [
                'Asistencia' => false,
                'Turnos' => false,
                'Accidentes de Trabajo' => true,
                'Entrega de Uniformes' => false,
            ],
            default => [
                'Asistencia' => $perms['Asistencia'] ?? false,
                'Turnos' => false,
                'Accidentes de Trabajo' => false,
                'Entrega de Uniformes' => false,
            ],
        };
        foreach ($defaults as $key => $value) {
            if (! array_key_exists($key, $perms)) {
                $perms[$key] = $value;
                $changed = true;
            }
        }
        if ($changed) {
            $upd->execute([grooflow_json_encode($perms), $id]);
        }
    }
}

/** Cuerpo RUT/DNI alineado con asistenciaRutMatchKey del frontend. */
function grooflow_asistencia_buk_rut_body(?string $raw): string
{
    $n = strtoupper((string) preg_replace('/[.\-\s]/', '', (string) $raw));
    if ($n === '') {
        return '';
    }
    $body = $n;
    if (preg_match('/^\d{7,8}K$/', $n)) {
        $body = substr($n, 0, -1);
    } elseif (preg_match('/^\d{8}[0-9]$/', $n) && strlen($n) === 9) {
        $body = substr($n, 0, -1);
    } elseif (! preg_match('/^\d+$/', $n)) {
        return $n;
    }
    $stripped = ltrim($body, '0');

    return strlen($stripped) >= 6 ? $stripped : $body;
}

/** Normaliza dia_entrada a dd/MM/yyyy (misma clave que FE normalizeDiaEntradaKey). */
function grooflow_asistencia_buk_dia_dmy(array $r): ?string
{
    $dia = trim((string) ($r['dia_entrada'] ?? ''));
    if ($dia !== '' && preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})$#', $dia, $m)) {
        return sprintf('%02d/%02d/%04d', (int) $m[1], (int) $m[2], (int) $m[3]);
    }
    if ($dia !== '' && preg_match('#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $dia, $m)) {
        return sprintf('%02d/%02d/%04d', (int) $m[3], (int) $m[2], (int) $m[1]);
    }
    $entrada = trim((string) ($r['entrada'] ?? ''));
    if ($entrada !== '') {
        $ts = strtotime($entrada);
        if ($ts !== false) {
            return date('d/m/Y', $ts);
        }
    }

    return null;
}

/** Clave de merge alineada con bukRecordMergeKey (rd:rut|día). */
function grooflow_asistencia_buk_merge_key(array $r): string
{
    $rut = grooflow_asistencia_buk_rut_body(isset($r['rut_trabajador']) ? (string) $r['rut_trabajador'] : null);
    $dia = grooflow_asistencia_buk_dia_dmy($r);
    if ($rut !== '' && $dia !== null && $dia !== '') {
        return 'rd:' . $rut . '|' . $dia;
    }
    if (isset($r['id']) && $r['id'] !== null && $r['id'] !== '') {
        return 'id:' . (string) $r['id'];
    }

    return 'r:' . (string) ($r['trab_id'] ?? '') . ':' . (string) ($r['dia_entrada'] ?? '') . ':' . (string) ($r['rut_trabajador'] ?? '');
}

/** Puntuación de riqueza del payload (alineada con preferRicherBukRecord FE). */
function grooflow_asistencia_buk_record_richness(array $r): int
{
    $score = 0;
    $entradaFmt = trim((string) ($r['entrada_format'] ?? ''));
    $entrada = trim((string) ($r['entrada'] ?? ''));
    if ($entradaFmt !== '' || ($entrada !== '' && $entrada !== '-' && strtolower($entrada) !== 'null')) {
        $score += 8;
    }
    if (trim((string) ($r['dispositivo'] ?? '')) !== '') {
        $score += 4;
    }
    if (trim((string) ($r['nombre'] ?? '')) !== '') {
        $score += 2;
    }
    if (trim((string) ($r['salida'] ?? '')) !== '' || trim((string) ($r['salida_format'] ?? '')) !== '') {
        $score += 1;
    }
    if (isset($r['obra_id']) || trim((string) ($r['codigo_recinto'] ?? '')) !== '') {
        $score += 1;
    }

    return $score;
}

/**
 * Fusiona payloads: conserva el más rico y rellena huecos.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 * @return array<string, mixed>
 */
function grooflow_asistencia_buk_prefer_richer(array $a, array $b): array
{
    $sa = grooflow_asistencia_buk_record_richness($a);
    $sb = grooflow_asistencia_buk_record_richness($b);
    $base = $sb > $sa ? array_merge($a, $b) : ($sa > $sb ? array_merge($b, $a) : array_merge($a, $b));
    $fillKeys = [
        'nombre', 'apellido_paterno', 'apellido_materno', 'dispositivo',
        'entrada', 'salida', 'entrada_format', 'salida_format',
        'obra_id', 'codigo_recinto', 'nombre_recinto', 'area', 'especialidad',
    ];
    $older = $sb > $sa ? $a : $b;
    $newer = $sb > $sa ? $b : $a;
    if ($sa === $sb) {
        $older = $a;
        $newer = $b;
    }
    foreach ($fillKeys as $k) {
        $nv = $newer[$k] ?? null;
        $ov = $older[$k] ?? null;
        $nEmpty = $nv === null || $nv === '' || $nv === '-';
        $oEmpty = $ov === null || $ov === '' || $ov === '-';
        if ($nEmpty && ! $oEmpty) {
            $base[$k] = $ov;
        } elseif (! $nEmpty) {
            $base[$k] = $nv;
        }
    }

    return $base;
}

/** Normaliza dia_entrada Buk (dd/MM/yyyy) o ISO a Y-m-d. */
function grooflow_asistencia_buk_dia_ymd(array $r): ?string
{
    $dia = trim((string) ($r['dia_entrada'] ?? ''));
    if ($dia !== '' && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $dia, $m)) {
        return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
    }
    if ($dia !== '' && preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $dia)) {
        return $dia;
    }
    $entrada = trim((string) ($r['entrada'] ?? ''));
    if ($entrada !== '') {
        $ts = strtotime($entrada);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
    }

    return null;
}

function grooflow_asistencia_buk_parse_dt(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '' || $raw === '-' || strtolower($raw) === 'null') {
        return null;
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }

    return date('Y-m-d H:i:s', $ts);
}

/**
 * Upsert por lotes de marcaciones Buk.
 *
 * @param list<array<string, mixed>> $records
 * @return array{upserted: int}
 */
function grooflow_asistencia_buk_records_upsert(PDO $pdo, array $records, ?string $fetchedAt = null): array
{
    grooflow_asistencia_ensure_schema($pdo);
    $fetchedAt = $fetchedAt ?: date('Y-m-d H:i:s');
    $sel = $pdo->prepare('SELECT payload FROM grooflow_asistencia_buk_records WHERE merge_key = ? LIMIT 1');
    $sql = '
        INSERT INTO grooflow_asistencia_buk_records
            (merge_key, buk_id, trab_id, rut_trabajador, dia_entrada, dia_entrada_ymd,
             recinto_codigo, nombre_recinto, area, especialidad, entrada, salida, payload, fetched_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            buk_id = VALUES(buk_id),
            trab_id = VALUES(trab_id),
            rut_trabajador = VALUES(rut_trabajador),
            dia_entrada = VALUES(dia_entrada),
            dia_entrada_ymd = VALUES(dia_entrada_ymd),
            recinto_codigo = VALUES(recinto_codigo),
            nombre_recinto = VALUES(nombre_recinto),
            area = VALUES(area),
            especialidad = VALUES(especialidad),
            entrada = VALUES(entrada),
            salida = VALUES(salida),
            payload = VALUES(payload),
            fetched_at = VALUES(fetched_at)
    ';
    $stmt = $pdo->prepare($sql);
    $upserted = 0;
    $pdo->beginTransaction();
    try {
        foreach ($records as $r) {
            if (! is_array($r)) {
                continue;
            }
            $mergeKey = grooflow_asistencia_buk_merge_key($r);
            if ($mergeKey === 'id:' || $mergeKey === 'r:::' || str_starts_with($mergeKey, 'rd:|')) {
                continue;
            }
            $merged = $r;
            $sel->execute([$mergeKey]);
            $prevRow = $sel->fetch(PDO::FETCH_ASSOC);
            if (is_array($prevRow) && ! empty($prevRow['payload'])) {
                $prev = json_decode((string) $prevRow['payload'], true);
                if (is_array($prev)) {
                    $merged = grooflow_asistencia_buk_prefer_richer($prev, $r);
                }
            }
            $stmt->execute([
                $mergeKey,
                isset($merged['id']) && is_numeric($merged['id']) ? (int) $merged['id'] : null,
                isset($merged['trab_id']) && is_numeric($merged['trab_id']) ? (int) $merged['trab_id'] : null,
                isset($merged['rut_trabajador']) ? (string) $merged['rut_trabajador'] : null,
                isset($merged['dia_entrada']) ? (string) $merged['dia_entrada'] : null,
                grooflow_asistencia_buk_dia_ymd($merged),
                isset($merged['codigo_recinto']) ? (string) $merged['codigo_recinto'] : null,
                isset($merged['nombre_recinto']) ? (string) $merged['nombre_recinto'] : null,
                isset($merged['area']) ? (string) $merged['area'] : null,
                isset($merged['especialidad']) ? (string) $merged['especialidad'] : null,
                grooflow_asistencia_buk_parse_dt(isset($merged['entrada']) ? (string) $merged['entrada'] : null),
                grooflow_asistencia_buk_parse_dt(isset($merged['salida']) ? (string) $merged['salida'] : null),
                grooflow_json_encode($merged),
                $fetchedAt,
            ]);
            $upserted++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['upserted' => $upserted];
}

/**
 * Lista marcaciones por rango de fechas (Y-m-d).
 *
 * @return list<array<string, mixed>>
 */
function grooflow_asistencia_buk_records_list(
    PDO $pdo,
    string $fromYmd,
    string $toYmd,
    ?string $recinto = null
): array {
    grooflow_asistencia_ensure_schema($pdo);
    if (! preg_match('#^\d{4}-\d{2}-\d{2}$#', $fromYmd) || ! preg_match('#^\d{4}-\d{2}-\d{2}$#', $toYmd)) {
        throw new InvalidArgumentException('Fechas from/to inválidas (usa YYYY-MM-DD)');
    }
    if ($fromYmd > $toYmd) {
        [$fromYmd, $toYmd] = [$toYmd, $fromYmd];
    }
    $sql = '
        SELECT payload FROM grooflow_asistencia_buk_records
        WHERE dia_entrada_ymd IS NOT NULL
          AND dia_entrada_ymd >= ?
          AND dia_entrada_ymd <= ?
    ';
    $params = [$fromYmd, $toYmd];
    if ($recinto !== null && trim($recinto) !== '') {
        $sql .= ' AND recinto_codigo = ?';
        $params[] = trim($recinto);
    }
    $sql .= ' ORDER BY dia_entrada_ymd ASC, merge_key ASC LIMIT 50000';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $payload = grooflow_json_decode((string) ($row['payload'] ?? ''));
        if (is_array($payload)) {
            $out[] = $payload;
        }
    }

    return $out;
}

/** @return array{days: int, records: int, min_ymd: ?string, max_ymd: ?string} */
function grooflow_asistencia_buk_records_stats(PDO $pdo): array
{
    grooflow_asistencia_ensure_schema($pdo);
    $row = $pdo->query('
        SELECT COUNT(*) AS records,
               COUNT(DISTINCT dia_entrada_ymd) AS days,
               MIN(dia_entrada_ymd) AS min_ymd,
               MAX(dia_entrada_ymd) AS max_ymd
        FROM grooflow_asistencia_buk_records
        WHERE dia_entrada_ymd IS NOT NULL
    ')->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'days' => (int) ($row['days'] ?? 0),
        'records' => (int) ($row['records'] ?? 0),
        'min_ymd' => isset($row['min_ymd']) ? (string) $row['min_ymd'] : null,
        'max_ymd' => isset($row['max_ymd']) ? (string) $row['max_ymd'] : null,
    ];
}
