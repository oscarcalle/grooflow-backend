<?php
/**
 * Plan de cierre (puntos 1, 10 y 11): rutas con deploy atómico y firma S3 (R2/B2).
 * Ejecutar: php tests/grooflow_cierre_infra_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/grooflow_paths.php';
require_once __DIR__ . '/../lib/grooflow_s3.php';
require_once __DIR__ . '/../lib/grooflow_blob_store.php';

$ok = 0;
$fail = 0;
function check(string $name, bool $cond): void
{
    global $ok, $fail;
    $cond ? $ok++ : $fail++;
    echo ($cond ? '[OK] ' : '[FALLO] ') . $name . "\n";
}

$ph = '/home/u1/domains/x.com/public_html';
check('layout clásico', grooflow_public_html_from($ph . '/grooflow-backend') === $ph);
check('release atómica', grooflow_public_html_from($ph . '/.grooflow-releases/20261201-180000/grooflow-backend') === $ph);
check('desarrollo local', grooflow_public_html_from('/home/dev/cron/grooflow-backend') === '/home/dev/cron');

// Vector oficial AWS SigV4 (S3 GET Object con Range).
$cfg = ['region' => 'us-east-1', 'accessKey' => 'AKIAIOSFODNN7EXAMPLE', 'secretKey' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'];
$h = grooflow_s3_sign_uri($cfg, 'GET', 'examplebucket.s3.amazonaws.com', '/test.txt', hash('sha256', ''), ['range' => 'bytes=0-9'], new DateTimeImmutable('2013-05-24T00:00:00Z'));
check('firma SigV4 = vector AWS', str_ends_with($h['authorization'], 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'));

$r2 = ['endpoint' => 'https://acc.r2.cloudflarestorage.com', 'bucket' => 'grooflow', 'accessKey' => 'k', 'secretKey' => 's', 'region' => 'auto'];
$signed = grooflow_s3_sign($r2, 'PUT', 'adjuntos/extornos/12/boleta 1.pdf', hash('sha256', 'x'));
check('URL path-style con clave codificada', $signed['url'] === 'https://acc.r2.cloudflarestorage.com/grooflow/adjuntos/extornos/12/boleta%201.pdf');

// Almacén de adjuntos sin bucket configurado: se comporta como antes (bytes en MySQL).
$pdf = "%PDF-1.7\n...";
check('sin S3 guarda los bytes tal cual', grooflow_s3_enabled() === false && grooflow_blob_store('extornos/1', $pdf, 'application/pdf') === $pdf);
check('bytes antiguos se leen igual', grooflow_blob_load($pdf) === $pdf);
check('PDF/PNG/JPEG reales no parecen referencia', !grooflow_blob_is_ref($pdf) && !grooflow_blob_is_ref("\x89PNG") && !grooflow_blob_is_ref("\xFF\xD8\xFF"));
$ref = GROOFLOW_BLOB_REF_PREFIX . 'adjuntos/extornos/1/x.pdf';
check('referencia detectada', grooflow_blob_ref_key($ref) === 'adjuntos/extornos/1/x.pdf');
$threw = false;
try {
    grooflow_blob_load($ref);
} catch (RuntimeException) {
    $threw = true;
}
check('referencia sin S3 configurado falla claro (no devuelve basura)', $threw);

echo "\nResultado: {$ok} ok, {$fail} fallos\n";
exit($fail > 0 ? 1 : 0);
