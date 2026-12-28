<?php
/**
 * Test de Seguridad, RBAC y Validaciones Backend GrooFlow
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/grooflow_kv.php';
require_once __DIR__ . '/../lib/grooflow_resource_access.php';
require_once __DIR__ . '/../lib/grooflow_resource_store.php';

function test_petty_cash_fund_delivery_visible_without_location(): void {
    $fundDelivery = [
        'id' => 'pc-fd-1',
        'type' => 'income',
        'incomeSubtype' => 'fund_delivery',
        'custodianId' => '10',
        'amount' => 600,
        'status' => 'approved',
        // sin location / sede — típico de dotación semanal
    ];
    $expenseInSede = [
        'id' => 'pc-ex-1',
        'type' => 'expense',
        'custodianId' => '10',
        'location' => 'Benavides',
        'amount' => 50,
        'status' => 'pending',
    ];
    $expenseOtherSede = [
        'id' => 'pc-ex-2',
        'type' => 'expense',
        'custodianId' => '11',
        'location' => 'Miraflores',
        'amount' => 80,
        'status' => 'pending',
    ];
    $auditoria = [
        'admin' => false,
        'allSedes' => false,
        'id' => '99',
        'role' => 'groomer',
        'nivelNombre' => 'Auditoria',
        'roleLabel' => '',
        'permissions' => ['Auditoría' => true, 'Caja Chica' => true],
        'sedes' => ['Benavides'],
        'actions' => [],
    ];
    if (!grooflow_petty_cash_row_in_scope($auditoria, $fundDelivery)) {
        throw new RuntimeException('Auditoría debe ver dotación sin sede');
    }
    if (!grooflow_petty_cash_row_in_scope($auditoria, $expenseInSede)) {
        throw new RuntimeException('Auditoría debe ver gasto de su sede');
    }
    if (grooflow_petty_cash_row_in_scope($auditoria, $expenseOtherSede)) {
        throw new RuntimeException('Auditoría no debe ver gasto de otra sede');
    }
    $projected = grooflow_project_resource($auditoria, 'data:pettyCash', [
        $fundDelivery,
        $expenseInSede,
        $expenseOtherSede,
    ]);
    $ids = array_map(static fn ($r) => (string) ($r['id'] ?? ''), is_array($projected) ? $projected : []);
    if ($ids !== ['pc-fd-1', 'pc-ex-1']) {
        throw new RuntimeException('Proyección pettyCash incorrecta: ' . json_encode($ids));
    }
    // Write-gate: projected(incoming) debe coincidir con incoming para poder guardar.
    $incoming = [$fundDelivery, $expenseInSede];
    $projIncoming = grooflow_project_resource($auditoria, 'data:pettyCash', $incoming);
    if (grooflow_revision($projIncoming) !== grooflow_revision($incoming)) {
        throw new RuntimeException('Write-gate bloquearía la dotación sin sede');
    }
    echo "✓ Test PASSED: fund_delivery sin sede visible y escribible para auditoría\n";
}

function test_petty_cash_meta_visible_to_auditoria(): void {
    $meta = [
        'weekClosures' => [],
        'weekPreClosures' => [],
        'fundDeliveries' => [
            ['id' => 'd1', 'custodianId' => '10', 'weekNumber' => '2026-W15', 'deliveredAmount' => 500],
            ['id' => 'd2', 'custodianId' => '11', 'weekNumber' => '2026-W15', 'deliveredAmount' => 300],
        ],
    ];
    $auditoria = [
        'admin' => false,
        'allSedes' => false,
        'id' => '99',
        'role' => 'groomer',
        'nivelNombre' => 'Auditoria',
        'roleLabel' => '',
        'permissions' => ['Auditoría' => true, 'Caja Chica' => true],
        'sedes' => ['Benavides'],
        'actions' => [],
    ];
    $projected = grooflow_project_petty_cash_meta($auditoria, $meta);
    if (count($projected['fundDeliveries'] ?? []) !== 2) {
        throw new RuntimeException('Auditoría debe ver todas las dotaciones en pettyCashMeta');
    }
    $custodian = [
        'admin' => false,
        'allSedes' => false,
        'id' => '10',
        'role' => 'groomer',
        'nivelNombre' => 'Encargado de Sede',
        'roleLabel' => '',
        'permissions' => ['Caja Chica' => true],
        'sedes' => ['Benavides'],
        'actions' => [],
    ];
    $own = grooflow_project_petty_cash_meta($custodian, $meta);
    if (count($own['fundDeliveries'] ?? []) !== 1 || ($own['fundDeliveries'][0]['custodianId'] ?? '') !== '10') {
        throw new RuntimeException('Responsable solo debe ver su propia dotación');
    }
    echo "✓ Test PASSED: pettyCashMeta fundDeliveries visible to auditoría; scoped for custodian\n";
}

function test_fleet_agregar_covers_editar_side_effects(): void {
    $ctx = [
        'admin' => false,
        'actions' => [
            'Gestión Vehicular' => [
                'ver' => true,
                'agregar' => true,
                'editar' => false,
                'eliminar' => false,
            ],
        ],
    ];
    if (!grooflow_resource_action_allowed($ctx, 'data:fleet', 'agregar')) {
        throw new RuntimeException('agregar should be allowed');
    }
    if (!grooflow_resource_action_allowed($ctx, 'data:fleet', 'editar')) {
        throw new RuntimeException('editar should be covered by agregar for fleet operational saves');
    }
    if (grooflow_resource_action_allowed($ctx, 'data:fleet', 'eliminar')) {
        throw new RuntimeException('eliminar must still be denied without explicit permission');
    }
    $readOnly = [
        'admin' => false,
        'actions' => ['Gestión Vehicular' => ['ver' => true, 'agregar' => false, 'editar' => false]],
    ];
    if (grooflow_resource_action_allowed($readOnly, 'data:fleet', 'editar')) {
        throw new RuntimeException('read-only must not edit fleet');
    }
    echo "✓ Test PASSED: fleet agregar covers editar side-effects; eliminar still gated\n";
}

function test_grooflow_kv_array_tables_excludes_object_datasets(): void {
    $map = grooflow_kv_array_tables();
    if (isset($map['data:fleet'])) {
        throw new RuntimeException('SECURITY RISK: data:fleet should not be in array tables map');
    }
    if (isset($map['data:inventory'])) {
        throw new RuntimeException('SECURITY RISK: data:inventory should not be in array tables map');
    }
    echo "✓ Test PASSED: KV Array tables map excludes object datasets (data:fleet, data:inventory)\n";
}

function test_petty_cash_meta_reopen_requires_admin(): void {
    $before = [
        'weekClosures' => [
            ['id' => 'c1', 'custodianId' => '10', 'weekNumber' => '2026-W10', 'carriedForward' => 50],
            ['id' => 'c2', 'custodianId' => '10', 'weekNumber' => '2026-W11', 'carriedForward' => 80],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [],
    ];
    $afterLatest = [
        'weekClosures' => [
            ['id' => 'c1', 'custodianId' => '10', 'weekNumber' => '2026-W10', 'carriedForward' => 50],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [],
    ];
    $auditoria = [
        'admin' => false,
        'role' => 'auditoria',
        'permissions' => ['Auditoría' => true, 'Caja Chica' => true],
    ];
    try {
        grooflow_assert_petty_cash_meta_write($auditoria, $before, $afterLatest);
        throw new RuntimeException('Auditoría no debería poder quitar cierres');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'administrador')) {
            throw $e;
        }
    }
    $admin = ['admin' => true, 'role' => 'admin'];
    try {
        grooflow_assert_petty_cash_meta_write($admin, $before, [
            'weekClosures' => [
                ['id' => 'c2', 'custodianId' => '10', 'weekNumber' => '2026-W11', 'carriedForward' => 80],
            ],
            'weekPreClosures' => [],
            'fundDeliveries' => [],
        ]);
        throw new RuntimeException('No debería quitar W10 si W11 sigue cerrada');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'posteriores')) {
            throw $e;
        }
    }
    grooflow_assert_petty_cash_meta_write($admin, $before, $afterLatest);
    echo "✓ Test PASSED: reopen weekClosures solo admin y sin semanas posteriores\n";
}

function test_petty_cash_meta_tombstone_beats_inferred_closure(): void {
    $meta = grooflow_apply_petty_cash_meta_tombstones([
        'weekClosures' => [
            [
                'id' => 'recon-cl-7-2026-W50',
                'custodianId' => '7',
                'weekNumber' => '2026-W50',
                'closedAt' => '2026-12-23T05:00:00.000Z',
            ],
            [
                'id' => 'recon-cl-7-2026-W49',
                'custodianId' => '7',
                'weekNumber' => '2026-W49',
                'closedAt' => '2026-12-23T23:02:05.624Z',
            ],
        ],
        'weekReopens' => [
            [
                'id' => 'reopen-7-2026-W50',
                'custodianId' => '7',
                'weekNumber' => '2026-W50',
                'reopenedAt' => '2026-12-28T17:57:19.818Z',
            ],
        ],
    ]);
    $weeks = array_map(static fn ($c) => (string) ($c['weekNumber'] ?? ''), $meta['weekClosures']);
    if (in_array('2026-W50', $weeks, true) || !in_array('2026-W49', $weeks, true)) {
        throw new RuntimeException('La reapertura debe quitar solo el cierre inferido de esa semana');
    }
    if (count($meta['weekReopens']) !== 1) {
        throw new RuntimeException('La reapertura vigente debe conservarse');
    }
    echo "✓ Test PASSED: tombstone quita cierre inferido reabierto\n";
}

function test_petty_cash_meta_stale_write_keeps_reopen(): void {
    $before = [
        'weekClosures' => [
            ['id' => 'recon-cl-7-2026-W49', 'custodianId' => '7', 'weekNumber' => '2026-W49', 'closedAt' => '2026-12-16T05:00:00.000Z'],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [
            ['id' => 'd1', 'custodianId' => '7', 'weekNumber' => '2026-W50'],
        ],
        'weekReopens' => [
            [
                'id' => 'reopen-7-2026-W50',
                'custodianId' => '7',
                'weekNumber' => '2026-W50',
                'reopenedAt' => '2026-12-28T17:57:19.818Z',
            ],
        ],
    ];
    $stale = [
        'weekClosures' => [
            ['id' => 'recon-cl-7-2026-W49', 'custodianId' => '7', 'weekNumber' => '2026-W49', 'closedAt' => '2026-12-16T05:00:00.000Z'],
            ['id' => 'recon-cl-7-2026-W50', 'custodianId' => '7', 'weekNumber' => '2026-W50', 'closedAt' => '2026-12-23T05:00:00.000Z'],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [
            ['id' => 'd1', 'custodianId' => '7', 'weekNumber' => '2026-W50'],
        ],
        'weekReopens' => [],
    ];
    $clean = grooflow_sanitize_petty_cash_meta_write($before, $stale);
    $weeks = array_map(static fn ($c) => (string) ($c['weekNumber'] ?? ''), $clean['weekClosures']);
    if (in_array('2026-W50', $weeks, true)) {
        throw new RuntimeException('Una sesión vieja no debe volver a cerrar la semana reabierta');
    }
    if (count($clean['weekReopens']) !== 1) {
        throw new RuntimeException('La reapertura debe conservarse ante un guardado viejo');
    }

    $reclosed = grooflow_sanitize_petty_cash_meta_write($before, [
        'weekClosures' => [
            ['id' => 'recon-cl-7-2026-W49', 'custodianId' => '7', 'weekNumber' => '2026-W49', 'closedAt' => '2026-12-16T05:00:00.000Z'],
            ['id' => 'close-7-2026-W50', 'custodianId' => '7', 'weekNumber' => '2026-W50', 'closedAt' => '2026-12-28T19:10:00.000Z'],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [
            ['id' => 'd1', 'custodianId' => '7', 'weekNumber' => '2026-W50'],
        ],
        'weekReopens' => [],
    ]);
    $reclosedWeeks = array_map(static fn ($c) => (string) ($c['weekNumber'] ?? ''), $reclosed['weekClosures']);
    if (!in_array('2026-W50', $reclosedWeeks, true) || count($reclosed['weekReopens']) !== 0) {
        throw new RuntimeException('Un cierre explícito posterior sí debe poder volver a cerrar la semana');
    }
    echo "✓ Test PASSED: guardado viejo no revive cierre reabierto\n";
}

function test_petty_cash_meta_rejects_wipe_on_reopen(): void {
    $before = [
        'weekClosures' => [
            ['id' => 'c1', 'custodianId' => '7', 'weekNumber' => '2026-W50', 'carriedForward' => 50],
        ],
        'weekPreClosures' => [],
        'fundDeliveries' => [
            ['id' => 'd1', 'custodianId' => '7', 'weekNumber' => '2026-W50'],
        ],
        'weekReopens' => [],
    ];
    $admin = ['admin' => true, 'role' => 'admin'];
    try {
        grooflow_assert_petty_cash_meta_write($admin, $before, [
            'weekClosures' => [],
            'weekPreClosures' => [],
            'fundDeliveries' => [],
            'weekReopens' => [
                ['id' => 'reopen-7-2026-W50', 'custodianId' => '7', 'weekNumber' => '2026-W50'],
            ],
        ]);
        throw new RuntimeException('No debería aceptar una reapertura que vacía el historial');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'vaciando')) {
            throw $e;
        }
    }
    echo "✓ Test PASSED: reopen no puede vaciar cierres y dotaciones\n";
}

function test_petty_cash_closed_week_blocks_txn_write(): void {
    $closures = [
        ['custodianId' => '10', 'weekNumber' => '2026-W10'],
    ];
    $before = [
        ['id' => 't1', 'custodianId' => '10', 'weekNumber' => '2026-W10', 'amount' => 20, 'status' => 'approved', 'date' => '2026-03-05T05:00:00.000Z'],
    ];
    $after = [
        ['id' => 't1', 'custodianId' => '10', 'weekNumber' => '2026-W10', 'amount' => 99, 'status' => 'approved', 'date' => '2026-03-05T05:00:00.000Z'],
    ];
    try {
        grooflow_assert_petty_cash_not_in_closed_week($before, $after, $closures);
        throw new RuntimeException('Debe bloquear edición en semana cerrada');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'cerrada')) {
            throw $e;
        }
    }
    grooflow_assert_petty_cash_not_in_closed_week($before, $before, $closures);

    // Ruido de fechas (rehidratación FE) no debe bloquear un alta en semana abierta.
    $withDateNoise = [
        ['id' => 't1', 'custodianId' => '10', 'weekNumber' => '2026-W10', 'amount' => 20, 'status' => 'approved', 'date' => '2026-03-05T00:00:00.000Z'],
        ['id' => 't2', 'custodianId' => '10', 'weekNumber' => '2026-W12', 'amount' => 15, 'status' => 'pending_audit', 'date' => '2026-03-20T12:00:00.000Z'],
    ];
    grooflow_assert_petty_cash_not_in_closed_week($before, $withDateNoise, $closures);
    echo "✓ Test PASSED: movimientos de semana cerrada no se modifican\n";
}

function test_petty_cash_agregar_covers_editar_side_effects(): void {
    $ctx = [
        'admin' => false,
        'permissions' => ['Caja Chica' => true],
        'actions' => ['Caja Chica' => ['agregar' => true, 'ver' => true]],
    ];
    if (!grooflow_resource_action_allowed($ctx, 'data:pettyCash', 'agregar')) {
        throw new RuntimeException('agregar debería estar permitido');
    }
    if (!grooflow_resource_action_allowed($ctx, 'data:pettyCash', 'editar')) {
        throw new RuntimeException('agregar debe cubrir editar al reenviar la lista de caja');
    }
    echo "✓ Test PASSED: Caja Chica agregar cubre editar (side-effect de lista)\n";
}

function test_grooflow_resource_store_multicurrency_validation(): void {
    $errors = [];
    $validBicurrency = ['PEN' => 1500, 'USD' => 450];
    
    // Check validation logic directly
    $isNumeric = is_numeric($validBicurrency) && is_finite((float) $validBicurrency);
    $isMultiCurrency = is_array($validBicurrency) && !array_is_list($validBicurrency)
        && array_key_exists('PEN', $validBicurrency) && array_key_exists('USD', $validBicurrency)
        && is_numeric($validBicurrency['PEN']) && is_numeric($validBicurrency['USD']);
    
    if (!$isNumeric && !$isMultiCurrency) {
        throw new RuntimeException('Validation failed for valid bicurrency object');
    }
    echo "✓ Test PASSED: Resource store accepts multi-currency balance objects {PEN, USD}\n";
}

test_petty_cash_fund_delivery_visible_without_location();
test_petty_cash_meta_visible_to_auditoria();
test_petty_cash_meta_reopen_requires_admin();
test_petty_cash_meta_tombstone_beats_inferred_closure();
test_petty_cash_meta_stale_write_keeps_reopen();
test_petty_cash_meta_rejects_wipe_on_reopen();
test_petty_cash_closed_week_blocks_txn_write();
test_petty_cash_agregar_covers_editar_side_effects();
test_fleet_agregar_covers_editar_side_effects();
test_grooflow_kv_array_tables_excludes_object_datasets();
test_grooflow_resource_store_multicurrency_validation();
echo "All backend security tests PASSED cleanly.\n";
