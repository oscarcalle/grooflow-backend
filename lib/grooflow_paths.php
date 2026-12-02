<?php

declare(strict_types=1);

/**
 * Raíz del sitio (public_html), donde viven config.php, backend/ del panel y
 * .grooflow-canonical-backup/.
 *
 * Con deploy atómico, grooflow-backend es un symlink a
 * public_html/.grooflow-releases/<release>/grooflow-backend y PHP resuelve __DIR__
 * al destino real; por eso no basta con dirname(__DIR__, 2).
 *
 * Orden: variable de entorno GROOFLOW_PUBLIC_HTML → corte antes de /.grooflow-releases/
 * → carpeta que contiene grooflow-backend (layout clásico y desarrollo local).
 */
function grooflow_public_html(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $env = getenv('GROOFLOW_PUBLIC_HTML');
    if (is_string($env) && $env !== '' && is_dir($env)) {
        return $root = rtrim($env, '/');
    }

    return $root = grooflow_public_html_from(dirname(__DIR__));
}

/** Lógica pura (testeable): raíz del sitio a partir de la carpeta real del backend. */
function grooflow_public_html_from(string $backendDir): string
{
    $backendDir = rtrim(str_replace('\\', '/', $backendDir), '/');
    $pos = strpos($backendDir, '/.grooflow-releases/');
    if ($pos !== false) {
        return substr($backendDir, 0, $pos);
    }

    return dirname($backendDir);
}
