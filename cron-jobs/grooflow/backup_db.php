#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Respaldo automático de la base de datos MySQL de GrooFlow (regla 3-2-1).
 *
 * Uso en cron de Hostinger (diario 02:30 AM):
 *   30 2 * * * /usr/bin/php /home/<user>/domains/<domain>/public_html/grooflow-backend/cron-jobs/grooflow/backup_db.php
 *
 * Características:
 * - Solo CLI (responde 404 por HTTP).
 * - Guarda archivos .sql.gz FUERA de public_html (../grooflow-backups/) con permisos 0600.
 * - Usa `mysqldump` cuando shell_exec/exec están habilitados; en hosting compartido
 *   sin exec (como Hostinger), genera un dump `.sql.gz` completo vía PDO en streaming
 *   sobre todas las tablas `grooflow_*` (restaurable directo en MySQL / phpMyAdmin).
 * - Retención automática: 7 diarios + 4 semanales (domingos).
 * - Copia offsite (regla 3-2-1) a Cloudflare R2 / Backblaze B2 / S3 sin exec: subida nativa
 *   con cURL + SigV4 si están configuradas las credenciales GROOFLOW_S3_* (ver lib/grooflow_s3.php;
 *   recomendado: archivo ../grooflow-s3.env fuera de public_html). Prefijo en el bucket:
 *   GROOFLOW_BACKUP_S3_PREFIX (default "db-backups/"). La retención 7d/4s se aplica también allí.
 * - Alternativa: GROOFLOW_BACKUP_RCLONE_REMOTE (ej. "r2:grooflow-backups") si hay exec + rclone.
 * - Registra el resultado en grooflow_kv ('system:lastBackup').
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/lib/grooflow_paths.php';
// public_html (también si grooflow-backend es un symlink a una release atómica).
$root = grooflow_public_html();
if (!is_file($root . '/config.php')) {
    $root = dirname($root);
}
require_once $root . '/config.php';
require_once dirname(__DIR__, 2) . '/lib/grooflow_schema.php';
require_once dirname(__DIR__, 2) . '/lib/grooflow_kv.php';
require_once dirname(__DIR__, 2) . '/lib/grooflow_s3.php';

$backupDir = dirname($root) . '/grooflow-backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true)) {
    fwrite(STDERR, "No se pudo crear el directorio de respaldos: {$backupDir}\n");
    exit(1);
}
@chmod($backupDir, 0700);

$dbHost = defined('DB_HOST') ? (string) DB_HOST : (string) (getenv('DB_HOST') ?: '127.0.0.1');
$dbName = defined('DB_NAME') ? (string) DB_NAME : (string) (getenv('DB_NAME') ?: '');
$dbUser = defined('DB_USER') ? (string) DB_USER : (string) (getenv('DB_USER') ?: '');
$dbPass = defined('DB_PASS') ? (string) DB_PASS : (string) (getenv('DB_PASS') ?: '');

if ($dbName === '' && isset($pdo) && $pdo instanceof PDO) {
    $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: '');
}

$stamp = gmdate('Ymd_His');
$isWeekly = gmdate('w') === '0'; // Domingo
$prefix = $isWeekly ? 'weekly_' : 'daily_';
$safeDb = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $dbName !== '' ? $dbName : 'grooflow') ?: 'grooflow';
$outFile = $backupDir . '/' . $prefix . $safeDb . '_' . $stamp . '.sql.gz';

$canExec = function_exists('shell_exec') && function_exists('exec');
$mysqldump = $canExec ? trim((string) @shell_exec('command -v mysqldump 2>/dev/null')) : '';
$ok = false;
$method = 'mysqldump';
$errorMsg = '';
$tablesBackedUp = 0;

if ($canExec && $mysqldump !== '' && $dbName !== '' && $dbUser !== '') {
    $tmpCnf = tempnam(sys_get_temp_dir(), 'gf_my_');
    if ($tmpCnf !== false) {
        @chmod($tmpCnf, 0600);
        $cnfContent = "[client]\n"
            . "host=" . $dbHost . "\n"
            . "user=" . $dbUser . "\n"
            . "password=" . $dbPass . "\n";
        file_put_contents($tmpCnf, $cnfContent);
        $cmd = sprintf(
            '%s --defaults-extra-file=%s --single-transaction --quick --routines --triggers --hex-blob %s | gzip -6 > %s',
            escapeshellcmd($mysqldump),
            escapeshellarg($tmpCnf),
            escapeshellarg($dbName),
            escapeshellarg($outFile)
        );
        $exitCode = 1;
        $output = [];
        @exec($cmd . ' 2>&1', $output, $exitCode);
        @unlink($tmpCnf);
        if ($exitCode === 0 && is_file($outFile) && filesize($outFile) > 512) {
            @chmod($outFile, 0600);
            $ok = true;
        } else {
            @unlink($outFile);
            $errorMsg = 'mysqldump falló (exit ' . $exitCode . '): ' . implode(' ', $output);
        }
    }
}

