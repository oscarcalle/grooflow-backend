<?php
/**
 * Plan de cierre (punto 4): permisos de escritura y alcance por sede.
 * Ejecutar: php tests/grooflow_cierre_permisos_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/grooflow_resource_access.php';
require_once __DIR__ . '/../lib/grooflow_sedes.php';
require_once __DIR__ . '/../lib/grooflow_extornos.php';
require_once __DIR__ . '/../lib/grooflow_nomina_descuentos.php';

$ok = 0;
$fail = 0;
function check(string $name, bool $cond): void
{
    global $ok, $fail;
    if ($cond) {
        $ok++;
        echo "[OK] {$name}\n";
    } else {
        $fail++;
        echo "[FALLO] {$name}\n";
    }
}

function ctx(array $actions = [], array $sedes = [], bool $all = false, bool $admin = false): array
{
    return ['admin' => $admin, 'allSedes' => $all, 'sedes' => $sedes, 'actions' => $actions, 'permissions' => [], 'id' => '7', 'role' => 'groomer', 'nivelNombre' => '', 'roleLabel' => ''];
}

// --- P&L: escritura explícita por método
$pnl = ['P&L Gerencial', 'Contabilidad', 'Centros de Costos'];
check('P&L solo lectura no puede POST', !grooflow_module_write_allowed(ctx(['P&L Gerencial' => ['ver' => true]]), $pnl, 'POST'));
check('P&L con agregar puede POST', grooflow_module_write_allowed(ctx(['P&L Gerencial' => ['ver' => true, 'agregar' => true]]), $pnl, 'POST'));
check('P&L con agregar no puede DELETE', !grooflow_module_write_allowed(ctx(['P&L Gerencial' => ['agregar' => true]]), $pnl, 'DELETE'));
check('Contabilidad con eliminar puede DELETE', grooflow_module_write_allowed(ctx(['Contabilidad' => ['eliminar' => true]]), $pnl, 'DELETE'));
check('PUT exige editar', !grooflow_module_write_allowed(ctx(['P&L Gerencial' => ['agregar' => true]]), $pnl, 'PUT'));
check('admin siempre puede', grooflow_module_write_allowed(ctx([], [], false, true), $pnl, 'DELETE'));

// --- Extornos: pago exige escritura en Tesorería
check('Tesorería solo ver no paga', !grooflow_extornos_tesoreria_can_pay(ctx(['Tesorería' => ['ver' => true]])));
check('Tesorería editar paga', grooflow_extornos_tesoreria_can_pay(ctx(['Tesorería' => ['ver' => true, 'editar' => true]])));

// --- Extornos: alcance por sede
$keys = grooflow_extornos_sede_keys_for_ctx(ctx([], ['Benavides', 'Jorge Chávez']));
check('admin sin restricción', grooflow_extornos_sede_keys_for_ctx(ctx([], [], false, true)) === null);
check('allSedes sin restricción', grooflow_extornos_sede_keys_for_ctx(ctx([], [], true)) === null);
check('ve su sede', grooflow_extornos_row_in_scope_for($keys, 7, ['sede' => 'Benavides', 'created_by' => 3]));
check('ve su sede con alias (Chavez)', grooflow_extornos_row_in_scope_for($keys, 7, ['sede' => 'chavez', 'created_by' => 3]));
check('no ve otra sede', !grooflow_extornos_row_in_scope_for($keys, 7, ['sede' => 'Miraflores', 'created_by' => 3]));
check('ve lo que él creó aunque sea otra sede', grooflow_extornos_row_in_scope_for($keys, 7, ['sede' => 'Por definir', 'created_by' => 7]));
check('usuario sin sedes no ve nada ajeno', !grooflow_extornos_row_in_scope_for([], 7, ['sede' => 'Benavides', 'created_by' => 3]));

// --- Nómina: corregir/eliminar exige escritura
check('Auditoría solo ver no corrige nómina', !grooflow_nomina_can_correct_ctx(ctx(['Auditoría' => ['ver' => true]])));
check('RRHH solo ver no corrige nómina', !grooflow_nomina_can_correct_ctx(ctx(['Recursos Humanos' => ['ver' => true]])));
check('RRHH editar corrige', grooflow_nomina_can_correct_ctx(ctx(['Recursos Humanos' => ['editar' => true]]), 'editar'));
check('RRHH editar no elimina', !grooflow_nomina_can_correct_ctx(ctx(['Recursos Humanos' => ['editar' => true]]), 'eliminar'));
check('Nómina configurar elimina', grooflow_nomina_can_correct_ctx(ctx([GROOFLOW_NOMINA_MODULE => ['configurar' => true]]), 'eliminar'));
$porNombre = ctx();
$porNombre['nivelNombre'] = 'Gerencia';
check('nombre de rol "Gerencia" ya no basta', !grooflow_nomina_can_correct_ctx($porNombre));

echo "\nResultado: {$ok} ok, {$fail} fallos\n";
exit($fail > 0 ? 1 : 0);
