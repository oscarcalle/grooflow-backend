<?php

declare(strict_types=1);

/**
 * Almacén de adjuntos (Préstamos, Extornos, Caja Chica, Banco de Firmas).
 *
 * - Sin object storage configurado: los bytes siguen en la columna BLOB de MySQL (como antes).
 * - Con GROOFLOW_S3_* configurado (Cloudflare R2 / Backblaze B2): los adjuntos NUEVOS se suben
 *   al bucket y en la columna solo se guarda una referencia corta (prefijo binario + clave).
 *   Así la base de datos y su dump diario dejan de crecer con PDFs y fotos.
 * - La lectura es transparente: los adjuntos antiguos (bytes en MySQL) siguen funcionando.
 */

require_once __DIR__ . '/grooflow_s3.php';

/** Prefijo imposible en un PDF/imagen real (empiezan por %PDF, \x89PNG, \xFF\xD8…). */
const GROOFLOW_BLOB_REF_PREFIX = "\0GFOBJ1\0";

/** Valor a guardar en la columna BLOB: bytes (MySQL) o referencia (object storage). */
function grooflow_blob_store(string $namespace, string $bytes, string $mime): string
{
    if (!grooflow_s3_enabled()) {
        return $bytes;
    }
    $namespace = trim(preg_replace('#[^a-zA-Z0-9/_-]+#', '-', $namespace) ?? 'misc', '/');
    $key = sprintf(
        'adjuntos/%s/%s-%s%s',
        $namespace !== '' ? $namespace : 'misc',
        gmdate('Ymd-His'),
        bin2hex(random_bytes(8)),
        grooflow_blob_extension($mime)
    );
    grooflow_s3_put_bytes($key, $bytes, $mime !== '' ? $mime : 'application/octet-stream');

    return GROOFLOW_BLOB_REF_PREFIX . $key;
}

function grooflow_blob_is_ref(?string $stored): bool
{
    return is_string($stored) && str_starts_with($stored, GROOFLOW_BLOB_REF_PREFIX);
}

/** Clave en el bucket, o null si el valor son bytes en MySQL. */
function grooflow_blob_ref_key(?string $stored): ?string
{
    return grooflow_blob_is_ref($stored) ? substr((string) $stored, strlen(GROOFLOW_BLOB_REF_PREFIX)) : null;
}

/** Bytes reales del adjunto, venga de MySQL o del bucket. */
function grooflow_blob_load(?string $stored): string
{
    $key = grooflow_blob_ref_key($stored);
    if ($key === null) {
        return (string) $stored;
    }

    return grooflow_s3_get_bytes($key);
}

/**
 * Programa el borrado del objeto al terminar la petición, solo si la respuesta fue correcta
 * (si la transacción se revirtió, la fila sigue apuntando al objeto y no debe borrarse).
 */
function grooflow_blob_forget(?string $stored): void
{
    $key = grooflow_blob_ref_key($stored);
    if ($key === null) {
        return;
    }
    static $pending = null;
    if ($pending === null) {
        $pending = [];
        register_shutdown_function(static function () use (&$pending): void {
            $code = http_response_code();
            if (PHP_SAPI !== 'cli' && is_int($code) && $code >= 400) {
                return;
            }
            foreach (array_keys($pending) as $k) {
                try {
                    grooflow_s3_delete($k);
                } catch (Throwable $e) {
                    error_log('[grooflow_blob] no se pudo borrar ' . $k . ': ' . $e->getMessage());
                }
            }
        });
    }
    $pending[$key] = true;
}

function grooflow_blob_extension(string $mime): string
{
    return match (strtolower($mime)) {
        'application/pdf' => '.pdf',
        'image/png' => '.png',
        'image/jpeg', 'image/jpg' => '.jpg',
        'image/webp' => '.webp',
        'image/gif' => '.gif',
        default => '',
    };
}
