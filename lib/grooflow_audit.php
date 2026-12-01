<?php

declare(strict_types=1);

/**
 * @param array<string, mixed> $metadata
 */
function grooflow_audit_insert(
    PDO $pdo,
    array $caller,
    string $action,
    array $metadata,
    ?string $targetUserId = null
): void {
    $action = trim($action);
    if ($action === '' || strlen($action) > 80) {
        throw new InvalidArgumentException('Acción de auditoría inválida');
    }
    $userId = (int) ($caller['id'] ?? 0);
    if ($userId <= 0) {
        throw new RuntimeException('Sesión inválida');
    }
    $entity = isset($metadata['entity']) && is_string($metadata['entity'])
        ? substr($metadata['entity'], 0, 80)
        : null;
    $entityId = $targetUserId;
    if ($entityId === null && isset($metadata['entity_id']) && is_string($metadata['entity_id'])) {
        $entityId = $metadata['entity_id'];
    }
    if ($entityId !== null) {
        $entityId = substr($entityId, 0, 80);
    }
    $payload = $metadata;
    if ($targetUserId !== null && $targetUserId !== '') {
        $payload['target_user_id'] = $targetUserId;
    }
    grooflow_ensure_schema($pdo);
    $pdo->prepare('
        INSERT INTO grooflow_auditoria (usuario_id, action, entity, entity_id, payload)
        VALUES (?, ?, ?, ?, ?)
    ')->execute([
        $userId,
        $action,
        $entity !== '' ? $entity : null,
        $entityId !== '' ? $entityId : null,
        grooflow_json_encode($payload),
    ]);
}

/**
 * Registro de auditoría desde dispatchers (best-effort): si falla, se deja en el log
 * del servidor pero nunca rompe la respuesta de la operación ya confirmada.
 *
 * @param array<string, mixed> $extra
 */
function grooflow_audit_safe(PDO $pdo, string $action, string $entity, string|int|null $entityId = null, array $extra = []): void
{
    try {
        $user = api_current_user();
        if (! is_array($user)) {
            return;
        }
        $meta = ['entity' => $entity] + $extra;
        if ($entityId !== null && $entityId !== '') {
            $meta['entity_id'] = (string) $entityId;
        }
        grooflow_audit_insert($pdo, $user, $action, $meta);
    } catch (Throwable $e) {
        error_log('[grooflow_audit] ' . $action . ': ' . $e->getMessage());
    }
}

/**
 * Listado paginado y filtrable de grooflow_auditoria.
 *
 * Filtros (todos opcionales):
 *  - module: prefijo de acción ("extornos" → extornos.*) o entidad exacta.
 *  - actor:  id numérico de usuario, o texto que coincide con usuario/correo/nombre.
 *  - action: acción exacta.
 *  - from / to: fechas YYYY-MM-DD (inclusive).
 * Paginación: page + pageSize, o offset + limit (máx. 200 por página).
 *
 * @param array<string, mixed> $q
 * @return array{rows: list<array<string, mixed>>, total: int, page: int, pageSize: int, offset: int}
 */
function grooflow_audit_query(PDO $pdo, array $q): array
{
    grooflow_ensure_schema($pdo);

    $pageSize = (int) ($q['pageSize'] ?? $q['limit'] ?? 80);
    $pageSize = max(1, min(200, $pageSize));
    if (isset($q['offset']) && $q['offset'] !== '') {
        $offset = max(0, (int) $q['offset']);
        $page = intdiv($offset, $pageSize) + 1;
    } else {
        $page = max(1, (int) ($q['page'] ?? 1));
        $offset = ($page - 1) * $pageSize;
    }

    $where = [];
    $params = [];
    $module = trim((string) ($q['module'] ?? ''));
    if ($module !== '') {
        $where[] = '(a.action LIKE ? OR a.entity = ?)';
        $params[] = addcslashes($module, '%_\\') . '.%';
        $params[] = $module;
    }
    $action = trim((string) ($q['action'] ?? ''));
    if ($action !== '') {
        $where[] = 'a.action = ?';
        $params[] = $action;
    }
    $actor = trim((string) ($q['actor'] ?? ''));
    if ($actor !== '') {
        if (ctype_digit($actor)) {
            $where[] = 'a.usuario_id = ?';
            $params[] = (int) $actor;
        } else {
            $like = '%' . addcslashes($actor, '%_\\') . '%';
            $where[] = "(u.username LIKE ? OR u.email LIKE ? OR CONCAT_WS(' ', u.nombre, u.apellido) LIKE ?)";
            array_push($params, $like, $like, $like);
        }
    }
    $from = trim((string) ($q['from'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[] = 'a.created_at >= ?';
        $params[] = $from . ' 00:00:00';
    }
    $to = trim((string) ($q['to'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where[] = 'a.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
        $params[] = $to;
    }
    $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM grooflow_auditoria a
        LEFT JOIN app_usuarios u ON u.id = a.usuario_id
        {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT
            a.id,
            a.usuario_id,
            a.action,
            a.entity,
            a.entity_id,
            a.payload,
            a.created_at,
            u.username,
            u.email,
            u.nombre,
            u.apellido
        FROM grooflow_auditoria a
        LEFT JOIN app_usuarios u ON u.id = a.usuario_id
        {$whereSql}
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT {$pageSize} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    return [
        'rows' => array_map('grooflow_audit_row_to_app', $rows),
        'total' => $total,
        'page' => $page,
        'pageSize' => $pageSize,
        'offset' => $offset,
    ];
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function grooflow_audit_row_to_app(array $row): array
{
    $payload = grooflow_json_decode(is_string($row['payload'] ?? null) ? $row['payload'] : null);
    $meta = is_array($payload) ? $payload : [];
    if (! isset($meta['entity']) && ! empty($row['entity'])) {
        $meta['entity'] = $row['entity'];
    }
    $actorName = grooflow_display_name($row);
    $email = strtolower(trim((string) ($row['email'] ?? $row['username'] ?? '')));
    $target = $row['entity_id'] ?? $meta['target_user_id'] ?? null;

    return [
        'id' => (int) $row['id'],
        'actor_user_id' => $row['usuario_id'] !== null ? (string) $row['usuario_id'] : null,
        'actor_email' => $email !== '' ? $email : null,
        'actor_name' => $actorName !== '' ? $actorName : null,
        'action' => (string) $row['action'],
        'target_user_id' => $target !== null && $target !== '' ? (string) $target : null,
        'metadata' => $meta,
        'created_at' => (string) $row['created_at'],
    ];
}

/**
 * Compatibilidad: últimas N filas sin filtros.
 *
 * @return list<array<string, mixed>>
 */
function grooflow_audit_list(PDO $pdo, int $limit = 80): array
{
    return grooflow_audit_query($pdo, ['pageSize' => $limit])['rows'];
}
