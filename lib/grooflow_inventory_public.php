<?php

declare(strict_types=1);

require_once __DIR__ . '/grooflow_kv.php';

/**
 * Ficha pública de equipo de inventario (escaneo QR, sin autenticación).
 * Solo expone campos no sensibles para la página /e/{código}.
 */

function grooflow_inventory_status_label(string $status): string
{
    return match (strtolower(trim($status))) {
        'active' => 'Activo',
        'maintenance' => 'En Mantenimiento',
        'critical' => 'Crítico',
        'inactive' => 'Inactivo',
        default => $status !== '' ? $status : '—',
    };
}

function grooflow_inventory_default_category_labels(): array
{
    return [
        'imagen' => 'Imagen',
        'anestesia' => 'Anestesia',
        'laboratorio' => 'Laboratorio',
        'monitoreo' => 'Monitoreo',
        'cirugia' => 'Cirugía',
        'consultorio' => 'Consultorio',
        'operativo' => 'Operativo',
        'otros' => 'Otros',
    ];
}

function grooflow_inventory_category_label(array $dataset, string $categoryId): string
{
    $id = strtolower(trim($categoryId));
    $config = $dataset['categoryConfig'] ?? null;
    if (is_array($config)) {
        foreach ($config as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowId = strtolower(trim((string) ($row['id'] ?? '')));
            if ($rowId === $id) {
                $label = trim((string) ($row['label'] ?? ''));
                if ($label !== '') {
                    return $label;
                }
            }
        }
    }
    $defaults = grooflow_inventory_default_category_labels();

    return $defaults[$id] ?? ($categoryId !== '' ? $categoryId : '—');
}

function grooflow_inventory_format_location(array $eq): string
{
    $parts = [];
    $sede = trim((string) ($eq['sede'] ?? ''));
    if ($sede !== '') {
        $parts[] = $sede;
    }
    $floor = trim((string) ($eq['floor'] ?? ''));
    if ($floor !== '') {
        $parts[] = 'Piso ' . $floor;
    }
    $room = trim((string) ($eq['room'] ?? ''));
    if ($room !== '') {
        $parts[] = 'Ambiente ' . $room;
    }
    $detail = trim((string) ($eq['locationDetail'] ?? ''));
    if ($detail !== '') {
        $parts[] = $detail;
    }

    return $parts !== [] ? implode(' · ', $parts) : '—';
}

/**
 * @return array{ok:bool,equipment?:array,error?:string}
 */
function grooflow_inventory_public_equipment(PDO $pdo, string $code, ?string $printedAt = null): array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return ['ok' => false, 'error' => 'Código requerido'];
    }

    $dataset = grooflow_kv_get($pdo, 'data:inventory');
    if (!is_array($dataset)) {
        return ['ok' => false, 'error' => 'Inventario no disponible'];
    }
    $list = $dataset['equipment'] ?? [];
    if (!is_array($list)) {
        return ['ok' => false, 'error' => 'Equipo no encontrado'];
    }

    $found = null;
    foreach ($list as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowCode = strtoupper(trim((string) ($row['code'] ?? '')));
        if ($rowCode === $code) {
            $found = $row;
            break;
        }
    }
    if ($found === null) {
        return ['ok' => false, 'error' => 'Equipo no encontrado'];
    }

    $sys = grooflow_kv_get($pdo, 'settings:system');
    $company = 'GrooFlow';
    if (is_array($sys)) {
        $bn = trim((string) ($sys['businessName'] ?? ''));
        if ($bn !== '') {
            $company = $bn;
        }
    }

    $printed = null;
    if (is_string($printedAt) && preg_match('/^\d{4}-\d{2}-\d{2}/', $printedAt)) {
        $printed = substr($printedAt, 0, 10);
    } elseif (!empty($found['lastLabelPrintedAt'])) {
        $raw = (string) $found['lastLabelPrintedAt'];
        $printed = preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) ? substr($raw, 0, 10) : $raw;
    }

    $activated = null;
    if (!empty($found['createdAt'])) {
        $activated = (string) $found['createdAt'];
    }

    $purchase = null;
    if (!empty($found['purchaseDate'])) {
        $purchase = (string) $found['purchaseDate'];
    }

    $registeredBy = trim((string) ($found['createdByName'] ?? ''));
    $isConsignment = !empty($found['isConsignment']);

    return [
        'ok' => true,
        'equipment' => [
            'code' => strtoupper(trim((string) ($found['code'] ?? $code))),
            'name' => trim((string) ($found['name'] ?? '')) ?: '—',
            'sede' => trim((string) ($found['sede'] ?? '')) ?: '—',
            'activatedAt' => $activated,
            'purchaseDate' => $purchase,
            'companyName' => $company,
            'registeredBy' => $registeredBy !== '' ? $registeredBy : null,
            'labelPrintedAt' => $printed,
            'category' => grooflow_inventory_category_label($dataset, (string) ($found['category'] ?? '')),
            'status' => grooflow_inventory_status_label((string) ($found['status'] ?? '')),
            'ownership' => $isConsignment ? 'Consignación' : 'Propio',
            'location' => grooflow_inventory_format_location($found),
            'brand' => trim((string) ($found['brand'] ?? '')) ?: null,
            'model' => trim((string) ($found['model'] ?? '')) ?: null,
        ],
    ];
}
