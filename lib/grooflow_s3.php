<?php

declare(strict_types=1);

/**
 * Cliente mínimo S3-compatible (Cloudflare R2, Backblaze B2, AWS S3) con firma SigV4.
 * Solo usa la extensión cURL: no requiere exec/shell (hosting compartido).
 *
 * Configuración (primera fuente que exista):
 *   1. Variables de entorno  GROOFLOW_S3_ENDPOINT, GROOFLOW_S3_BUCKET, GROOFLOW_S3_ACCESS_KEY,
 *                            GROOFLOW_S3_SECRET_KEY, GROOFLOW_S3_REGION (R2: "auto")
 *   2. Constantes PHP homónimas (p. ej. en config.php)
 *   3. Archivo FUERA de public_html: ../grooflow-s3.env (formato CLAVE=valor)
 *
 * Endpoints de ejemplo:
 *   R2: https://<account_id>.r2.cloudflarestorage.com      región "auto"
 *   B2: https://s3.<region>.backblazeb2.com                región "<region>" (ej. us-west-004)
 */

require_once __DIR__ . '/grooflow_paths.php';

/** @return array{endpoint:string,bucket:string,accessKey:string,secretKey:string,region:string}|null */
function grooflow_s3_config(): ?array
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }
    $file = [];
    $envFile = dirname(grooflow_public_html()) . '/grooflow-s3.env';
    if (is_file($envFile) && is_readable($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            $file[$k] = trim($v, "\"'");
        }
    }
    $get = static function (string $name) use ($file): string {
        $env = getenv($name);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        if (defined($name)) {
            return (string) constant($name);
        }

        return (string) ($file[$name] ?? '');
    };
    $cfg = [
        'endpoint' => rtrim($get('GROOFLOW_S3_ENDPOINT'), '/'),
        'bucket' => $get('GROOFLOW_S3_BUCKET'),
        'accessKey' => $get('GROOFLOW_S3_ACCESS_KEY'),
        'secretKey' => $get('GROOFLOW_S3_SECRET_KEY'),
        'region' => $get('GROOFLOW_S3_REGION') ?: 'auto',
    ];
    foreach (['endpoint', 'bucket', 'accessKey', 'secretKey'] as $required) {
        if ($cfg[$required] === '') {
            return $cached = null;
        }
    }

    return $cached = $cfg;
}

function grooflow_s3_enabled(): bool
{
    return function_exists('curl_init') && grooflow_s3_config() !== null;
}

/** Codifica la clave del objeto por segmentos (SigV4 exige / sin codificar). */
function grooflow_s3_encode_key(string $key): string
{
    return implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
}

/**
 * Cabeceras firmadas SigV4 (lógica pura, testeable con vectores fijos).
 *
 * @param array<string,string> $extraHeaders cabeceras adicionales a firmar (en minúsculas)
 * @return array{url:string, headers:array<string,string>}
 */
function grooflow_s3_sign(
    array $cfg,
    string $method,
    string $key,
    string $payloadHash,
    array $extraHeaders = [],
    ?DateTimeImmutable $now = null
): array {
    $parts = parse_url($cfg['endpoint']);
    $host = (string) ($parts['host'] ?? '');
    if (isset($parts['port'])) {
        $host .= ':' . $parts['port'];
    }
    $basePath = rtrim((string) ($parts['path'] ?? ''), '/');
    // Path-style: /<bucket>/<key> (R2 y B2 lo soportan).
    $canonicalUri = $basePath . '/' . rawurlencode($cfg['bucket']) . '/' . grooflow_s3_encode_key($key);

    $headers = grooflow_s3_sign_uri($cfg, $method, $host, $canonicalUri, $payloadHash, $extraHeaders, $now);
    $scheme = (string) ($parts['scheme'] ?? 'https');

    return ['url' => "{$scheme}://{$host}{$canonicalUri}", 'headers' => $headers];
}

/**
 * Firma SigV4 de una petición ya resuelta (host + URI canónica). Devuelve las cabeceras
 * a enviar, incluida authorization.
 *
 * @param array<string,string> $extraHeaders
 * @return array<string,string>
 */
