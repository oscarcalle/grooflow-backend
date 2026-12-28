<?php

declare(strict_types=1);

require_once __DIR__ . '/grooflow_menu_permissions.php';

function grooflow_menu_table_exists(PDO $pdo): bool
{
    return table_exists($pdo, 'grooflow_menu_opciones');
}

function grooflow_nivel_menu_table_exists(PDO $pdo): bool
{
    return table_exists($pdo, 'grooflow_nivel_menu');
}

function grooflow_menu_ensure_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_menu_opciones (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            texto VARCHAR(160) NOT NULL,
            icono VARCHAR(80) NULL,
            icon_color VARCHAR(80) NULL,
            ruta VARCHAR(190) NOT NULL DEFAULT '',
            modulo_key VARCHAR(80) NOT NULL DEFAULT '',
            es_padre TINYINT(1) NOT NULL DEFAULT 0,
            padre_id INT UNSIGNED NULL,
            orden INT NOT NULL DEFAULT 0,
            estado ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_gf_menu_padre (padre_id),
            KEY idx_gf_menu_orden (orden),
            KEY idx_gf_menu_modulo (modulo_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grooflow_nivel_menu (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nivel_id INT UNSIGNED NOT NULL,
            menu_id INT UNSIGNED NOT NULL,
            permiso_ver TINYINT(1) NOT NULL DEFAULT 1,
            estado ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_gf_nivel_menu (nivel_id, menu_id),
            KEY idx_gf_nivel_menu_nivel (nivel_id),
            KEY idx_gf_nivel_menu_menu (menu_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    grooflow_menu_ensure_icon_color_column($pdo);
}

function grooflow_menu_ensure_icon_color_column(PDO $pdo): void
{
    $stmt = $pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'grooflow_menu_opciones'
          AND COLUMN_NAME = 'icon_color'
    ");
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE grooflow_menu_opciones ADD COLUMN icon_color VARCHAR(80) NULL AFTER icono');
    }
}

/** Color Tailwind del icono en el menú lateral (por modulo_key). */
function grooflow_menu_default_icon_color(string $moduloKey): string
{
    $map = [
        'Dashboard' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Alertas' => 'text-rose-400 group-hover/btn:text-rose-300',
        'Analítica' => 'text-violet-400 group-hover/btn:text-violet-300',
        'Tesorería' => 'text-amber-400 group-hover/btn:text-amber-300',
        'Transacciones' => 'text-emerald-400 group-hover/btn:text-emerald-300',
        'Flujo de Caja' => 'text-cyan-400 group-hover/btn:text-cyan-300',
        'Estado de Resultados' => 'text-pink-400 group-hover/btn:text-pink-300',
        'Resultado por Flujo' => 'text-pink-400 group-hover/btn:text-pink-300',
        'P&L Gerencial' => 'text-emerald-400 group-hover/btn:text-emerald-300',
        'Reportes' => 'text-amber-400 group-hover/btn:text-amber-300',
        'Caja Chica' => 'text-teal-400 group-hover/btn:text-teal-300',
        'Centros de Costos' => 'text-cyan-400 group-hover/btn:text-cyan-300',
        'Honorarios' => 'text-violet-400 group-hover/btn:text-violet-300',
        'Proveedores' => 'text-indigo-400 group-hover/btn:text-indigo-300',
        'Contabilidad' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Gestión Vehicular' => 'text-cyan-400 group-hover/btn:text-cyan-300',
        'Gestión de Inventario' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Asistencia' => 'text-indigo-400 group-hover/btn:text-indigo-300',
        'Turnos' => 'text-violet-400 group-hover/btn:text-violet-300',
        'Accidentes de Trabajo' => 'text-rose-400 group-hover/btn:text-rose-300',
        'Entrega de Uniformes' => 'text-indigo-400 group-hover/btn:text-indigo-300',
        'Marketing Eventos' => 'text-fuchsia-400 group-hover/btn:text-fuchsia-300',
        'Recursos Humanos' => 'text-blue-400 group-hover/btn:text-blue-300',
        'Descansos y Citas' => 'text-teal-400 group-hover/btn:text-teal-300',
        'Catálogo Áreas' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Catálogo Puestos' => 'text-indigo-400 group-hover/btn:text-indigo-300',
        'Catálogo Turnos' => 'text-violet-400 group-hover/btn:text-violet-300',
        'Productos' => 'text-fuchsia-400 group-hover/btn:text-fuchsia-300',
        'Compras' => 'text-purple-400 group-hover/btn:text-purple-300',
        'Auditoría' => 'text-orange-400 group-hover/btn:text-orange-300',
        'Conciliación' => 'text-emerald-400 group-hover/btn:text-emerald-300',
        'Cashback' => 'text-emerald-400 group-hover/btn:text-emerald-300',
        'Descuentos Clínica' => 'text-teal-400 group-hover/btn:text-teal-300',
        'Postgrados' => 'text-violet-400 group-hover/btn:text-violet-300',
        'Extornos' => 'text-rose-400 group-hover/btn:text-rose-300',
        'Préstamos' => 'text-lime-400 group-hover/btn:text-lime-300',
        'Descuentos Nómina' => 'text-amber-400 group-hover/btn:text-amber-300',
        'Directorio Telefónico' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Banco de Firmas' => 'text-sky-400 group-hover/btn:text-sky-300',
        'Configuración' => 'text-slate-400 group-hover/btn:text-slate-300',
        'Admin Menú GrooFlow' => 'text-cyan-400 group-hover/btn:text-cyan-300',
        'Asignación Menú GrooFlow' => 'text-emerald-400 group-hover/btn:text-emerald-300',
    ];

    return $map[$moduloKey] ?? 'text-indigo-400 group-hover/btn:text-indigo-300';
}

/** @return list<array{section:string,label:string,ruta:string,modulo_key:string,icono:string}> */
function grooflow_menu_default_leaves(): array
{
    return [
        ['section' => 'Principal', 'label' => 'Dashboard', 'ruta' => '/', 'modulo_key' => 'Dashboard', 'icono' => 'fa-gauge-high'],
        ['section' => 'Principal', 'label' => 'Alertas', 'ruta' => '/alertas', 'modulo_key' => 'Alertas', 'icono' => 'fa-bell'],
        ['section' => 'Principal', 'label' => 'Analítica', 'ruta' => '/analitica', 'modulo_key' => 'Analítica', 'icono' => 'fa-chart-line'],
        ['section' => 'Finanzas', 'label' => 'Tesorería', 'ruta' => '/tesoreria', 'modulo_key' => 'Tesorería', 'icono' => 'fa-landmark'],
        ['section' => 'Finanzas', 'label' => 'Transacciones', 'ruta' => '/transacciones', 'modulo_key' => 'Transacciones', 'icono' => 'fa-right-left'],
        ['section' => 'Finanzas', 'label' => 'Flujo de Caja', 'ruta' => '/flujo-caja', 'modulo_key' => 'Flujo de Caja', 'icono' => 'fa-water'],
        ['section' => 'Finanzas', 'label' => 'Resultado por Flujo', 'ruta' => '/estado-resultados', 'modulo_key' => 'Resultado por Flujo', 'icono' => 'fa-chart-pie'],
        ['section' => 'Finanzas', 'label' => 'P&L Gerencial', 'ruta' => '/pnl-gerencial', 'modulo_key' => 'P&L Gerencial', 'icono' => 'fa-sitemap'],
        ['section' => 'Finanzas', 'label' => 'Reportes', 'ruta' => '/reportes', 'modulo_key' => 'Reportes', 'icono' => 'fa-file-lines'],
        ['section' => 'Finanzas', 'label' => 'Caja Chica', 'ruta' => '/caja-chica', 'modulo_key' => 'Caja Chica', 'icono' => 'fa-wallet'],
        ['section' => 'Finanzas', 'label' => 'Centros de Costos', 'ruta' => '/centros-costos', 'modulo_key' => 'Centros de Costos', 'icono' => 'fa-diagram-project'],
        ['section' => 'Finanzas', 'label' => 'Honorarios', 'ruta' => '/honorarios', 'modulo_key' => 'Honorarios', 'icono' => 'fa-file-invoice-dollar'],
        ['section' => 'Finanzas', 'label' => 'Cashback', 'ruta' => '/cashback', 'modulo_key' => 'Cashback', 'icono' => 'fa-hand-holding-dollar'],
        ['section' => 'Finanzas', 'label' => 'Extornos', 'ruta' => '/extornos', 'modulo_key' => 'Extornos', 'icono' => 'fa-money-bill-transfer'],
        ['section' => 'Finanzas', 'label' => 'Préstamos', 'ruta' => '/prestamos', 'modulo_key' => 'Préstamos', 'icono' => 'fa-file-invoice-dollar'],
        ['section' => 'Gestión', 'label' => 'Descuentos Clínica', 'ruta' => '/descuentos-clinica', 'modulo_key' => 'Descuentos Clínica', 'icono' => 'fa-percent'],
        ['section' => 'Gestión', 'label' => 'Postgrados', 'ruta' => '/postgrados', 'modulo_key' => 'Postgrados', 'icono' => 'fa-graduation-cap'],
        ['section' => 'Gestión', 'label' => 'Proveedores', 'ruta' => '/proveedores', 'modulo_key' => 'Proveedores', 'icono' => 'fa-truck'],
        ['section' => 'Gestión', 'label' => 'Contabilidad', 'ruta' => '/contabilidad', 'modulo_key' => 'Contabilidad', 'icono' => 'fa-book'],
        ['section' => 'Gestión', 'label' => 'Compras', 'ruta' => '/solicitudes', 'modulo_key' => 'Compras', 'icono' => 'fa-cart-shopping'],
        ['section' => 'Gestión', 'label' => 'Productos', 'ruta' => '/productos', 'modulo_key' => 'Productos', 'icono' => 'fa-box'],
        ['section' => 'Gestión', 'label' => 'Auditoría', 'ruta' => '/auditoria', 'modulo_key' => 'Auditoría', 'icono' => 'fa-shield-halved'],
        ['section' => 'Gestión', 'label' => 'Flota clínica', 'ruta' => '/flota-clinica', 'modulo_key' => 'Gestión Vehicular', 'icono' => 'fa-car'],
        ['section' => 'Gestión', 'label' => 'Inventario equipos', 'ruta' => '/inventario-equipos', 'modulo_key' => 'Gestión de Inventario', 'icono' => 'fa-warehouse'],
        ['section' => 'Gestión', 'label' => 'Asistencia', 'ruta' => '/asistencia', 'modulo_key' => 'Asistencia', 'icono' => 'fa-user-clock'],
        ['section' => 'Gestión', 'label' => 'Turnos', 'ruta' => '/turnos', 'modulo_key' => 'Turnos', 'icono' => 'fa-calendar-days'],
        ['section' => 'Gestión', 'label' => 'Accidentes de Trabajo', 'ruta' => '/accidentes-trabajo', 'modulo_key' => 'Accidentes de Trabajo', 'icono' => 'fa-hard-hat'],
        ['section' => 'Gestión', 'label' => 'Entrega de Uniformes', 'ruta' => '/entrega-uniformes', 'modulo_key' => 'Entrega de Uniformes', 'icono' => 'fa-shirt'],
        ['section' => 'Gestión', 'label' => 'Marketing Eventos', 'ruta' => '/marketing-eventos', 'modulo_key' => 'Marketing Eventos', 'icono' => 'fa-calendar-check'],
        ['section' => 'Recursos Humanos', 'label' => 'Descuentos de nómina', 'ruta' => '/descuentos-nomina', 'modulo_key' => 'Descuentos Nómina', 'icono' => 'fa-calendar-check'],
        ['section' => 'Recursos Humanos', 'label' => 'Colaboradores', 'ruta' => '/recursos-humanos', 'modulo_key' => 'Recursos Humanos', 'icono' => 'fa-users'],
        ['section' => 'Recursos Humanos', 'label' => 'Áreas', 'ruta' => '/catalogo/areas', 'modulo_key' => 'Catálogo Áreas', 'icono' => 'fa-sitemap'],
        ['section' => 'Recursos Humanos', 'label' => 'Puestos', 'ruta' => '/catalogo/puestos', 'modulo_key' => 'Catálogo Puestos', 'icono' => 'fa-briefcase'],
        ['section' => 'Recursos Humanos', 'label' => 'Turnos (catálogo)', 'ruta' => '/catalogo/turnos', 'modulo_key' => 'Catálogo Turnos', 'icono' => 'fa-clock'],
        ['section' => 'Recursos Humanos', 'label' => 'Directorio telefónico', 'ruta' => '/directorio-telefonico', 'modulo_key' => 'Directorio Telefónico', 'icono' => 'fa-phone'],
        ['section' => 'Recursos Humanos', 'label' => 'Descansos y citas médicas', 'ruta' => '/descansos-citas', 'modulo_key' => 'Descansos y Citas', 'icono' => 'fa-notes-medical'],
        ['section' => 'Gestión', 'label' => 'Conciliación', 'ruta' => '/conciliacion', 'modulo_key' => 'Conciliación', 'icono' => 'fa-scale-balanced'],
        ['section' => 'Administración', 'label' => 'Banco de firmas', 'ruta' => '/banco-firmas', 'modulo_key' => 'Banco de Firmas', 'icono' => 'fa-file-signature'],
        ['section' => 'Administración', 'label' => 'Configuración', 'ruta' => '/configuracion', 'modulo_key' => 'Configuración', 'icono' => 'fa-sliders'],
        ['section' => 'Administración', 'label' => 'Configuración de menú', 'ruta' => '/config/menu', 'modulo_key' => 'Admin Menú GrooFlow', 'icono' => 'fa-list-tree'],
        ['section' => 'Administración', 'label' => 'Asignación de menú', 'ruta' => '/config/asignacion-menu', 'modulo_key' => 'Asignación Menú GrooFlow', 'icono' => 'fa-table-cells'],
    ];
}

function grooflow_menu_ensure_seed(PDO $pdo): void
{
    grooflow_menu_sync_catalog($pdo);
}

/** Sincroniza catálogo GrooFlow (idempotente): secciones, opciones y asignación base. */
function grooflow_menu_sync_catalog(PDO $pdo): void
{
    grooflow_menu_ensure_schema($pdo);

    $parents = [];
    $orderSection = 10;
    foreach (['Principal', 'Finanzas', 'Gestión', 'Recursos Humanos', 'Administración'] as $section) {
        $stmt = $pdo->prepare('
            SELECT id FROM grooflow_menu_opciones
            WHERE es_padre = 1 AND texto = ?
            LIMIT 1
        ');
        $stmt->execute([$section]);
        $id = (int) $stmt->fetchColumn();
        if ($id <= 0) {
            $ins = $pdo->prepare('
                INSERT INTO grooflow_menu_opciones (texto, icono, ruta, modulo_key, es_padre, padre_id, orden, estado)
                VALUES (?, ?, ?, ?, 1, NULL, ?, \'activo\')
            ');
            $ins->execute([$section, 'fa-folder', '', '', $orderSection]);
            $id = (int) $pdo->lastInsertId();
        } else {
            // No resetear orden: el admin puede reordenar secciones desde /config/menu.
            $pdo->prepare('UPDATE grooflow_menu_opciones SET estado = \'activo\' WHERE id = ?')->execute([$id]);
        }
        $parents[$section] = $id;
        $orderSection += 10;
    }

    $orderLeaf = 1;
    $findLeaf = $pdo->prepare('
        SELECT id FROM grooflow_menu_opciones
        WHERE es_padre = 0 AND (modulo_key = ? OR ruta = ?)
        LIMIT 1
    ');
    $insertLeaf = $pdo->prepare('
        INSERT INTO grooflow_menu_opciones (texto, icono, icon_color, ruta, modulo_key, es_padre, padre_id, orden, estado)
        VALUES (?, ?, ?, ?, ?, 0, ?, ?, \'activo\')
    ');
    // No pisar texto/icono/ruta/icon_color/padre_id/orden/estado ya personalizados por el admin.
    $updateLeaf = $pdo->prepare('
        UPDATE grooflow_menu_opciones
        SET
            texto = COALESCE(NULLIF(TRIM(texto), \'\'), ?),
            icono = COALESCE(NULLIF(TRIM(icono), \'\'), ?),
            icon_color = COALESCE(NULLIF(TRIM(icon_color), \'\'), ?),
            ruta = CASE WHEN TRIM(ruta) = \'\' THEN ? ELSE ruta END,
            modulo_key = CASE WHEN TRIM(modulo_key) = \'\' THEN ? ELSE modulo_key END
        WHERE id = ?
    ');

    foreach (grooflow_menu_default_leaves() as $leaf) {
        $padreId = $parents[$leaf['section']] ?? null;
        if ($padreId === null) {
            continue;
        }
        $findLeaf->execute([$leaf['modulo_key'], $leaf['ruta']]);
        $existingId = (int) $findLeaf->fetchColumn();
        if ($existingId > 0) {
            $updateLeaf->execute([
                $leaf['label'],
                $leaf['icono'],
                grooflow_menu_default_icon_color($leaf['modulo_key']),
                $leaf['ruta'],
                $leaf['modulo_key'],
                $existingId,
            ]);
        } else {
            $insertLeaf->execute([
                $leaf['label'],
                $leaf['icono'],
                grooflow_menu_default_icon_color($leaf['modulo_key']),
                $leaf['ruta'],
                $leaf['modulo_key'],
                $padreId,
                $orderLeaf,
            ]);
        }
        $orderLeaf++;
    }

    grooflow_menu_assign_full_access_niveles($pdo);
    grooflow_menu_grant_nomina_descuentos($pdo);
    grooflow_menu_grant_banco_firmas($pdo);
    grooflow_menu_grant_prestamos($pdo);
    grooflow_menu_grant_descansos($pdo);
}

function grooflow_menu_grant_descansos(PDO $pdo): void
{
    if (!grooflow_nivel_menu_table_exists($pdo)) {
        return;
    }
    grooflow_menu_permissions_ensure_schema($pdo);
    $menuId = (int) $pdo->query("SELECT id FROM grooflow_menu_opciones WHERE modulo_key = 'Descansos y Citas' LIMIT 1")->fetchColumn();
    if ($menuId <= 0) {
        return;
    }
    $niveles = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo' AND (
            nm.nivel_id IN (1, 2)
            OR (m.modulo_key = 'Recursos Humanos' AND nm.permiso_ver = 1)
        )
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $insert = $pdo->prepare('
        INSERT INTO grooflow_nivel_menu (
            nivel_id, menu_id, permiso_ver, permiso_agregar, permiso_editar, permiso_eliminar, permiso_exportar, permiso_configurar, estado
        ) VALUES (?, ?, 1, 1, 1, 0, 1, 1, \'activo\')
        ON DUPLICATE KEY UPDATE estado = \'activo\', permiso_ver = 1
    ');
    foreach (array_map('intval', $niveles) as $nivelId) {
        if ($nivelId > 0) {
            $insert->execute([$nivelId, $menuId]);
        }
    }
}

function grooflow_menu_grant_prestamos(PDO $pdo): void
{
    if (!grooflow_nivel_menu_table_exists($pdo)) {
        return;
    }
    grooflow_menu_permissions_ensure_schema($pdo);
    $menuId = (int) $pdo->query("SELECT id FROM grooflow_menu_opciones WHERE modulo_key = 'Préstamos' LIMIT 1")->fetchColumn();
    if ($menuId <= 0) {
        return;
    }
    $full = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo' AND (
            nm.nivel_id IN (1, 2)
            OR (m.modulo_key = 'Tesorería' AND nm.permiso_ver = 1)
            OR (m.modulo_key = 'Extornos' AND nm.permiso_configurar = 1)
        )
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $insert = $pdo->prepare('
        INSERT INTO grooflow_nivel_menu (
            nivel_id, menu_id, permiso_ver, permiso_agregar, permiso_editar, permiso_eliminar, permiso_exportar, permiso_configurar, estado
        ) VALUES (?, ?, 1, 1, 1, 1, 1, 1, \'activo\')
        ON DUPLICATE KEY UPDATE estado = \'activo\',
            permiso_ver = 1,
            permiso_agregar = GREATEST(permiso_agregar, 1),
            permiso_editar = GREATEST(permiso_editar, 1),
            permiso_eliminar = GREATEST(permiso_eliminar, 1),
            permiso_exportar = 1,
            permiso_configurar = GREATEST(permiso_configurar, 1)
    ');
    $seen = [];
    foreach (array_map('intval', $full) as $nivelId) {
        if ($nivelId <= 0 || isset($seen[$nivelId])) {
            continue;
        }
        $seen[$nivelId] = true;
        $insert->execute([$nivelId, $menuId]);
    }
}

function grooflow_menu_grant_nomina_descuentos(PDO $pdo): void
{
    if (!grooflow_nivel_menu_table_exists($pdo)) {
        return;
    }
    grooflow_menu_permissions_ensure_schema($pdo);
    $menuId = (int) $pdo->query("SELECT id FROM grooflow_menu_opciones WHERE modulo_key = 'Descuentos Nómina' LIMIT 1")->fetchColumn();
    if ($menuId <= 0) {
        return;
    }
    $full = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo' AND (
            (m.modulo_key = 'Extornos' AND nm.permiso_configurar = 1)
            OR (m.modulo_key = 'Auditoría' AND nm.permiso_ver = 1)
            OR nm.nivel_id IN (1, 2)
        )
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $operate = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo' AND m.modulo_key = 'Recursos Humanos' AND nm.permiso_editar = 1
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $insert = $pdo->prepare('
        INSERT INTO grooflow_nivel_menu (
            nivel_id, menu_id, permiso_ver, permiso_agregar, permiso_editar, permiso_eliminar, permiso_exportar, permiso_configurar, estado
        ) VALUES (?, ?, 1, ?, ?, ?, 1, ?, \'activo\')
        ON DUPLICATE KEY UPDATE estado = \'activo\'
    ');
    $raise = $pdo->prepare('
        UPDATE grooflow_nivel_menu
        SET permiso_ver = 1,
            permiso_agregar = GREATEST(permiso_agregar, ?),
            permiso_editar = GREATEST(permiso_editar, ?),
            permiso_eliminar = GREATEST(permiso_eliminar, ?),
            permiso_exportar = 1,
            permiso_configurar = GREATEST(permiso_configurar, ?),
            estado = \'activo\'
        WHERE nivel_id = ? AND menu_id = ?
    ');
    $apply = static function (int $nivelId, int $agregar, int $editar, int $eliminar, int $configurar) use ($insert, $raise, $menuId): void {
        if ($nivelId <= 0) {
            return;
        }
        $insert->execute([$nivelId, $menuId, $agregar, $editar, $eliminar, $configurar]);
        $raise->execute([$agregar, $editar, $eliminar, $configurar, $nivelId, $menuId]);
    };
    $seen = [];
    foreach (array_map('intval', $full) as $nivelId) {
        if (isset($seen[$nivelId])) {
            continue;
        }
        $seen[$nivelId] = true;
        $apply($nivelId, 1, 1, 1, 1);
    }
    foreach (array_map('intval', $operate) as $nivelId) {
        if (isset($seen[$nivelId])) {
            continue;
        }
        $seen[$nivelId] = true;
        $apply($nivelId, 0, 1, 0, 0);
    }
}

function grooflow_menu_grant_banco_firmas(PDO $pdo): void
{
    if (!grooflow_nivel_menu_table_exists($pdo)) {
        return;
    }
    grooflow_menu_permissions_ensure_schema($pdo);
    $menuId = (int) $pdo->query("SELECT id FROM grooflow_menu_opciones WHERE modulo_key = 'Banco de Firmas' LIMIT 1")->fetchColumn();
    if ($menuId <= 0) {
        return;
    }
    $full = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo' AND (
            nm.nivel_id IN (1, 2)
            OR (m.modulo_key = 'Auditoría' AND nm.permiso_ver = 1)
            OR (m.modulo_key = 'Extornos' AND nm.permiso_configurar = 1)
        )
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $operate = $pdo->query("
        SELECT DISTINCT nm.nivel_id
        FROM grooflow_nivel_menu nm
        JOIN grooflow_menu_opciones m ON m.id = nm.menu_id
        WHERE nm.estado = 'activo'
          AND m.modulo_key = 'Recursos Humanos'
          AND nm.permiso_ver = 1
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $insert = $pdo->prepare('
        INSERT INTO grooflow_nivel_menu (
            nivel_id, menu_id, permiso_ver, permiso_agregar, permiso_editar, permiso_eliminar, permiso_exportar, permiso_configurar, estado
        ) VALUES (?, ?, 1, ?, ?, ?, 1, ?, \'activo\')
        ON DUPLICATE KEY UPDATE estado = \'activo\'
    ');
    $raise = $pdo->prepare('
        UPDATE grooflow_nivel_menu
        SET permiso_ver = 1,
            permiso_agregar = GREATEST(permiso_agregar, ?),
            permiso_editar = GREATEST(permiso_editar, ?),
            permiso_eliminar = GREATEST(permiso_eliminar, ?),
            permiso_exportar = 1,
            permiso_configurar = GREATEST(permiso_configurar, ?),
            estado = \'activo\'
        WHERE nivel_id = ? AND menu_id = ?
    ');
    $apply = static function (int $nivelId, int $agregar, int $editar, int $eliminar, int $configurar) use ($insert, $raise, $menuId): void {
        if ($nivelId <= 0) {
            return;
        }
        $insert->execute([$nivelId, $menuId, $agregar, $editar, $eliminar, $configurar]);
        $raise->execute([$agregar, $editar, $eliminar, $configurar, $nivelId, $menuId]);
    };
    $seen = [];
    foreach (array_map('intval', $full) as $nivelId) {
        if (isset($seen[$nivelId])) {
            continue;
        }
        $seen[$nivelId] = true;
        $apply($nivelId, 1, 1, 1, 1);
    }
    foreach (array_map('intval', $operate) as $nivelId) {
        if (isset($seen[$nivelId])) {
            continue;
        }
        $seen[$nivelId] = true;
        $apply($nivelId, 1, 1, 0, 0);
    }
}

function grooflow_menu_assign_full_access_niveles(PDO $pdo): void
{
    if (! table_exists($pdo, 'app_niveles') || ! grooflow_nivel_menu_table_exists($pdo)) {
        return;
    }

    $menuIds = $pdo->query('SELECT id FROM grooflow_menu_opciones WHERE es_padre = 0 AND estado = \'activo\'')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    if ($menuIds === []) {
        return;
    }

    $assign = $pdo->prepare('
        INSERT IGNORE INTO grooflow_nivel_menu (nivel_id, menu_id, permiso_ver, estado)
        VALUES (?, ?, 1, \'activo\')
    ');
    foreach ([1, 2] as $nivelId) {
        $check = $pdo->prepare('SELECT id FROM app_niveles WHERE id = ? LIMIT 1');
        $check->execute([$nivelId]);
        if (! $check->fetchColumn()) {
            continue;
        }
        foreach ($menuIds as $menuId) {
            $assign->execute([$nivelId, (int) $menuId]);
        }
    }
}

function grooflow_menu_public_row(array $row, ?string $padreTexto = null): array
{
    $iconoRaw = (string) ($row['icono'] ?? '');
    $ruta = (string) ($row['ruta'] ?? '');
    $moduloKey = (string) ($row['modulo_key'] ?? '');
    $actions = grooflow_menu_actions_for_route($ruta, $moduloKey);

    return [
        'id' => (int) $row['id'],
        'texto' => (string) $row['texto'],
        'icono' => $iconoRaw,
        'icono_fa' => grooflow_menu_icon_normalize($iconoRaw),
        'icon_color' => trim((string) ($row['icon_color'] ?? '')),
        'ruta' => $ruta,
        'modulo_key' => $moduloKey,
        'es_padre' => (int) ($row['es_padre'] ?? 0),
        'padre_id' => isset($row['padre_id']) && $row['padre_id'] !== null ? (int) $row['padre_id'] : null,
        'padre_texto' => $padreTexto ?? '',
        'orden' => (int) ($row['orden'] ?? 0),
        'estado' => (string) ($row['estado'] ?? 'activo'),
        'acciones_disponibles' => array_map(static fn (string $key): array => [
            'clave' => $key,
            'texto' => grooflow_menu_action_label($key),
        ], $actions),
    ];
}

function grooflow_menu_icon_normalize(string $icono): string
{
    $icono = trim($icono);
    if ($icono === '') {
        return 'fa-circle';
    }
    if (str_starts_with($icono, 'fa-')) {
        return $icono;
    }

    return 'fa-' . ltrim($icono, 'fa-');
}

/** @return list<array<string, mixed>> */
function grooflow_menu_list_tree(PDO $pdo, bool $syncCatalog = true): array
{
    if ($syncCatalog) {
        grooflow_menu_sync_catalog($pdo);
    }
    $rows = $pdo->query('
        SELECT m.*, p.texto AS padre_texto
        FROM grooflow_menu_opciones m
        LEFT JOIN grooflow_menu_opciones p ON p.id = m.padre_id
        ORDER BY m.es_padre DESC, m.orden ASC, m.id ASC
    ')->fetchAll(PDO::FETCH_ASSOC) ?: [];

    return array_map(
        static fn (array $row): array => grooflow_menu_public_row($row, (string) ($row['padre_texto'] ?? '')),
        $rows
    );
}

/** @return list<array<string, mixed>> */
function grooflow_menu_list_all(PDO $pdo): array
{
    return grooflow_menu_list_tree($pdo);
}

/** @return array{sections:list<array>,orphans:list<array>,items:list<array>} */
function grooflow_menu_tree(PDO $pdo): array
{
    grooflow_menu_sync_catalog($pdo);
    $items = grooflow_menu_list_tree($pdo, false);
    $parents = [];
    $childrenByParent = [];
    $orphans = [];

    foreach ($items as $item) {
        if ((int) $item['es_padre'] === 1) {
            $parents[(int) $item['id']] = $item;
        }
    }

    foreach ($items as $item) {
        if ((int) $item['es_padre'] === 1) {
            continue;
        }
        $padreId = (int) ($item['padre_id'] ?? 0);
        if ($padreId > 0 && isset($parents[$padreId])) {
            $childrenByParent[$padreId][] = $item;
        } else {
            $orphans[] = $item;
        }
    }

    $sections = [];
    uasort($parents, static fn (array $a, array $b): int => ((int) $a['orden']) <=> ((int) $b['orden']));
    foreach ($parents as $parentId => $parent) {
        $children = $childrenByParent[$parentId] ?? [];
        usort($children, static fn (array $a, array $b): int => ((int) $a['orden']) <=> ((int) $b['orden']));
        $sections[] = [
            'section' => $parent,
            'children' => $children,
        ];
    }

    usort($orphans, static fn (array $a, array $b): int => ((int) $a['orden']) <=> ((int) $b['orden']));

    return [
        'sections' => $sections,
        'orphans' => $orphans,
        'items' => $items,
    ];
}

/** Resuelve modulo_key y ruta canónica a partir de una ruta (acepta alias /compras → /solicitudes). */
function grooflow_menu_resolve_ruta(string $ruta): array
{
    $ruta = trim($ruta);
    if ($ruta === '') {
        return ['ruta' => '', 'modulo_key' => ''];
    }
    if ($ruta === '/grooflow') {
        $ruta = '/';
    } elseif (str_starts_with($ruta, '/grooflow/')) {
        $ruta = substr($ruta, strlen('/grooflow')) ?: '/';
    }
    if ($ruta !== '/' && str_ends_with($ruta, '/')) {
        $ruta = rtrim($ruta, '/') ?: '/';
    }
    $aliases = [
        '/compras' => '/solicitudes',
        '/compra' => '/solicitudes',
        '/requerimientos' => '/solicitudes',
        '/solicitudes-compra' => '/solicitudes',
        '/provider' => '/proveedores',
        '/providers' => '/proveedores',
        '/producto' => '/productos',
        '/products' => '/productos',
    ];
    $ruta = $aliases[$ruta] ?? $ruta;
    foreach (grooflow_menu_default_leaves() as $leaf) {
        if ((string) $leaf['ruta'] === $ruta) {
            return ['ruta' => $ruta, 'modulo_key' => (string) $leaf['modulo_key']];
        }
    }

    return ['ruta' => $ruta, 'modulo_key' => ''];
}

/** @param array<string, mixed> $data */
function grooflow_menu_create(PDO $pdo, array $data): array
{
    grooflow_menu_ensure_schema($pdo);
    $texto = trim((string) ($data['texto'] ?? ''));
    if ($texto === '') {
        throw new InvalidArgumentException('El texto es obligatorio');
    }
    $esPadre = ! empty($data['es_padre']) ? 1 : 0;
    $padreId = isset($data['padre_id']) ? (int) $data['padre_id'] : 0;
    $ruta = trim((string) ($data['ruta'] ?? ''));
    $moduloKey = trim((string) ($data['modulo_key'] ?? ''));
    if ($esPadre === 0 && $ruta === '') {
        throw new InvalidArgumentException('La ruta es obligatoria para opciones de menú');
    }
    if ($esPadre === 0 && $ruta !== '') {
        $resolved = grooflow_menu_resolve_ruta($ruta);
        $ruta = $resolved['ruta'];
        if ($moduloKey === '' && $resolved['modulo_key'] !== '') {
            $moduloKey = $resolved['modulo_key'];
        }
    }
    $orden = (int) ($data['orden'] ?? 0);
    if ($orden <= 0) {
        $orden = (int) $pdo->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM grooflow_menu_opciones')->fetchColumn();
    }
    $iconColor = trim((string) ($data['icon_color'] ?? ''));
    if ($esPadre === 0 && $iconColor === '' && $moduloKey !== '') {
        $iconColor = grooflow_menu_default_icon_color($moduloKey);
    }
    $stmt = $pdo->prepare('
        INSERT INTO grooflow_menu_opciones (texto, icono, icon_color, ruta, modulo_key, es_padre, padre_id, orden, estado)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $texto,
        trim((string) ($data['icono'] ?? 'fa-circle')),
        $iconColor !== '' ? $iconColor : null,
        $ruta,
        $moduloKey !== '' ? $moduloKey : $texto,
        $esPadre,
        $padreId > 0 ? $padreId : null,
        $orden,
        (string) ($data['estado'] ?? 'activo') === 'inactivo' ? 'inactivo' : 'activo',
    ]);
    $id = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare('SELECT * FROM grooflow_menu_opciones WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return grooflow_menu_public_row($row ?: []);
}

/** @param array<string, mixed> $data */
function grooflow_menu_update(PDO $pdo, int $id, array $data): array
{
    grooflow_menu_ensure_seed($pdo);
    if ($id <= 0) {
        throw new InvalidArgumentException('ID inválido');
    }
    $stmt = $pdo->prepare('SELECT * FROM grooflow_menu_opciones WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if (! $current) {
        throw new RuntimeException('Opción de menú no encontrada');
    }
    $texto = trim((string) ($data['texto'] ?? $current['texto']));
    $icono = trim((string) ($data['icono'] ?? $current['icono'] ?? 'fa-circle'));
    $iconColor = array_key_exists('icon_color', $data)
        ? trim((string) $data['icon_color'])
        : trim((string) ($current['icon_color'] ?? ''));
    $ruta = array_key_exists('ruta', $data) ? trim((string) $data['ruta']) : (string) ($current['ruta'] ?? '');
    $moduloKey = trim((string) ($data['modulo_key'] ?? $current['modulo_key'] ?? ''));
    $esPadreCurrent = (int) ($current['es_padre'] ?? 0);
    if ($esPadreCurrent === 0 && $ruta !== '') {
        $resolved = grooflow_menu_resolve_ruta($ruta);
        $ruta = $resolved['ruta'];
        if ($moduloKey === '' && $resolved['modulo_key'] !== '') {
            $moduloKey = $resolved['modulo_key'];
        }
    }
    $estado = (string) ($data['estado'] ?? $current['estado'] ?? 'activo');
    $padreId = array_key_exists('padre_id', $data) ? (int) $data['padre_id'] : (int) ($current['padre_id'] ?? 0);
    $orden = array_key_exists('orden', $data) ? (int) $data['orden'] : (int) ($current['orden'] ?? 0);
    $pdo->prepare('
        UPDATE grooflow_menu_opciones
        SET texto = ?, icono = ?, icon_color = ?, ruta = ?, modulo_key = ?, padre_id = ?, orden = ?, estado = ?, updated_at = NOW()
        WHERE id = ?
    ')->execute([
        $texto,
        $icono,
        $iconColor !== '' ? $iconColor : null,
        $ruta,
        $moduloKey !== '' ? $moduloKey : $texto,
        $padreId > 0 ? $padreId : null,
        $orden,
        $estado === 'inactivo' ? 'inactivo' : 'activo',
        $id,
    ]);
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return grooflow_menu_public_row($row ?: []);
}

function grooflow_menu_delete(PDO $pdo, int $id): void
{
    if ($id <= 0) {
        throw new InvalidArgumentException('ID inválido');
    }
    $pdo->prepare('DELETE FROM grooflow_nivel_menu WHERE menu_id = ?')->execute([$id]);
    $pdo->prepare('UPDATE grooflow_menu_opciones SET padre_id = NULL WHERE padre_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM grooflow_menu_opciones WHERE id = ?')->execute([$id]);
}

/** @param list<array{id:int,orden:int,padre_id?:int|null,es_padre?:int}> $items */
function grooflow_menu_reorder(PDO $pdo, array $items): array
{
    $stmt = $pdo->prepare('UPDATE grooflow_menu_opciones SET orden = ?, padre_id = ?, es_padre = ?, updated_at = NOW() WHERE id = ?');
    foreach ($items as $item) {
        $id = (int) ($item['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $padreId = isset($item['padre_id']) ? (int) $item['padre_id'] : 0;
        $esPadre = (int) ($item['es_padre'] ?? 0);
        $stmt->execute([
            (int) ($item['orden'] ?? 0),
            $padreId > 0 ? $padreId : null,
            $esPadre === 1 ? 1 : 0,
            $id,
        ]);
    }

    return grooflow_menu_list_tree($pdo);
}

/** @return list<array<string, mixed>> */
function grooflow_niveles_list(PDO $pdo): array
{
    if (! table_exists($pdo, 'app_niveles')) {
        return [];
    }
    $rows = $pdo->query('
        SELECT id, nombre, descripcion, estado
        FROM app_niveles
        ORDER BY id ASC
    ')->fetchAll(PDO::FETCH_ASSOC) ?: [];

    return array_map(static function (array $row): array {
        $id = (int) $row['id'];

        return [
            'id' => $id,
            'nombre' => (string) $row['nombre'],
            'descripcion' => (string) ($row['descripcion'] ?? ''),
            'estado' => (string) ($row['estado'] ?? 'activo'),
            'full_access' => in_array($id, [1, 2], true),
        ];
    }, $rows);
}

/** @return array{niveles:list<array>,rows:list<array>} */
function grooflow_nivel_menu_matrix(PDO $pdo): array
{
    grooflow_menu_ensure_seed($pdo);
    $niveles = grooflow_niveles_list($pdo);
    $tree = grooflow_menu_tree($pdo);
    $assigned = [];
    if (grooflow_nivel_menu_table_exists($pdo)) {
        $stmt = $pdo->query("SELECT nivel_id, menu_id FROM grooflow_nivel_menu WHERE estado = 'activo' AND permiso_ver = 1");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assigned[(int) $row['nivel_id']][(int) $row['menu_id']] = true;
        }
    }

    $rows = [];
    foreach ($tree['sections'] as $block) {
        $parent = $block['section'];
        $children = $block['children'];
        if ($children === []) {
            continue;
        }
        $rows[] = [
            'kind' => 'parent',
            'id' => (int) $parent['id'],
            'texto' => (string) $parent['texto'],
            'icono' => (string) ($parent['icono'] ?? ''),
        ];
        foreach ($children as $child) {
            $childId = (int) $child['id'];
            $assignedMap = [];
            foreach ($niveles as $nivel) {
                $nivelId = (int) $nivel['id'];
                $assignedMap[(string) $nivelId] = ! empty($nivel['full_access']) || ! empty($assigned[$nivelId][$childId]);
            }
            $rows[] = [
                'kind' => 'child',
                'id' => $childId,
                'padre_id' => (int) ($child['padre_id'] ?? 0),
                'texto' => (string) $child['texto'],
                'ruta' => (string) ($child['ruta'] ?? ''),
                'modulo_key' => (string) ($child['modulo_key'] ?? ''),
                'assigned' => $assignedMap,
            ];
        }
    }

    return ['niveles' => $niveles, 'rows' => $rows];
}

/** @return array{full_access:bool,menu_ids:list<int>,items:list<array>,usuarios_activos:int,nivel_id:int} */
function grooflow_nivel_menu_for_nivel(PDO $pdo, int $nivelId): array
{
    grooflow_menu_sync_catalog($pdo);
    grooflow_menu_permissions_ensure_schema($pdo);
    if ($nivelId <= 0) {
        return ['nivel_id' => $nivelId, 'full_access' => false, 'menu_ids' => [], 'items' => [], 'usuarios_activos' => 0];
    }

    require_once __DIR__ . '/grooflow_usuario_menu.php';

    $menus = grooflow_menu_list_tree($pdo);
    $fullAccess = in_array($nivelId, [1, 2], true);
    $map = [];
    if (grooflow_nivel_menu_table_exists($pdo)) {
        $assigned = $pdo->prepare('
            SELECT menu_id, estado, permiso_ver, permiso_agregar, permiso_editar,
                   permiso_eliminar, permiso_exportar, permiso_configurar
            FROM grooflow_nivel_menu
            WHERE nivel_id = ?
        ');
        $assigned->execute([$nivelId]);
        foreach ($assigned->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['menu_id']] = $row;
        }
    }

    $items = [];
    foreach ($menus as $menu) {
        $menuId = (int) $menu['id'];
        $row = $map[$menuId] ?? null;
        $permissions = grooflow_menu_permissions_from_row($row, $fullAccess);
        $available = array_column($menu['acciones_disponibles'] ?? [], 'clave');
        foreach (GROOFLOW_MENU_PERMISSION_ACTIONS as $action) {
            if (! in_array($action, $available, true)) {
                $permissions[$action] = false;
            }
        }
        $items[] = [
            ...$menu,
            'asignado' => $fullAccess || ($row !== null && ($row['estado'] ?? '') === 'activo' && (bool) ($row['permiso_ver'] ?? false)),
            'permiso_estado' => $fullAccess ? 'activo' : ($row['estado'] ?? null),
            'permisos' => $permissions,
        ];
    }

    $userCount = 0;
    if (table_exists($pdo, 'app_usuarios')) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM app_usuarios WHERE nivel_id = ? AND is_deleted = 0 AND estado = \'activo\'');
        $stmt->execute([$nivelId]);
        $userCount = (int) $stmt->fetchColumn();
    }

    $menuIds = $fullAccess
        ? grooflow_usuario_menu_filter_assignable_ids($pdo, array_map(static fn (array $m): int => (int) $m['id'], $menus))
        : grooflow_usuario_menu_filter_assignable_ids($pdo, array_map(
            'intval',
            array_keys(array_filter(
                $map,
                static fn (array $row): bool => ($row['estado'] ?? '') === 'activo' && (bool) ($row['permiso_ver'] ?? false),
            )),
        ));

    return [
        'nivel_id' => $nivelId,
        'full_access' => $fullAccess,
        'menu_ids' => $menuIds,
        'items' => $items,
        'menus' => $items,
        'usuarios_activos' => $userCount,
    ];
}

/**
 * @param list<int> $menuIds
 * @param array<int|string, array<string, mixed>> $permissionsByMenu
 */
function grooflow_nivel_menu_sync(PDO $pdo, int $nivelId, array $menuIds, array $permissionsByMenu = []): array
{
    grooflow_menu_ensure_seed($pdo);
    grooflow_menu_permissions_ensure_schema($pdo);
    require_once __DIR__ . '/grooflow_usuario_menu.php';

    if ($nivelId <= 0) {
        throw new InvalidArgumentException('Perfil inválido');
    }
    if (in_array($nivelId, [1, 2], true)) {
        return grooflow_nivel_menu_for_nivel($pdo, $nivelId);
    }

    $requested = array_values(array_unique(array_filter(array_map('intval', $menuIds), static fn (int $id): bool => $id > 0)));
    $menuIds = grooflow_usuario_menu_filter_assignable_ids($pdo, $requested);
    if ($requested !== [] && $menuIds === []) {
        throw new InvalidArgumentException(
            'Solo puede asignar opciones de menú con ruta (no secciones padre). Marque al menos un submenú.'
        );
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM grooflow_nivel_menu WHERE nivel_id = ?')->execute([$nivelId]);
        if ($menuIds !== []) {
            $stmt = $pdo->prepare('
                INSERT INTO grooflow_nivel_menu (
                    nivel_id, menu_id, estado, permiso_ver, permiso_agregar, permiso_editar,
                    permiso_eliminar, permiso_exportar, permiso_configurar
                ) VALUES (?, ?, \'activo\', 1, ?, ?, ?, ?, ?)
            ');
            foreach ($menuIds as $menuId) {
                $perm = is_array($permissionsByMenu[$menuId] ?? null)
                    ? $permissionsByMenu[$menuId]
                    : (is_array($permissionsByMenu[(string) $menuId] ?? null) ? $permissionsByMenu[(string) $menuId] : []);
                // Acciones explícitas: desmarcar agregar/editar/eliminar debe persistir en 0 (solo ver).
                $stmt->execute([
                    $nivelId,
                    $menuId,
                    ! empty($perm['agregar']) ? 1 : 0,
                    ! empty($perm['editar']) ? 1 : 0,
                    ! empty($perm['eliminar']) ? 1 : 0,
                    ! empty($perm['exportar']) ? 1 : 0,
                    ! empty($perm['configurar']) ? 1 : 0,
                ]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return grooflow_nivel_menu_for_nivel($pdo, $nivelId);
}

/** @return array<string, bool> */
function grooflow_menu_permissions_for_nivel(PDO $pdo, int $nivelId): array
{
    grooflow_menu_ensure_seed($pdo);
    $permissions = [];
    foreach (grooflow_menu_default_leaves() as $leaf) {
        $key = (string) $leaf['modulo_key'];
        if ($key !== '') {
            $permissions[$key] = false;
        }
    }
    $permissions['Finanzas'] = false;
    $permissions['Cuentas por Pagar'] = false;

    if ($nivelId <= 0) {
        return $permissions;
    }

    if (in_array($nivelId, [1, 2], true)) {
        foreach (array_keys($permissions) as $key) {
            $permissions[$key] = true;
        }

        return $permissions;
    }

    $assignment = grooflow_nivel_menu_for_nivel($pdo, $nivelId);
    foreach ($assignment['items'] as $item) {
        if (empty($item['asignado']) || empty($item['permisos']['ver'])) continue;
        $mod = trim((string) ($item['modulo_key'] ?? ''));
        if ($mod !== '') {
            $permissions[$mod] = true;
        }
    }

    if ($permissions['Dashboard'] ?? false) {
        $permissions['Alertas'] = true;
    }

    $financeChildren = ['Tesorería', 'Transacciones', 'Flujo de Caja', 'Resultado por Flujo', 'P&L Gerencial', 'Honorarios', 'Cuentas por Pagar', 'Caja Chica', 'Centros de Costos', 'Contabilidad', 'Reportes'];
    foreach ($financeChildren as $child) {
        if ($permissions[$child] ?? false) {
            $permissions['Finanzas'] = true;
            break;
        }
    }

    return $permissions;
}

/**
 * Acciones CRUD por módulo (agregar/editar/eliminar/…) para el cliente y gates de API.
 *
 * @return array<string, array{ver:bool,agregar:bool,editar:bool,eliminar:bool,exportar:bool,configurar:bool}>
 */
function grooflow_menu_actions_for_nivel(PDO $pdo, int $nivelId): array
{
    grooflow_menu_ensure_seed($pdo);
    $empty = [
        'ver' => false,
        'agregar' => false,
        'editar' => false,
        'eliminar' => false,
        'exportar' => false,
        'configurar' => false,
    ];
    $actions = [];
    foreach (grooflow_menu_default_leaves() as $leaf) {
        $key = trim((string) ($leaf['modulo_key'] ?? ''));
        if ($key !== '') {
            $actions[$key] = $empty;
        }
    }

    if ($nivelId <= 0) {
        return $actions;
    }

    $full = [
        'ver' => true,
        'agregar' => true,
        'editar' => true,
        'eliminar' => true,
        'exportar' => true,
        'configurar' => true,
    ];

    if (in_array($nivelId, [1, 2], true)) {
        foreach (array_keys($actions) as $key) {
            $actions[$key] = $full;
        }

        return $actions;
    }

    $assignment = grooflow_nivel_menu_for_nivel($pdo, $nivelId);
    foreach ($assignment['items'] as $item) {
        if (empty($item['asignado']) || empty($item['permisos']['ver'])) {
            continue;
        }
        $mod = trim((string) ($item['modulo_key'] ?? ''));
        if ($mod === '') {
            continue;
        }
        $p = is_array($item['permisos'] ?? null) ? $item['permisos'] : [];
        $prev = $actions[$mod] ?? $empty;
        $actions[$mod] = [
            'ver' => true,
            'agregar' => ! empty($prev['agregar']) || ! empty($p['agregar']),
            'editar' => ! empty($prev['editar']) || ! empty($p['editar']),
            'eliminar' => ! empty($prev['eliminar']) || ! empty($p['eliminar']),
            'exportar' => ! empty($prev['exportar']) || ! empty($p['exportar']),
            'configurar' => ! empty($prev['configurar']) || ! empty($p['configurar']),
        ];
    }

    if (! empty($actions['Dashboard']['ver'])) {
        $actions['Alertas'] = array_merge($empty, ['ver' => true]);
    }

    return $actions;
}

/** @return list<array<string, mixed>> */
function grooflow_menu_nav_sections_for_user(PDO $pdo, int $nivelId): array
{
    grooflow_menu_sync_catalog($pdo);
    $assignment = grooflow_nivel_menu_for_nivel($pdo, $nivelId);
    $allowedIds = array_fill_keys($assignment['menu_ids'], true);
    $fullAccess = ! empty($assignment['full_access']);
    $tree = grooflow_menu_tree($pdo);
    $sections = [];

    foreach ($tree['sections'] as $block) {
        $items = [];
        foreach ($block['children'] as $child) {
            $childId = (int) $child['id'];
            if (! $fullAccess && ! isset($allowedIds[$childId])) {
                continue;
            }
            $items[] = [
                'id' => $childId,
                'label' => (string) $child['texto'],
                'route' => (string) $child['ruta'],
                'modulo_key' => (string) ($child['modulo_key'] ?? ''),
                'icono' => (string) ($child['icono'] ?? ''),
                'icon_color' => (string) ($child['icon_color'] ?? ''),
            ];
        }
        if ($items === []) {
            continue;
        }
        $sections[] = [
            'section' => (string) ($block['section']['texto'] ?? ''),
            'items' => $items,
        ];
    }

    if ($tree['orphans'] !== []) {
        $orphanItems = [];
        foreach ($tree['orphans'] as $child) {
            $childId = (int) $child['id'];
            if (! $fullAccess && ! isset($allowedIds[$childId])) {
                continue;
            }
            $orphanItems[] = [
                'id' => $childId,
                'label' => (string) $child['texto'],
                'route' => (string) $child['ruta'],
                'modulo_key' => (string) ($child['modulo_key'] ?? ''),
                'icono' => (string) ($child['icono'] ?? ''),
                'icon_color' => (string) ($child['icon_color'] ?? ''),
            ];
        }
        if ($orphanItems !== []) {
            $sections[] = [
                'section' => 'Otros',
                'items' => $orphanItems,
            ];
        }
    }

    return $sections;
}

/** @return list<array<string, mixed>> */
function grooflow_menu_nav_for_user(PDO $pdo, int $nivelId): array
{
    $nav = [];
    foreach (grooflow_menu_nav_sections_for_user($pdo, $nivelId) as $block) {
        foreach ($block['items'] as $item) {
            $nav[] = $item;
        }
    }

    return $nav;
}