// Dump SQL completo vía PDO en streaming comprimido (.sql.gz) — funciona sin shell_exec/exec.
if (!$ok && isset($pdo) && $pdo instanceof PDO) {
    $method = 'php_pdo_sql';
    $gz = @gzopen($outFile, 'wb6');
    if ($gz === false) {
        $errorMsg = 'No se pudo abrir archivo gzip para escritura: ' . $outFile;
    } else {
        try {
            $header = "-- GrooFlow PDO SQL Backup\n"
                . "-- Generated: " . gmdate('c') . "\n"
                . "-- Database: " . $dbName . "\n"
                . "SET NAMES utf8mb4;\n"
                . "SET FOREIGN_KEY_CHECKS=0;\n\n";
            gzwrite($gz, $header);

            $tablesStmt = $pdo->query("SHOW TABLES LIKE 'grooflow\_%'");
            $tables = $tablesStmt ? $tablesStmt->fetchAll(PDO::FETCH_COLUMN) : [];
            // Incluir tablas auxiliares de menu si existen en la misma BD
            $extraTables = ['menu', 'menu_permisos', 'usuarios'];
            foreach ($extraTables as $et) {
                $chk = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($et));
                if ($chk && $chk->fetchColumn()) {
                    $tables[] = $et;
                }
            }
            $tables = array_values(array_unique(array_map('strval', $tables)));

            // Omitir tokens efímeros de sesión por seguridad
            $skipDataTables = ['grooflow_tokens' => true];

            foreach ($tables as $table) {
                $qTable = '`' . str_replace('`', '``', $table) . '`';
                $createRow = $pdo->query('SHOW CREATE TABLE ' . $qTable)->fetch(PDO::FETCH_NUM);
                if (!is_array($createRow) || !isset($createRow[1])) {
                    continue;
                }
                gzwrite($gz, "-- Table: {$table}\n");
                gzwrite($gz, "DROP TABLE IF EXISTS {$qTable};\n");
                gzwrite($gz, (string) $createRow[1] . ";\n\n");
                $tablesBackedUp++;

                if (isset($skipDataTables[$table])) {
                    continue;
                }

                $stmt = $pdo->query('SELECT * FROM ' . $qTable);
                if (!$stmt) {
                    continue;
                }
                $colsQuoted = null;
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    if ($colsQuoted === null) {
                        $colsQuoted = implode(
                            ', ',
                            array_map(
                                static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`',
                                array_keys($row)
                            )
                        );
                    }
                    $vals = [];
                    foreach ($row as $v) {
                        if ($v === null) {
                            $vals[] = 'NULL';
                        } elseif (is_int($v) || is_float($v)) {
                            $vals[] = (string) $v;
                        } else {
                            $vals[] = $pdo->quote((string) $v);
                        }
                    }
                    gzwrite($gz, "INSERT INTO {$qTable} ({$colsQuoted}) VALUES (" . implode(', ', $vals) . ");\n");
                }
                gzwrite($gz, "\n");
            }

            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            gzclose($gz);
            @chmod($outFile, 0600);
            $ok = is_file($outFile) && filesize($outFile) > 256;
            if ($ok) {
                $errorMsg = '';
            }
        } catch (Throwable $e) {
            @gzclose($gz);
            @unlink($outFile);
            $errorMsg = $e->getMessage();
        }
    }
}

$sizeBytes = $ok && is_file($outFile) ? (int) filesize($outFile) : 0;

// Copia offsite: S3 nativo (R2/B2) si está configurado; si no, rclone cuando hay exec.
$offsiteOk = null;
$offsiteMethod = null;
$offsiteError = null;
$s3Prefix = trim((string) (getenv('GROOFLOW_BACKUP_S3_PREFIX') ?: 'db-backups/'));
if ($s3Prefix !== '' && !str_ends_with($s3Prefix, '/')) {
    $s3Prefix .= '/';
}
if ($ok && grooflow_s3_enabled()) {
    $offsiteMethod = 's3';
    try {
        grooflow_s3_put_file($s3Prefix . basename($outFile), $outFile, 'application/gzip');
        $offsiteOk = true;
    } catch (Throwable $e) {
        $offsiteOk = false;
        $offsiteError = $e->getMessage();
    }
}
$rcloneRemote = trim((string) (getenv('GROOFLOW_BACKUP_RCLONE_REMOTE') ?: ''));
if ($ok && $offsiteOk === null && $canExec && $rcloneRemote !== '') {
    $offsiteMethod = 'rclone';
    $rclone = trim((string) @shell_exec('command -v rclone 2>/dev/null'));
    if ($rclone !== '') {
        $rcExit = 1;
        @exec(
            sprintf('%s copy %s %s 2>&1', escapeshellcmd($rclone), escapeshellarg($outFile), escapeshellarg($rcloneRemote)),
            $rcOut,
            $rcExit
        );
        $offsiteOk = ($rcExit === 0);
    }
}

// Retención: conservar últimos 7 daily_* y últimos 4 weekly_* (local y, si aplica, en el bucket).
$prune = static function (string $pattern, int $keep) use ($offsiteMethod, $s3Prefix): void {
    $files = glob($pattern) ?: [];
    rsort($files);
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
        if ($offsiteMethod === 's3') {
            try {
                grooflow_s3_delete($s3Prefix . basename($old));
            } catch (Throwable $e) {
                error_log('[grooflow backup] offsite prune: ' . $e->getMessage());
            }
        }
    }
};
$prune($backupDir . '/daily_*', 7);
$prune($backupDir . '/weekly_*', 4);

$summary = [
    'ok' => $ok,
    'timestamp' => gmdate('c'),
    'method' => $method,
    'tables' => $tablesBackedUp,
    'file' => $ok ? basename($outFile) : null,
    'sizeBytes' => $sizeBytes,
    'offsiteOk' => $offsiteOk,
    'offsiteMethod' => $offsiteMethod,
    'offsiteError' => $offsiteError,
    'error' => $errorMsg !== '' ? $errorMsg : null,
];

if (isset($pdo) && $pdo instanceof PDO) {
    try {
        grooflow_kv_set($pdo, 'system:lastBackup', $summary);
    } catch (Throwable $e) {
        error_log('[grooflow backup] kv meta error: ' . $e->getMessage());
    }
}

fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_UNICODE) . PHP_EOL);
exit($ok ? 0 : 1);