function grooflow_s3_sign_uri(
    array $cfg,
    string $method,
    string $host,
    string $canonicalUri,
    string $payloadHash,
    array $extraHeaders = [],
    ?DateTimeImmutable $now = null
): array {
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $amzDate = $now->format('Ymd\THis\Z');
    $date = $now->format('Ymd');
    $headers = array_change_key_case($extraHeaders, CASE_LOWER) + [
        'host' => $host,
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date' => $amzDate,
    ];
    ksort($headers);
    $canonicalHeaders = '';
    foreach ($headers as $k => $v) {
        $canonicalHeaders .= $k . ':' . trim((string) $v) . "\n";
    }
    $signedHeaders = implode(';', array_keys($headers));
    $canonicalRequest = implode("\n", [$method, $canonicalUri, '', $canonicalHeaders, $signedHeaders, $payloadHash]);
    $scope = "{$date}/{$cfg['region']}/s3/aws4_request";
    $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

    $kDate = hash_hmac('sha256', $date, 'AWS4' . $cfg['secretKey'], true);
    $kRegion = hash_hmac('sha256', $cfg['region'], $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $headers['authorization'] = "AWS4-HMAC-SHA256 Credential={$cfg['accessKey']}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

    return $headers;
}

/**
 * @param array<string,string> $extraHeaders
 * @return array{status:int, body:string}
 */
function grooflow_s3_request(string $method, string $key, ?string $body = null, ?string $filePath = null, array $extraHeaders = []): array
{
    $cfg = grooflow_s3_config();
    if ($cfg === null || !function_exists('curl_init')) {
        throw new RuntimeException('Object storage no configurado (GROOFLOW_S3_*)');
    }
    $payloadHash = $filePath !== null
        ? (string) hash_file('sha256', $filePath)
        : hash('sha256', $body ?? '');
    $signed = grooflow_s3_sign($cfg, $method, $key, $payloadHash, $extraHeaders);

    $ch = curl_init($signed['url']);
    $headerLines = [];
    foreach ($signed['headers'] as $k => $v) {
        if ($k !== 'host') {
            $headerLines[] = $k . ': ' . $v;
        }
    }
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_CONNECTTIMEOUT => 15,
    ];
    $fh = null;
    if ($filePath !== null) {
        $fh = fopen($filePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('No se pudo leer ' . $filePath);
        }
        $opts[CURLOPT_UPLOAD] = true;
        $opts[CURLOPT_INFILE] = $fh;
        $opts[CURLOPT_INFILESIZE] = (int) filesize($filePath);
    } elseif ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
        $headerLines[] = 'content-length: ' . strlen($body);
    }
    $opts[CURLOPT_HTTPHEADER] = $headerLines;
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($fh) {
        fclose($fh);
    }
    if ($resp === false) {
        throw new RuntimeException('Object storage: ' . ($err ?: 'error de red'));
    }

    return ['status' => $status, 'body' => (string) $resp];
}

function grooflow_s3_put_file(string $key, string $filePath, string $contentType = 'application/octet-stream'): void
{
    $r = grooflow_s3_request('PUT', $key, null, $filePath, ['content-type' => $contentType]);
    if ($r['status'] < 200 || $r['status'] >= 300) {
        throw new RuntimeException("Object storage PUT {$key}: HTTP {$r['status']}");
    }
}

function grooflow_s3_put_bytes(string $key, string $bytes, string $contentType = 'application/octet-stream'): void
{
    $r = grooflow_s3_request('PUT', $key, $bytes, null, ['content-type' => $contentType]);
    if ($r['status'] < 200 || $r['status'] >= 300) {
        throw new RuntimeException("Object storage PUT {$key}: HTTP {$r['status']}");
    }
}

function grooflow_s3_get_bytes(string $key): string
{
    $r = grooflow_s3_request('GET', $key);
    if ($r['status'] !== 200) {
        throw new RuntimeException("Object storage GET {$key}: HTTP {$r['status']}");
    }

    return $r['body'];
}

function grooflow_s3_delete(string $key): void
{
    $r = grooflow_s3_request('DELETE', $key);
    if ($r['status'] !== 204 && $r['status'] !== 200 && $r['status'] !== 404) {
        throw new RuntimeException("Object storage DELETE {$key}: HTTP {$r['status']}");
    }
}
