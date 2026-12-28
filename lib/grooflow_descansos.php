<?php

declare(strict_types=1);

require_once __DIR__ . '/grooflow_descansos_calc.php';
require_once __DIR__ . '/grooflow_blob_store.php';
require_once __DIR__ . '/grooflow_audit.php';
require_once __DIR__ . '/grooflow_hr.php';

const GROOFLOW_DM_MODULE = 'Descansos y Citas';

function grooflow_dm_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done || $pdo->inTransaction()) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_config (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            plazo_horas INT NOT NULL DEFAULT 48,
            max_file_bytes INT NOT NULL DEFAULT 5242880,
            employer_cap INT NOT NULL DEFAULT 20,
            alert_thresholds JSON NULL,
            allowed_mimes JSON NULL,
            notify_emails VARCHAR(500) NULL,
            public_base_url VARCHAR(255) NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_solicitudes (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            codigo VARCHAR(24) NOT NULL,
            colaborador_buk_id INT UNSIGNED NOT NULL,
            dni VARCHAR(20) NOT NULL,
            colaborador_nombre VARCHAR(190) NOT NULL,
            sede VARCHAR(160) NULL,
            area VARCHAR(160) NULL,
            cargo VARCHAR(160) NULL,
            tipo VARCHAR(20) NOT NULL,
            estado VARCHAR(40) NOT NULL DEFAULT 'recibido',
            observacion_colaborador TEXT NULL,
            observacion_publica TEXT NULL,
            observacion_interna TEXT NULL,
            responsable_id INT UNSIGNED NULL,
            responsable_nombre VARCHAR(160) NULL,
            fecha_revision DATETIME NULL,
            fecha_limite_subsanacion DATE NULL,
            plazo_estado VARCHAR(40) NULL,
            plazo_justificacion TEXT NULL,
            motivo_cancelacion TEXT NULL,
            canal VARCHAR(20) NOT NULL DEFAULT 'portal',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_gf_dm_codigo (codigo),
            KEY idx_gf_dm_buk (colaborador_buk_id),
            KEY idx_gf_dm_estado (estado),
            KEY idx_gf_dm_tipo (tipo),
            KEY idx_gf_dm_sede (sede),
            KEY idx_gf_dm_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_descansos (
            solicitud_id INT UNSIGNED NOT NULL PRIMARY KEY,
            origen VARCHAR(30) NOT NULL,
            fecha_emision DATE NULL,
            fecha_inicio DATE NOT NULL,
            fecha_fin DATE NOT NULL,
            dias_calendario INT NOT NULL DEFAULT 0,
            tipo_contingencia VARCHAR(80) NULL,
            estado_citt VARCHAR(40) NOT NULL DEFAULT 'no_aplica',
            fecha_citt DATE NULL,
            estado_subsidio VARCHAR(40) NOT NULL DEFAULT 'no_aplica',
            justificacion_tardia TEXT NULL,
            KEY idx_gf_dm_desc_inicio (fecha_inicio)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_citas (
            solicitud_id INT UNSIGNED NOT NULL PRIMARY KEY,
            fecha_cita DATE NOT NULL,
            hora_inicio VARCHAR(8) NULL,
            hora_fin VARCHAR(8) NULL,
            tipo_atencion VARCHAR(40) NOT NULL DEFAULT 'consulta',
            es_emergencia TINYINT(1) NOT NULL DEFAULT 0,
            permiso_solicitado TINYINT(1) NOT NULL DEFAULT 0,
            permiso_estado VARCHAR(30) NOT NULL DEFAULT 'no_solicitado',
            minutos_permiso INT NULL,
            fecha_constancia DATE NULL,
            resultado_atencion VARCHAR(190) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_documentos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            solicitud_id INT UNSIGNED NOT NULL,
            tipo_documento VARCHAR(60) NOT NULL,
            nombre_original VARCHAR(190) NOT NULL,
            mime VARCHAR(80) NOT NULL,
            size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
            data MEDIUMBLOB NOT NULL,
            estado_revision VARCHAR(40) NOT NULL DEFAULT 'pendiente',
            observacion VARCHAR(255) NULL,
            uploaded_by VARCHAR(40) NOT NULL DEFAULT 'colaborador',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_gf_dm_doc_sol (solicitud_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_historial (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            solicitud_id INT UNSIGNED NOT NULL,
            estado_anterior VARCHAR(40) NULL,
            estado_nuevo VARCHAR(40) NULL,
            accion VARCHAR(60) NOT NULL,
            comentario TEXT NULL,
            usuario_id INT UNSIGNED NULL,
            usuario_nombre VARCHAR(160) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_gf_dm_hist_sol (solicitud_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_otp (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            dni_hash CHAR(64) NOT NULL,
            code_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_gf_dm_otp_dni (dni_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_sesiones (
            token_hash CHAR(64) NOT NULL PRIMARY KEY,
            buk_id INT UNSIGNED NOT NULL,
            dni VARCHAR(20) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_dm_rate (
            rate_key VARCHAR(80) NOT NULL PRIMARY KEY,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            window_start DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $exists = (int) $pdo->query('SELECT COUNT(*) FROM grooflow_dm_config WHERE id = 1')->fetchColumn();
    if ($exists === 0) {
        $pdo->prepare('INSERT INTO grooflow_dm_config (id, alert_thresholds, allowed_mimes) VALUES (1, ?, ?)')
            ->execute([
                json_encode([10, 15, 18, 20, 21]),
                json_encode(['application/pdf', 'image/jpeg', 'image/png']),
            ]);
    }
    $done = true;
}

function grooflow_dm_config(PDO $pdo): array
{
    grooflow_dm_ensure_schema($pdo);
    $row = $pdo->query('SELECT * FROM grooflow_dm_config WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $thresholds = json_decode((string) ($row['alert_thresholds'] ?? ''), true);
    $mimes = json_decode((string) ($row['allowed_mimes'] ?? ''), true);

    return [
        'plazoHoras' => (int) ($row['plazo_horas'] ?? 48),
        'maxFileBytes' => (int) ($row['max_file_bytes'] ?? 5242880),
        'employerCap' => (int) ($row['employer_cap'] ?? 20),
        'alertThresholds' => is_array($thresholds) ? array_map('intval', $thresholds) : [10, 15, 18, 20, 21],
        'allowedMimes' => is_array($mimes) ? $mimes : ['application/pdf', 'image/jpeg', 'image/png'],
        'notifyEmails' => (string) ($row['notify_emails'] ?? ''),
        'publicBaseUrl' => (string) ($row['public_base_url'] ?? ''),
    ];
}

function grooflow_dm_client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    return substr($ip, 0, 64);
}

function grooflow_dm_rate_limit(PDO $pdo, string $bucket, int $max = 12, int $windowSec = 900): void
{
    grooflow_dm_ensure_schema($pdo);
    $key = substr(hash('sha256', $bucket . '|' . grooflow_dm_client_ip()), 0, 80);
    $row = $pdo->prepare('SELECT hits, window_start FROM grooflow_dm_rate WHERE rate_key = ?');
    $row->execute([$key]);
    $cur = $row->fetch(PDO::FETCH_ASSOC);
    $now = time();
    if (!$cur || (strtotime((string) $cur['window_start']) + $windowSec) < $now) {
        $pdo->prepare('REPLACE INTO grooflow_dm_rate (rate_key, hits, window_start) VALUES (?, 1, NOW())')->execute([$key]);

        return;
    }
    if ((int) $cur['hits'] >= $max) {
        throw new RuntimeException('Demasiados intentos. Espera unos minutos e inténtalo de nuevo.');
    }
    $pdo->prepare('UPDATE grooflow_dm_rate SET hits = hits + 1 WHERE rate_key = ?')->execute([$key]);
}

function grooflow_dm_norm_dni(string $dni): string
{
    return preg_replace('/\D+/', '', $dni) ?? '';
}

function grooflow_dm_find_employee(PDO $pdo, string $dni): ?array
{
    $dni = grooflow_dm_norm_dni($dni);
    if (strlen($dni) < 8) {
        return null;
    }
    if (!function_exists('table_exists') || !table_exists($pdo, 'grooflow_buk_empleados')) {
        return null;
    }
    $stmt = $pdo->prepare("
        SELECT buk_id, full_name, first_name, surname, document_number, email, personal_email,
               phone, birthday, sede, area, cargo, especialidad, payload
        FROM grooflow_buk_empleados
        WHERE is_active = 1 AND COALESCE(is_terminated, 0) = 0
          AND REPLACE(REPLACE(REPLACE(document_number, '.', ''), '-', ''), ' ', '') = ?
        LIMIT 1
    ");
    $stmt->execute([$dni]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function grooflow_dm_employee_public(array $row): array
{
    $name = trim((string) ($row['full_name'] ?? ''));
    if ($name === '') {
        $name = trim(trim((string) ($row['first_name'] ?? '')) . ' ' . trim((string) ($row['surname'] ?? '')));
    }
    $area = trim((string) ($row['area'] ?? ''));
    $payload = [];
    if (!empty($row['payload'])) {
        $decoded = is_array($row['payload']) ? $row['payload'] : json_decode((string) $row['payload'], true);
        if (is_array($decoded['normalized'] ?? null)) {
            $n = $decoded['normalized'];
            $area = trim((string) ($n['orgAreaParentName'] ?? $n['orgAreaName'] ?? $area));
        }
    }
    $cargo = trim((string) ($row['cargo'] ?? ''));
    if ($cargo === '') {
        $cargo = trim((string) ($row['especialidad'] ?? ''));
    }

    return [
        'bukId' => (int) $row['buk_id'],
        'nombre' => $name,
        'sede' => trim((string) ($row['sede'] ?? '')),
        'area' => $area,
        'cargo' => $cargo,
        'dni' => grooflow_dm_norm_dni((string) ($row['document_number'] ?? '')),
    ];
}

function grooflow_dm_mask_email(string $email): string
{
    $email = trim($email);
    if (!str_contains($email, '@')) {
        return '';
    }
    [$user, $domain] = explode('@', $email, 2);
    $keep = min(2, strlen($user));

    return substr($user, 0, $keep) . str_repeat('*', max(1, strlen($user) - $keep)) . '@' . $domain;
}

function grooflow_dm_issue_session(PDO $pdo, array $emp): string
{
    $token = bin2hex(random_bytes(24));
    $pdo->prepare('INSERT INTO grooflow_dm_sesiones (token_hash, buk_id, dni, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 2 HOUR))')
        ->execute([hash('sha256', $token), (int) $emp['buk_id'], grooflow_dm_norm_dni((string) $emp['document_number'])]);

    return $token;
}

function grooflow_dm_session(PDO $pdo, string $token): ?array
{
    grooflow_dm_ensure_schema($pdo);
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT buk_id, dni FROM grooflow_dm_sesiones WHERE token_hash = ? AND expires_at > NOW() LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function grooflow_dm_history(PDO $pdo, int $solicitudId, string $accion, ?string $from, ?string $to, ?string $comment, ?int $userId, ?string $userName): void
{
    $pdo->prepare('
        INSERT INTO grooflow_dm_historial (solicitud_id, estado_anterior, estado_nuevo, accion, comentario, usuario_id, usuario_nombre)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ')->execute([$solicitudId, $from, $to, $accion, $comment, $userId, $userName]);
}

function grooflow_dm_next_code(PDO $pdo): string
{
    $prefix = 'DM-' . date('Y') . '-';
    $stmt = $pdo->prepare('SELECT codigo FROM grooflow_dm_solicitudes WHERE codigo LIKE ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$prefix . '%']);
    $last = (string) $stmt->fetchColumn();
    $n = 1;
    if (preg_match('/(\d+)$/', $last, $m)) {
        $n = ((int) $m[1]) + 1;
    }

    return $prefix . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
}

function grooflow_dm_decode_file(array $file, array $cfg): array
{
    $name = trim((string) ($file['name'] ?? 'documento'));
    $dataUrl = trim((string) ($file['dataUrl'] ?? ''));
    if ($dataUrl === '' || !preg_match('#^data:([a-z0-9.+/-]+);base64,(.+)$#si', $dataUrl, $m)) {
        throw new GrooflowValidation(['file' => 'Adjunta un PDF o una imagen válida.']);
    }
    $bin = base64_decode($m[2], true);
    if ($bin === false || $bin === '') {
        throw new GrooflowValidation(['file' => 'El archivo está vacío o dañado.']);
    }
    if (strlen($bin) > (int) $cfg['maxFileBytes']) {
        throw new GrooflowValidation(['file' => 'El archivo supera el tamaño máximo permitido.']);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($bin) ?: strtolower($m[1]);
    if ($mime === 'image/jpg') {
        $mime = 'image/jpeg';
    }
    if (!in_array($mime, $cfg['allowedMimes'], true)) {
        throw new GrooflowValidation(['file' => 'Solo se aceptan PDF, JPG o PNG.']);
    }

    return [
        'name' => substr($name !== '' ? $name : 'documento', 0, 190),
        'mime' => $mime,
        'bin' => $bin,
        'tipo' => trim((string) ($file['tipo'] ?? 'otro')) ?: 'otro',
    ];
}

function grooflow_dm_save_docs(PDO $pdo, int $solicitudId, array $files, array $cfg, string $uploadedBy): void
{
    $ins = $pdo->prepare('
        INSERT INTO grooflow_dm_documentos (solicitud_id, tipo_documento, nombre_original, mime, size_bytes, data, uploaded_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    foreach ($files as $file) {
        if (!is_array($file)) {
            continue;
        }
        $decoded = grooflow_dm_decode_file($file, $cfg);
        $stored = grooflow_blob_store('descansos', $decoded['bin'], $decoded['mime']);
        $ins->execute([
            $solicitudId,
            $decoded['tipo'],
            $decoded['name'],
            $decoded['mime'],
            strlen($decoded['bin']),
            $stored,
            $uploadedBy,
        ]);
    }
}

function grooflow_dm_validated_states(): array
{
    return ['conforme', 'registrado_planilla', 'cerrado'];
}

/** @return list<array{start:string,end:string,solicitudId:int,codigo:string}> */
function grooflow_dm_validated_periods(PDO $pdo, int $bukId, ?int $excludeId = null): array
{
    $states = grooflow_dm_validated_states();
    $in = implode(',', array_fill(0, count($states), '?'));
    $sql = "
        SELECT s.id, s.codigo, d.fecha_inicio, d.fecha_fin
        FROM grooflow_dm_solicitudes s
        JOIN grooflow_dm_descansos d ON d.solicitud_id = s.id
        WHERE s.colaborador_buk_id = ? AND s.tipo = 'descanso' AND s.estado IN ($in)
    ";
    $params = array_merge([$bukId], $states);
    if ($excludeId) {
        $sql .= ' AND s.id <> ?';
        $params[] = $excludeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out[] = [
            'start' => (string) $row['fecha_inicio'],
            'end' => (string) $row['fecha_fin'],
            'solicitudId' => (int) $row['id'],
            'codigo' => (string) $row['codigo'],
        ];
    }

    return $out;
}

function grooflow_dm_incapacity_snapshot(PDO $pdo, int $bukId, int $year, ?array $extraPeriod = null): array
{
    $cfg = grooflow_dm_config($pdo);
    $periods = grooflow_dm_validated_periods($pdo, $bukId);
    if ($extraPeriod) {
        $periods[] = $extraPeriod;
    }
    $byYear = grooflow_dm_days_by_year($periods);
    $total = (int) ($byYear[$year] ?? 0);
    $split = grooflow_dm_split_tramos(0, $total, (int) $cfg['employerCap']);
    $alerts = [];
    foreach ($cfg['alertThresholds'] as $th) {
        if ($total >= (int) $th) {
            $alerts[] = (int) $th;
        }
    }

    return [
        'year' => $year,
        'diasAcumulados' => $total,
        'diasEmpleador' => $split['empleador'],
        'diasDesdeDia21' => $split['desdeDia21'],
        'alertas' => $alerts,
        'periodos' => $periods,
        'byYear' => $byYear,
    ];
}

function grooflow_dm_row_to_app(PDO $pdo, array $row, bool $detail = false): array
{
    $id = (int) $row['id'];
    $item = [
        'id' => $id,
        'codigo' => $row['codigo'],
        'bukId' => (int) $row['colaborador_buk_id'],
        'dni' => $row['dni'],
        'colaborador' => $row['colaborador_nombre'],
        'sede' => $row['sede'],
        'area' => $row['area'],
        'cargo' => $row['cargo'],
        'tipo' => $row['tipo'],
        'estado' => $row['estado'],
        'observacionColaborador' => $row['observacion_colaborador'],
        'observacionPublica' => $row['observacion_publica'],
        'observacionInterna' => $row['observacion_interna'],
        'responsableNombre' => $row['responsable_nombre'],
        'fechaRevision' => $row['fecha_revision'],
        'fechaLimiteSubsanacion' => $row['fecha_limite_subsanacion'],
        'plazoEstado' => $row['plazo_estado'],
        'plazoJustificacion' => $row['plazo_justificacion'],
        'motivoCancelacion' => $row['motivo_cancelacion'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
    if ($row['tipo'] === 'descanso') {
        $d = $pdo->prepare('SELECT * FROM grooflow_dm_descansos WHERE solicitud_id = ?');
        $d->execute([$id]);
        $desc = $d->fetch(PDO::FETCH_ASSOC) ?: [];
        $item['descanso'] = [
            'origen' => $desc['origen'] ?? '',
            'fechaEmision' => $desc['fecha_emision'] ?? null,
            'fechaInicio' => $desc['fecha_inicio'] ?? null,
            'fechaFin' => $desc['fecha_fin'] ?? null,
            'dias' => (int) ($desc['dias_calendario'] ?? 0),
            'contingencia' => $desc['tipo_contingencia'] ?? null,
            'estadoCitt' => $desc['estado_citt'] ?? 'no_aplica',
            'fechaCitt' => $desc['fecha_citt'] ?? null,
            'estadoSubsidio' => $desc['estado_subsidio'] ?? 'no_aplica',
        ];
    } else {
        $c = $pdo->prepare('SELECT * FROM grooflow_dm_citas WHERE solicitud_id = ?');
        $c->execute([$id]);
        $cita = $c->fetch(PDO::FETCH_ASSOC) ?: [];
        $item['cita'] = [
            'fecha' => $cita['fecha_cita'] ?? null,
            'horaInicio' => $cita['hora_inicio'] ?? null,
            'horaFin' => $cita['hora_fin'] ?? null,
            'tipoAtencion' => $cita['tipo_atencion'] ?? null,
            'esEmergencia' => !empty($cita['es_emergencia']),
            'permisoSolicitado' => !empty($cita['permiso_solicitado']),
            'permisoEstado' => $cita['permiso_estado'] ?? 'no_solicitado',
            'minutosPermiso' => isset($cita['minutos_permiso']) ? (int) $cita['minutos_permiso'] : null,
            'fechaConstancia' => $cita['fecha_constancia'] ?? null,
            'resultado' => $cita['resultado_atencion'] ?? null,
        ];
    }
    if ($detail) {
        $docs = $pdo->prepare('SELECT id, tipo_documento, nombre_original, mime, size_bytes, estado_revision, observacion, uploaded_by, created_at FROM grooflow_dm_documentos WHERE solicitud_id = ? ORDER BY id');
        $docs->execute([$id]);
        $item['documentos'] = $docs->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $hist = $pdo->prepare('SELECT * FROM grooflow_dm_historial WHERE solicitud_id = ? ORDER BY id');
        $hist->execute([$id]);
        $item['historial'] = $hist->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($row['tipo'] === 'descanso') {
            $year = (int) substr((string) ($item['descanso']['fechaInicio'] ?? date('Y')), 0, 4);
            $before = grooflow_dm_incapacity_snapshot($pdo, (int) $row['colaborador_buk_id'], $year);
            $item['acumulado'] = $before;
        }
    }

    return $item;
}

function grooflow_dm_require(PDO $pdo, string $action = 'ver'): array
{
    grooflow_assert_module($pdo, [GROOFLOW_DM_MODULE, 'Recursos Humanos']);
    $ctx = grooflow_access_context($pdo);
    if ($action !== 'ver') {
        grooflow_assert_module_write($pdo, [GROOFLOW_DM_MODULE, 'Recursos Humanos'], $action === 'eliminar' ? 'DELETE' : 'POST');
    }

    return $ctx;
}

function grooflow_dm_public_identificar(PDO $pdo, array $body): array
{
    grooflow_dm_rate_limit($pdo, 'identificar');
    grooflow_dm_ensure_schema($pdo);
    $dni = grooflow_dm_norm_dni((string) ($body['dni'] ?? ''));
    $generic = [
        'ok' => true,
        'message' => 'Si el DNI está registrado, continúa con tu fecha de nacimiento. Si tienes correo en ficha, también puedes usar el código enviado.',
        'emailHint' => null,
    ];
    if (strlen($dni) < 8) {
        return $generic;
    }
    $emp = grooflow_dm_find_employee($pdo, $dni);
    if (!$emp) {
        return $generic;
    }
    $email = trim((string) ($emp['personal_email'] ?? '')) ?: trim((string) ($emp['email'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $code = (string) random_int(100000, 999999);
        $pdo->prepare('DELETE FROM grooflow_dm_otp WHERE dni_hash = ?')->execute([hash('sha256', $dni)]);
        $pdo->prepare('INSERT INTO grooflow_dm_otp (dni_hash, code_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))')
            ->execute([hash('sha256', $dni), hash('sha256', $code)]);
        $subject = 'Código de verificación Groomers';
        $msg = "Tu código para registrar un descanso o cita médica es: {$code}\nVence en 10 minutos.\nSi no lo solicitaste, ignora este mensaje.";
        @mail($email, $subject, $msg, 'Content-Type: text/plain; charset=UTF-8');
        $generic['emailHint'] = grooflow_dm_mask_email($email);
    }

    return $generic;
}

function grooflow_dm_public_verificar(PDO $pdo, array $body): array
{
    grooflow_dm_rate_limit($pdo, 'verificar', 10);
    grooflow_dm_ensure_schema($pdo);
    $dni = grooflow_dm_norm_dni((string) ($body['dni'] ?? ''));
    $otp = preg_replace('/\D+/', '', (string) ($body['otp'] ?? '')) ?? '';
    $birthday = trim((string) ($body['birthday'] ?? ''));
    $fail = ['ok' => false, 'error' => 'No pudimos verificar tu identidad. Revisa los datos o comunícate con Recursos Humanos.'];
    $emp = grooflow_dm_find_employee($pdo, $dni);
    if (!$emp) {
        return $fail;
    }
    $ok = false;
    if ($otp !== '') {
        $stmt = $pdo->prepare('SELECT id, code_hash, attempts FROM grooflow_dm_otp WHERE dni_hash = ? AND expires_at > NOW() ORDER BY id DESC LIMIT 1');
        $stmt->execute([hash('sha256', $dni)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && (int) $row['attempts'] < 5 && hash_equals((string) $row['code_hash'], hash('sha256', $otp))) {
            $ok = true;
            $pdo->prepare('DELETE FROM grooflow_dm_otp WHERE id = ?')->execute([(int) $row['id']]);
        } elseif ($row) {
            $pdo->prepare('UPDATE grooflow_dm_otp SET attempts = attempts + 1 WHERE id = ?')->execute([(int) $row['id']]);
        }
    }
    if (!$ok && $birthday !== '') {
        $stored = substr((string) ($emp['birthday'] ?? ''), 0, 10);
        if ($stored !== '' && hash_equals($stored, $birthday)) {
            $ok = true;
        }
    }
    if (!$ok) {
        return $fail;
    }
    $token = grooflow_dm_issue_session($pdo, $emp);

    return [
        'ok' => true,
        'token' => $token,
        'colaborador' => grooflow_dm_employee_public($emp),
    ];
}

function grooflow_dm_public_create(PDO $pdo, array $body): array
{
    grooflow_dm_rate_limit($pdo, 'crear', 8);
    grooflow_dm_ensure_schema($pdo);
    $session = grooflow_dm_session($pdo, (string) ($body['token'] ?? ''));
    if (!$session) {
        throw new RuntimeException('La verificación expiró. Vuelve a identificarte.');
    }
    $emp = grooflow_dm_find_employee($pdo, (string) $session['dni']);
    if (!$emp) {
        throw new RuntimeException('No se encontró al colaborador.');
    }
    $pub = grooflow_dm_employee_public($emp);
    $tipo = (string) ($body['tipo'] ?? '');
    if (!in_array($tipo, ['descanso', 'cita'], true)) {
        throw new GrooflowValidation(['tipo' => 'Elige descanso médico o cita médica.']);
    }
    if (empty($body['declaracion'])) {
        throw new GrooflowValidation(['declaracion' => 'Debes declarar que la información es verdadera.']);
    }
    $cfg = grooflow_dm_config($pdo);
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    if ($tipo === 'descanso' && $files === []) {
        throw new GrooflowValidation(['files' => 'Adjunta el certificado o CITT.']);
    }

    $codigo = grooflow_dm_next_code($pdo);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('
            INSERT INTO grooflow_dm_solicitudes
            (codigo, colaborador_buk_id, dni, colaborador_nombre, sede, area, cargo, tipo, estado, observacion_colaborador, canal)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'recibido\', ?, \'portal\')
        ')->execute([
            $codigo,
            $pub['bukId'],
            $pub['dni'],
            $pub['nombre'],
            $pub['sede'],
            $pub['area'],
            $pub['cargo'],
            $tipo,
            trim((string) ($body['observacion'] ?? '')) ?: null,
        ]);
        $id = (int) $pdo->lastInsertId();
        $plazoEstado = null;
        if ($tipo === 'descanso') {
            $inicio = trim((string) ($body['fechaInicio'] ?? ''));
            $fin = trim((string) ($body['fechaFin'] ?? ''));
            $dias = grooflow_dm_calendar_days($inicio, $fin);
            if ($dias <= 0) {
                throw new GrooflowValidation(['fechaFin' => 'La fecha de término no puede ser anterior al inicio.']);
            }
            $dup = $pdo->prepare("
                SELECT s.codigo FROM grooflow_dm_solicitudes s
                JOIN grooflow_dm_descansos d ON d.solicitud_id = s.id
                WHERE s.colaborador_buk_id = ? AND s.estado <> 'cancelado'
                  AND d.fecha_inicio = ? AND d.fecha_fin = ?
                LIMIT 1
            ");
            $dup->execute([$pub['bukId'], $inicio, $fin]);
            if ($dup->fetchColumn()) {
                throw new GrooflowValidation(['fechaInicio' => 'Ya existe una solicitud con las mismas fechas.']);
            }
            $hours = grooflow_dm_hours_late($inicio, date('Y-m-d H:i:s'));
            $plazoEstado = $hours <= (int) $cfg['plazoHoras'] ? 'dentro_plazo' : 'fuera_plazo';
            $origen = (string) ($body['origen'] ?? 'particular');
            $citt = $origen === 'essalud' ? 'recibido' : 'pendiente';
            $pdo->prepare('
                INSERT INTO grooflow_dm_descansos
                (solicitud_id, origen, fecha_emision, fecha_inicio, fecha_fin, dias_calendario, tipo_contingencia, estado_citt, justificacion_tardia)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                $id,
                $origen,
                trim((string) ($body['fechaEmision'] ?? '')) ?: null,
                $inicio,
                $fin,
                $dias,
                trim((string) ($body['contingencia'] ?? '')) ?: null,
                $citt,
                trim((string) ($body['justificacionTardia'] ?? '')) ?: null,
            ]);
        } else {
            $fecha = trim((string) ($body['fechaCita'] ?? ''));
            if (!grooflow_dm_parse_date($fecha)) {
                throw new GrooflowValidation(['fechaCita' => 'Indica la fecha de la cita.']);
            }
            $pdo->prepare('
                INSERT INTO grooflow_dm_citas
                (solicitud_id, fecha_cita, hora_inicio, hora_fin, tipo_atencion, es_emergencia, permiso_solicitado, permiso_estado)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                $id,
                $fecha,
                trim((string) ($body['horaInicio'] ?? '')) ?: null,
                trim((string) ($body['horaFin'] ?? '')) ?: null,
                trim((string) ($body['tipoAtencion'] ?? 'consulta')) ?: 'consulta',
                !empty($body['esEmergencia']) ? 1 : 0,
                !empty($body['permisoSolicitado']) ? 1 : 0,
                !empty($body['permisoSolicitado']) ? 'pendiente' : 'no_solicitado',
            ]);
            $hours = grooflow_dm_hours_late($fecha, date('Y-m-d H:i:s'));
            $plazoEstado = $hours <= (int) $cfg['plazoHoras'] ? 'dentro_plazo' : 'fuera_plazo';
        }
        $pdo->prepare('UPDATE grooflow_dm_solicitudes SET plazo_estado = ? WHERE id = ?')->execute([$plazoEstado, $id]);
        grooflow_dm_save_docs($pdo, $id, $files, $cfg, 'colaborador');
        grooflow_dm_history($pdo, $id, 'registro', null, 'recibido', 'Solicitud registrada desde el portal', null, $pub['nombre']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    grooflow_audit_safe($pdo, 'descansos.create', 'dm_solicitud', $id, ['codigo' => $codigo, 'tipo' => $tipo]);
    if ($cfg['notifyEmails'] !== '') {
        foreach (preg_split('/[,;]+/', $cfg['notifyEmails']) ?: [] as $to) {
            $to = trim($to);
            if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                @mail($to, 'Nueva solicitud ' . $codigo, "Se registró una solicitud de {$tipo} ({$codigo}).", 'Content-Type: text/plain; charset=UTF-8');
            }
        }
    }

    return [
        'ok' => true,
        'codigo' => $codigo,
        'tipo' => $tipo,
        'estado' => 'recibido',
        'colaborador' => $pub['nombre'],
        'createdAt' => date('c'),
        'message' => 'Tu solicitud ha sido registrada correctamente. Guarda tu código de seguimiento para consultar su estado.',
    ];
}

function grooflow_dm_public_track(PDO $pdo, array $body): array
{
    grooflow_dm_rate_limit($pdo, 'seguimiento', 10);
    grooflow_dm_ensure_schema($pdo);
    $codigo = strtoupper(trim((string) ($body['codigo'] ?? '')));
    $verified = grooflow_dm_public_verificar($pdo, $body);
    if (empty($verified['ok'])) {
        return ['ok' => false, 'error' => 'No pudimos consultar esa solicitud. Revisa el código y tu verificación.'];
    }
    $stmt = $pdo->prepare('SELECT * FROM grooflow_dm_solicitudes WHERE codigo = ? AND dni = ? LIMIT 1');
    $stmt->execute([$codigo, grooflow_dm_norm_dni((string) ($body['dni'] ?? ''))]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'No pudimos consultar esa solicitud. Revisa el código y tu verificación.'];
    }

    return [
        'ok' => true,
        'token' => $verified['token'],
        'item' => [
            'codigo' => $row['codigo'],
            'tipo' => $row['tipo'],
            'estado' => $row['estado'],
            'createdAt' => $row['created_at'],
            'observacionPublica' => $row['observacion_publica'],
            'puedeSubsanar' => in_array($row['estado'], ['observado', 'pendiente_subsanacion'], true),
        ],
    ];
}

function grooflow_dm_public_subsanar(PDO $pdo, array $body): array
{
    grooflow_dm_rate_limit($pdo, 'subsanar', 8);
    $session = grooflow_dm_session($pdo, (string) ($body['token'] ?? ''));
    if (!$session) {
        throw new RuntimeException('La verificación expiró. Vuelve a identificarte.');
    }
    $codigo = strtoupper(trim((string) ($body['codigo'] ?? '')));
    $stmt = $pdo->prepare('SELECT * FROM grooflow_dm_solicitudes WHERE codigo = ? AND dni = ? LIMIT 1');
    $stmt->execute([$codigo, $session['dni']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !in_array($row['estado'], ['observado', 'pendiente_subsanacion'], true)) {
        throw new RuntimeException('Esta solicitud no admite subsanación en este momento.');
    }
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    if ($files === []) {
        throw new GrooflowValidation(['files' => 'Adjunta los documentos solicitados.']);
    }
    grooflow_dm_save_docs($pdo, (int) $row['id'], $files, grooflow_dm_config($pdo), 'colaborador');
    $pdo->prepare("UPDATE grooflow_dm_solicitudes SET estado = 'pendiente_revision' WHERE id = ?")->execute([(int) $row['id']]);
    grooflow_dm_history($pdo, (int) $row['id'], 'subsanacion', $row['estado'], 'pendiente_revision', 'El colaborador adjuntó documentos', null, $row['colaborador_nombre']);

    return ['ok' => true, 'estado' => 'pendiente_revision'];
}

function grooflow_dm_list(PDO $pdo, array $q): array
{
    grooflow_dm_ensure_schema($pdo);
    $where = ['1=1'];
    $params = [];
    if (!empty($q['q'])) {
        $where[] = '(s.codigo LIKE ? OR s.dni LIKE ? OR s.colaborador_nombre LIKE ?)';
        $like = '%' . trim((string) $q['q']) . '%';
        array_push($params, $like, $like, $like);
    }
    foreach (['sede' => 's.sede', 'estado' => 's.estado', 'tipo' => 's.tipo', 'area' => 's.area'] as $key => $col) {
        if (!empty($q[$key])) {
            $where[] = "$col = ?";
            $params[] = $q[$key];
        }
    }
    if (!empty($q['from'])) {
        $where[] = 's.created_at >= ?';
        $params[] = $q['from'] . ' 00:00:00';
    }
    if (!empty($q['to'])) {
        $where[] = 's.created_at <= ?';
        $params[] = $q['to'] . ' 23:59:59';
    }
    $sql = 'SELECT s.* FROM grooflow_dm_solicitudes s WHERE ' . implode(' AND ', $where) . ' ORDER BY s.id DESC LIMIT 500';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $items[] = grooflow_dm_row_to_app($pdo, $row, false);
    }

    return $items;
}

function grooflow_dm_dashboard(PDO $pdo, array $q): array
{
    $items = grooflow_dm_list($pdo, $q);
    $stats = [
        'total' => count($items),
        'descansos' => 0,
        'citas' => 0,
        'pendientes' => 0,
        'observadas' => 0,
        'conformes' => 0,
        'diasDescanso' => 0,
        'seguimientoEssalud' => 0,
    ];
    $byMonth = [];
    $bySedeDesc = [];
    $bySedeCita = [];
    $byEstado = [];
    foreach ($items as $it) {
        if ($it['tipo'] === 'descanso') {
            $stats['descansos']++;
            $stats['diasDescanso'] += (int) ($it['descanso']['dias'] ?? 0);
            $sede = $it['sede'] ?: 'Sin sede';
            $bySedeDesc[$sede] = ($bySedeDesc[$sede] ?? 0) + 1;
            if (($it['descanso']['origen'] ?? '') === 'particular' && in_array($it['descanso']['estadoCitt'] ?? '', ['pendiente', 'por_canjear'], true)) {
                $stats['seguimientoEssalud']++;
            }
        } else {
            $stats['citas']++;
            $sede = $it['sede'] ?: 'Sin sede';
            $bySedeCita[$sede] = ($bySedeCita[$sede] ?? 0) + 1;
        }
        if (in_array($it['estado'], ['recibido', 'pendiente_revision'], true)) {
            $stats['pendientes']++;
        }
        if (in_array($it['estado'], ['observado', 'pendiente_subsanacion'], true)) {
            $stats['observadas']++;
        }
        if (in_array($it['estado'], ['conforme', 'registrado_planilla', 'cerrado'], true)) {
            $stats['conformes']++;
        }
        $month = substr((string) $it['createdAt'], 0, 7);
        $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
        $byEstado[$it['estado']] = ($byEstado[$it['estado']] ?? 0) + 1;
    }

    return [
        'stats' => $stats,
        'byMonth' => $byMonth,
        'bySedeDescansos' => $bySedeDesc,
        'bySedeCitas' => $bySedeCita,
        'byEstado' => $byEstado,
    ];
}

function grooflow_dm_transition(PDO $pdo, int $id, array $body, array $ctx): array
{
    grooflow_dm_ensure_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM grooflow_dm_solicitudes WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Solicitud no encontrada');
    }
    $action = (string) ($body['accion'] ?? '');
    $map = [
        'iniciar' => 'pendiente_revision',
        'observar' => 'observado',
        'subsanar' => 'pendiente_subsanacion',
        'conforme' => 'conforme',
        'planilla' => 'registrado_planilla',
        'cerrar' => 'cerrado',
        'cancelar' => 'cancelado',
    ];
    if (!isset($map[$action])) {
        throw new GrooflowValidation(['accion' => 'Acción no válida.']);
    }
    $next = $map[$action];
    if ($action === 'cancelar' && trim((string) ($body['motivo'] ?? '')) === '') {
        throw new GrooflowValidation(['motivo' => 'Indica el motivo de cancelación.']);
    }
    $user = api_current_user() ?? [];
    $userId = (int) ($user['id'] ?? 0);
    $userName = trim((string) (($user['nombre'] ?? '') . ' ' . ($user['apellido'] ?? '')));
    $pdo->prepare('
        UPDATE grooflow_dm_solicitudes
        SET estado = ?, observacion_publica = COALESCE(?, observacion_publica),
            observacion_interna = COALESCE(?, observacion_interna),
            responsable_id = ?, responsable_nombre = ?, fecha_revision = NOW(),
            fecha_limite_subsanacion = COALESCE(?, fecha_limite_subsanacion),
            motivo_cancelacion = COALESCE(?, motivo_cancelacion),
            plazo_estado = COALESCE(?, plazo_estado),
            plazo_justificacion = COALESCE(?, plazo_justificacion)
        WHERE id = ?
    ')->execute([
        $next,
        trim((string) ($body['observacionPublica'] ?? '')) ?: null,
        trim((string) ($body['observacionInterna'] ?? '')) ?: null,
        $userId ?: null,
        $userName !== '' ? $userName : null,
        trim((string) ($body['fechaLimite'] ?? '')) ?: null,
        $action === 'cancelar' ? trim((string) $body['motivo']) : null,
        trim((string) ($body['plazoEstado'] ?? '')) ?: null,
        trim((string) ($body['plazoJustificacion'] ?? '')) ?: null,
        $id,
    ]);
    if (!empty($body['estadoCitt']) || !empty($body['estadoSubsidio'])) {
        $pdo->prepare('UPDATE grooflow_dm_descansos SET estado_citt = COALESCE(?, estado_citt), estado_subsidio = COALESCE(?, estado_subsidio), fecha_citt = COALESCE(?, fecha_citt) WHERE solicitud_id = ?')
            ->execute([
                trim((string) ($body['estadoCitt'] ?? '')) ?: null,
                trim((string) ($body['estadoSubsidio'] ?? '')) ?: null,
                trim((string) ($body['fechaCitt'] ?? '')) ?: null,
                $id,
            ]);
    }
    if (isset($body['permisoEstado']) || isset($body['minutosPermiso'])) {
        $pdo->prepare('UPDATE grooflow_dm_citas SET permiso_estado = COALESCE(?, permiso_estado), minutos_permiso = COALESCE(?, minutos_permiso), resultado_atencion = COALESCE(?, resultado_atencion), fecha_constancia = COALESCE(?, fecha_constancia) WHERE solicitud_id = ?')
            ->execute([
                trim((string) ($body['permisoEstado'] ?? '')) ?: null,
                isset($body['minutosPermiso']) ? (int) $body['minutosPermiso'] : null,
                trim((string) ($body['resultado'] ?? '')) ?: null,
                trim((string) ($body['fechaConstancia'] ?? '')) ?: null,
                $id,
            ]);
    }
    grooflow_dm_history($pdo, $id, $action, $row['estado'], $next, trim((string) ($body['observacionInterna'] ?? $body['motivo'] ?? '')) ?: null, $userId ?: null, $userName ?: null);
    grooflow_audit_safe($pdo, 'descansos.' . $action, 'dm_solicitud', $id, ['estado' => $next]);
    $fresh = $pdo->prepare('SELECT * FROM grooflow_dm_solicitudes WHERE id = ?');
    $fresh->execute([$id]);

    return grooflow_dm_row_to_app($pdo, $fresh->fetch(PDO::FETCH_ASSOC) ?: $row, true);
}

function grooflow_dm_review_doc(PDO $pdo, int $docId, array $body): array
{
    $estado = (string) ($body['estado'] ?? '');
    $allowed = ['conforme', 'ilegible', 'incompleto', 'requiere_aclaracion', 'no_corresponde', 'pendiente'];
    if (!in_array($estado, $allowed, true)) {
        throw new GrooflowValidation(['estado' => 'Estado de documento no válido.']);
    }
    $pdo->prepare('UPDATE grooflow_dm_documentos SET estado_revision = ?, observacion = ? WHERE id = ?')
        ->execute([$estado, trim((string) ($body['observacion'] ?? '')) ?: null, $docId]);
    $stmt = $pdo->prepare('SELECT solicitud_id FROM grooflow_dm_documentos WHERE id = ?');
    $stmt->execute([$docId]);
    $solId = (int) $stmt->fetchColumn();
    grooflow_dm_history($pdo, $solId, 'documento', null, null, 'Documento ' . $docId . ': ' . $estado, (int) ((api_current_user()['id'] ?? 0)), null);

    return ['ok' => true];
}

function grooflow_dm_incapacidades(PDO $pdo, array $q): array
{
    grooflow_dm_ensure_schema($pdo);
    $year = (int) ($q['year'] ?? date('Y'));
    $stmt = $pdo->query("
        SELECT DISTINCT s.colaborador_buk_id, s.colaborador_nombre, s.dni, s.sede
        FROM grooflow_dm_solicitudes s
        WHERE s.tipo = 'descanso' AND s.estado <> 'cancelado'
        ORDER BY s.colaborador_nombre
    ");
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $snap = grooflow_dm_incapacity_snapshot($pdo, (int) $row['colaborador_buk_id'], $year);
        $pendingCitt = $pdo->prepare("
            SELECT COUNT(*) FROM grooflow_dm_solicitudes s
            JOIN grooflow_dm_descansos d ON d.solicitud_id = s.id
            WHERE s.colaborador_buk_id = ? AND d.origen = 'particular' AND d.estado_citt IN ('pendiente','por_canjear')
              AND s.estado <> 'cancelado'
        ");
        $pendingCitt->execute([(int) $row['colaborador_buk_id']]);
        $out[] = [
            'bukId' => (int) $row['colaborador_buk_id'],
            'colaborador' => $row['colaborador_nombre'],
            'dni' => $row['dni'],
            'sede' => $row['sede'],
            'year' => $year,
            'diasAcumulados' => $snap['diasAcumulados'],
            'diasEmpleador' => $snap['diasEmpleador'],
            'diasDesdeDia21' => $snap['diasDesdeDia21'],
            'alertas' => $snap['alertas'],
            'cittPendiente' => (int) $pendingCitt->fetchColumn(),
        ];
    }

    return $out;
}

function grooflow_dm_dispatch(PDO $pdo, string $path, string $method): bool
{
    if ($path !== '/descansos' && !str_starts_with($path, '/descansos/')) {
        return false;
    }
    grooflow_dm_ensure_schema($pdo);
    grooflow_dm_require($pdo, $method === 'GET' ? 'ver' : 'editar');

    if ($path === '/descansos/dashboard' && $method === 'GET') {
        api_json_response(['ok' => true] + grooflow_dm_dashboard($pdo, $_GET));

        return true;
    }
    if ($path === '/descansos' && $method === 'GET') {
        api_json_response(['ok' => true, 'items' => grooflow_dm_list($pdo, $_GET)]);

        return true;
    }
    if ($path === '/descansos/incapacidades' && $method === 'GET') {
        api_json_response(['ok' => true, 'items' => grooflow_dm_incapacidades($pdo, $_GET)]);

        return true;
    }
    if ($path === '/descansos/config' && $method === 'GET') {
        api_json_response(['ok' => true, 'config' => grooflow_dm_config($pdo)]);

        return true;
    }
    if ($path === '/descansos/config' && $method === 'PUT') {
        grooflow_dm_require($pdo, 'editar');
        $body = api_request_json();
        $pdo->prepare('UPDATE grooflow_dm_config SET plazo_horas = ?, max_file_bytes = ?, employer_cap = ?, alert_thresholds = ?, notify_emails = ?, public_base_url = ? WHERE id = 1')
            ->execute([
                max(1, (int) ($body['plazoHoras'] ?? 48)),
                max(100000, (int) ($body['maxFileBytes'] ?? 5242880)),
                max(1, (int) ($body['employerCap'] ?? 20)),
                json_encode($body['alertThresholds'] ?? [10, 15, 18, 20, 21]),
                trim((string) ($body['notifyEmails'] ?? '')),
                trim((string) ($body['publicBaseUrl'] ?? '')),
            ]);
        api_json_response(['ok' => true, 'config' => grooflow_dm_config($pdo)]);

        return true;
    }
    if (preg_match('#^/descansos/(\d+)$#', $path, $m) && $method === 'GET') {
        $stmt = $pdo->prepare('SELECT * FROM grooflow_dm_solicitudes WHERE id = ?');
        $stmt->execute([(int) $m[1]]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Solicitud no encontrada');
        }
        if ($row['estado'] === 'recibido') {
            $pdo->prepare("UPDATE grooflow_dm_solicitudes SET estado = 'pendiente_revision' WHERE id = ?")->execute([(int) $row['id']]);
            grooflow_dm_history($pdo, (int) $row['id'], 'iniciar', 'recibido', 'pendiente_revision', 'Revisión iniciada al abrir la solicitud', (int) ((api_current_user()['id'] ?? 0)), null);
            $row['estado'] = 'pendiente_revision';
        }
        api_json_response(['ok' => true, 'item' => grooflow_dm_row_to_app($pdo, $row, true)]);

        return true;
    }
    if (preg_match('#^/descansos/(\d+)/accion$#', $path, $m) && $method === 'POST') {
        api_json_response(['ok' => true, 'item' => grooflow_dm_transition($pdo, (int) $m[1], api_request_json(), grooflow_access_context($pdo))]);

        return true;
    }
    if (preg_match('#^/descansos/documentos/(\d+)$#', $path, $m) && $method === 'POST') {
        grooflow_dm_review_doc($pdo, (int) $m[1], api_request_json());
        api_json_response(['ok' => true]);

        return true;
    }
    if (preg_match('#^/descansos/documentos/(\d+)/archivo$#', $path, $m) && $method === 'GET') {
        $stmt = $pdo->prepare('SELECT mime, data, nombre_original FROM grooflow_dm_documentos WHERE id = ?');
        $stmt->execute([(int) $m[1]]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            throw new RuntimeException('Documento no encontrado');
        }
        $bin = grooflow_blob_load($doc['data']);
        grooflow_audit_safe($pdo, 'descansos.download', 'dm_documento', (int) $m[1], []);
        api_json_response([
            'ok' => true,
            'name' => $doc['nombre_original'],
            'mime' => $doc['mime'],
            'dataUrl' => 'data:' . $doc['mime'] . ';base64,' . base64_encode($bin),
        ]);

        return true;
    }

    return false;
}

function grooflow_dm_public_dispatch(PDO $pdo, string $path, string $method): bool
{
    if (!str_starts_with($path, '/public/descansos')) {
        return false;
    }
    grooflow_dm_ensure_schema($pdo);
    $body = $method === 'GET' ? $_GET : api_request_json();
    if ($path === '/public/descansos/identificar' && $method === 'POST') {
        api_json_response(grooflow_dm_public_identificar($pdo, $body));

        return true;
    }
    if ($path === '/public/descansos/verificar' && $method === 'POST') {
        $res = grooflow_dm_public_verificar($pdo, $body);
        api_json_response($res, !empty($res['ok']) ? 200 : 403);

        return true;
    }
    if ($path === '/public/descansos/solicitudes' && $method === 'POST') {
        api_json_response(grooflow_dm_public_create($pdo, $body));

        return true;
    }
    if ($path === '/public/descansos/seguimiento' && $method === 'POST') {
        $res = grooflow_dm_public_track($pdo, $body);
        api_json_response($res, !empty($res['ok']) ? 200 : 403);

        return true;
    }
    if ($path === '/public/descansos/subsanar' && $method === 'POST') {
        api_json_response(grooflow_dm_public_subsanar($pdo, $body));

        return true;
    }

    return false;
}
