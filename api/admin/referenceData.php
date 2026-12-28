<?php
declare(strict_types=1);

/**
 * PERSYS — Admin Reference Data CRUD API
 * --------------------------------------
 * Manages system lookup tables without running DDL (CREATE/ALTER):
 *   - roles
 *   - positions (with Roman numeral I–V rule + optional plantilla_code)
 *   - leave_types
 *   - leave_signatories (Form 6 Section 7: Regular & School Head 7A/7B/7C)
 *   - service_credit_types
 *   - activities
 *
 * Methods:
 *   GET    ?entity=all|roles|positions|leave_types|leave_signatories|service_credit_types|activities
 *   POST   JSON { entity, action: "create"|"update"|"toggle"|"delete", ... }
 *   PUT    JSON { entity, ... }  (alias for update)
 *   PATCH  JSON { entity, ... }  (alias for update/toggle)
 *   DELETE JSON { entity, id }   (alias for delete)
 */

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const REF_ALLOWED_ENTITIES = [
    'roles',
    'positions',
    'leave_types',
    'leave_signatories',
    'service_credit_types',
    'activities',
];

const REF_NUMBERED_POSITION_BASES = [
    'Teacher',
    'Master Teacher',
    'Administrative Assistant',
    'Administrative Officer',
    'Assistant Principal',
    'Guidance Counselor',
    'Registrar',
];

const REF_VALID_ROMANS = ['I', 'II', 'III', 'IV', 'V'];

function ref_send_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function ref_read_input(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return !empty($_POST) ? $_POST : [];
}

function ref_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $stmt = $pdo->prepare("
        SELECT 1
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$table]);
    $cache[$table] = (bool) $stmt->fetchColumn();
    return $cache[$table];
}

function ref_column_exists(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $stmt = $pdo->prepare("
        SELECT 1
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$table, $column]);
    $cache[$key] = (bool) $stmt->fetchColumn();
    return $cache[$key];
}

/**
 * Validate and normalize a position name.
 * For the 7 numbered base positions (Teacher, Master Teacher, Administrative Assistant,
 * Administrative Officer, Assistant Principal, Guidance Counselor, Registrar), a Roman
 * numeral from I to V is required.
 *
 * @return array{ok: bool, normalized?: string, error?: string}
 */
function ref_validate_position_name(string $rawName): array
{
    $cleaned = preg_replace('/\s+/', ' ', trim($rawName));
    if ($cleaned === '' || $cleaned === null) {
        return ['ok' => false, 'error' => 'Position name is required.'];
    }
    if (strlen($cleaned) > 150) {
        return ['ok' => false, 'error' => 'Position name must be 150 characters or fewer.'];
    }

    // Sort longest base first so "Master Teacher" matches before "Teacher"
    $bases = REF_NUMBERED_POSITION_BASES;
    usort($bases, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

    foreach ($bases as $base) {
        $pattern = '/^' . preg_quote($base, '/') . '(?:\s+(.*))?$/i';
        if (preg_match($pattern, $cleaned, $matches)) {
            $suffix = isset($matches[1]) ? strtoupper(trim($matches[1])) : '';
            if (!in_array($suffix, REF_VALID_ROMANS, true)) {
                return [
                    'ok'    => false,
                    'error' => sprintf(
                        '%s must include a Roman numeral from I to V (e.g. %s I to %s V).',
                        $base,
                        $base,
                        $base
                    ),
                ];
            }
            return [
                'ok'         => true,
                'normalized' => $base . ' ' . $suffix,
            ];
        }
    }

    return ['ok' => true, 'normalized' => persys_normalize_title($cleaned)];
}

function ref_validate_plantilla_code(?string $rawCode): array
{
    $code = strtoupper(trim((string) ($rawCode ?? '')));
    if ($code === '') {
        return [
            'ok'    => false,
            'error' => 'Plantilla position code is required (e.g. TCH1, MTCHR2, ADAS2, ADOF2, ASP2, GUIDC2, R1).',
        ];
    }
    if (strlen($code) > 30) {
        return ['ok' => false, 'error' => 'Plantilla code must be 30 characters or fewer.'];
    }
    if (!preg_match('/^[A-Z0-9]+$/', $code)) {
        return [
            'ok'    => false,
            'error' => 'Plantilla code must contain only uppercase letters and digits (e.g. TCH1, MTCHR2, ADAS2, ADOF2, ASP2, GUIDC2, R1).'
        ];
    }
    return ['ok' => true, 'value' => $code];
}

/* ============================================================
 * ENTITY FETCHERS (Read-only, gracefully handle missing tables)
 * ============================================================ */

function ref_fetch_roles(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'roles')) {
        return [
            'exists'  => false,
            'message' => 'Table `roles` was not found in the database.',
            'rows'    => [],
        ];
    }

    $stmt = $pdo->query("
        SELECT
            r.role_id,
            r.role_name,
            (SELECT COUNT(*) FROM accounts a WHERE a.role_id = r.role_id) AS usage_count
        FROM roles r
        ORDER BY r.role_id ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['role_id']     = (int) $row['role_id'];
        $row['usage_count'] = (int) $row['usage_count'];
        $row['is_core']     = in_array($row['role_id'], [ADMIN_ROLE_ID, USER_TEACHING_ROLE_ID, USER_NONTEACHING_ROLE_ID], true);
    }
    unset($row);

    return ['exists' => true, 'rows' => $rows];
}

function ref_fetch_positions(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'positions')) {
        return [
            'exists'             => false,
            'has_plantilla_code' => false,
            'message'            => 'Table `positions` is not yet in `db_persys`. Import/create your `positions` table in MySQL to manage Positions.',
            'rows'               => [],
        ];
    }

    $hasPlantillaCode = ref_column_exists($pdo, 'positions', 'plantilla_code');
    $hasEmpPosId      = ref_column_exists($pdo, 'employees', 'position_id');

    $codeColSql  = $hasPlantillaCode ? 'p.plantilla_code' : 'NULL AS plantilla_code';
    $usageColSql = $hasEmpPosId
        ? '(SELECT COUNT(*) FROM employees e WHERE e.position_id = p.position_id) AS usage_count'
        : '0 AS usage_count';

    $stmt = $pdo->query("
        SELECT
            p.position_id,
            p.position_name,
            {$codeColSql},
            {$usageColSql}
        FROM positions p
        ORDER BY p.position_name ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['position_id'] = (int) $row['position_id'];
        $row['usage_count'] = (int) $row['usage_count'];
    }
    unset($row);

    return [
        'exists'             => true,
        'has_plantilla_code' => $hasPlantillaCode,
        'rows'               => $rows,
    ];
}

function ref_fetch_leave_types(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'leave_types')) {
        return [
            'exists'  => false,
            'message' => 'Table `leave_types` was not found in the database.',
            'rows'    => [],
        ];
    }

    $stmt = $pdo->query("
        SELECT
            lt.leave_type_id,
            lt.leave_type_name,
            lt.description,
            lt.is_active,
            (SELECT COUNT(*) FROM leave_requests lr WHERE lr.leave_type_id = lt.leave_type_id) AS usage_count
        FROM leave_types lt
        ORDER BY lt.leave_type_id ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['leave_type_id'] = (int) $row['leave_type_id'];
        $row['is_active']     = (int) $row['is_active'];
        $row['usage_count']   = (int) $row['usage_count'];
    }
    unset($row);

    return ['exists' => true, 'rows' => $rows];
}

function ref_fetch_leave_signatories(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'leave_signatories')) {
        return [
            'exists'  => false,
            'message' => 'Table `leave_signatories` is not yet in `db_persys`. Import/create your `leave_signatories` table in MySQL to manage Form 6 Signatories.',
            'rows'    => [],
        ];
    }

    $hasUpdatedAt = ref_column_exists($pdo, 'leave_signatories', 'updated_at');
    $updatedSql   = $hasUpdatedAt ? 'updated_at' : 'NULL AS updated_at';

    $stmt = $pdo->query("
        SELECT
            signatory_id,
            template_type,
            slot_code,
            signatory_name,
            signatory_position,
            is_active,
            {$updatedSql}
        FROM leave_signatories
        ORDER BY
            FIELD(template_type, 'REGULAR', 'SCHOOL_HEAD'),
            FIELD(slot_code, '7A', '7B', '7C'),
            is_active DESC,
            signatory_id ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['signatory_id'] = (int) $row['signatory_id'];
        $row['is_active']    = (int) $row['is_active'];
    }
    unset($row);

    return ['exists' => true, 'rows' => $rows];
}

function ref_fetch_service_credit_types(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'service_credit_types')) {
        return [
            'exists'  => false,
            'message' => 'Table `service_credit_types` was not found in the database.',
            'rows'    => [],
        ];
    }

    $stmt = $pdo->query("
        SELECT
            sct.credit_type_id,
            sct.credit_type_name,
            (
                (SELECT COUNT(*) FROM leave_requests lr WHERE lr.credit_type_id = sct.credit_type_id) +
                (SELECT COUNT(*) FROM service_credit_transactions t WHERE t.credit_type_id = sct.credit_type_id)
            ) AS usage_count
        FROM service_credit_types sct
        ORDER BY sct.credit_type_id ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['credit_type_id'] = (int) $row['credit_type_id'];
        $row['usage_count']    = (int) $row['usage_count'];
        $row['is_core']        = in_array($row['credit_type_id'], [1, 2, 3], true);
    }
    unset($row);

    return ['exists' => true, 'rows' => $rows];
}

function ref_fetch_activities(PDO $pdo): array
{
    if (!ref_table_exists($pdo, 'activities')) {
        return [
            'exists'  => false,
            'message' => 'Table `activities` is not yet in `db_persys`. Import/create your `activities` table in MySQL to manage Activities.',
            'rows'    => [],
        ];
    }

    $hasSctActId = ref_column_exists($pdo, 'service_credit_transactions', 'activity_id');
    $usageColSql = $hasSctActId
        ? '(SELECT COUNT(*) FROM service_credit_transactions t WHERE t.activity_id = a.activity_id) AS usage_count'
        : '0 AS usage_count';

    $stmt = $pdo->query("
        SELECT
            a.activity_id,
            a.activity_name,
            a.description,
            a.is_active,
            {$usageColSql}
        FROM activities a
        ORDER BY a.activity_id ASC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as &$row) {
        $row['activity_id'] = (int) $row['activity_id'];
        $row['is_active']   = (int) $row['is_active'];
        $row['usage_count'] = (int) $row['usage_count'];
    }
    unset($row);

    return ['exists' => true, 'rows' => $rows];
}

function ref_fetch_entity(PDO $pdo, string $entity): array
{
    return match ($entity) {
        'roles'                => ref_fetch_roles($pdo),
        'positions'            => ref_fetch_positions($pdo),
        'leave_types'          => ref_fetch_leave_types($pdo),
        'leave_signatories'    => ref_fetch_leave_signatories($pdo),
        'service_credit_types' => ref_fetch_service_credit_types($pdo),
        'activities'           => ref_fetch_activities($pdo),
        default                => ['exists' => false, 'rows' => []],
    };
}

/* ============================================================
 * AUTH GUARD
 * ============================================================ */

start_app_session();

if (!is_logged_in()) {
    ref_send_json(401, ['success' => false, 'message' => 'Please log in to continue.']);
}

require_view_json(VIEW_ADMIN);

if (is_principal_admin() && session_env_bool('PRINCIPAL_RESTRICTIONS_ENABLED', true)) {
    ref_send_json(403, [
        'success' => false,
        'message' => 'Reference Data Management is restricted to regular Administrators.',
    ]);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $pdo = db();

    /* ── GET ───────────────────────────────────────────────── */
    if ($method === 'GET') {
        $entity = strtolower(trim((string) ($_GET['entity'] ?? 'all')));

        if ($entity === '' || $entity === 'all') {
            $data = [];
            foreach (REF_ALLOWED_ENTITIES as $ent) {
                $data[$ent] = ref_fetch_entity($pdo, $ent);
            }
            ref_send_json(200, [
                'success' => true,
                'meta'    => [
                    'numbered_position_bases' => REF_NUMBERED_POSITION_BASES,
                    'valid_romans'            => REF_VALID_ROMANS,
                ],
                'data'    => $data,
            ]);
        }

        if (!in_array($entity, REF_ALLOWED_ENTITIES, true)) {
            ref_send_json(400, ['success' => false, 'message' => 'Unsupported entity requested.']);
        }

        ref_send_json(200, [
            'success' => true,
            'entity'  => $entity,
            'data'    => ref_fetch_entity($pdo, $entity),
        ]);
    }

    /* ── WRITE OPERATIONS (POST / PUT / PATCH / DELETE) ───── */
    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        header('Allow: GET, POST, PUT, PATCH, DELETE');
        ref_send_json(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $input  = ref_read_input();
    $entity = strtolower(trim((string) ($input['entity'] ?? ($_GET['entity'] ?? ''))));

    if (!in_array($entity, REF_ALLOWED_ENTITIES, true)) {
        ref_send_json(422, ['success' => false, 'message' => 'Invalid or missing reference data entity.']);
    }

    $action = strtolower(trim((string) ($input['action'] ?? '')));
    if ($action === '') {
        $action = match ($method) {
            'PUT', 'PATCH' => 'update',
            'DELETE'       => 'delete',
            default        => 'create',
        };
    }

    if (!in_array($action, ['create', 'update', 'toggle', 'delete'], true)) {
        ref_send_json(422, ['success' => false, 'message' => 'Unsupported action.']);
    }

    if (!ref_table_exists($pdo, $entity)) {
        ref_send_json(409, [
            'success' => false,
            'message' => sprintf('Table `%s` does not exist in `db_persys` yet. Please create/import it in MySQL first.', $entity),
        ]);
    }

    $id = isset($input['id']) && $input['id'] !== '' ? (int) $input['id'] : 0;

    /* ── 1. ROLES ──────────────────────────────────────────── */
    if ($entity === 'roles') {
        if ($action === 'create') {
            $name = persys_normalize_title((string) ($input['role_name'] ?? ''));
            if ($name === '') {
                ref_send_json(422, ['success' => false, 'message' => 'Role name is required.']);
            }
            if (strlen($name) > 50) {
                ref_send_json(422, ['success' => false, 'message' => 'Role name must be 50 characters or fewer.']);
            }

            $dup = $pdo->prepare('SELECT 1 FROM roles WHERE LOWER(role_name) = LOWER(?) LIMIT 1');
            $dup->execute([$name]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'That role name already exists.']);
            }

            $stmt = $pdo->prepare('INSERT INTO roles (role_name) VALUES (?)');
            $stmt->execute([$name]);
            ref_send_json(201, [
                'success' => true,
                'message' => 'Role added successfully.',
                'data'    => ref_fetch_roles($pdo),
            ]);
        }

        if ($action === 'update') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid role ID is required.']);
            }
            $name = persys_normalize_title((string) ($input['role_name'] ?? ''));
            if ($name === '' || strlen($name) > 50) {
                ref_send_json(422, ['success' => false, 'message' => 'Role name is required (max 50 characters).']);
            }

            $dup = $pdo->prepare('SELECT 1 FROM roles WHERE LOWER(role_name) = LOWER(?) AND role_id <> ? LIMIT 1');
            $dup->execute([$name, $id]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'Another role already uses that name.']);
            }

            $stmt = $pdo->prepare('UPDATE roles SET role_name = ? WHERE role_id = ?');
            $stmt->execute([$name, $id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Role updated successfully.',
                'data'    => ref_fetch_roles($pdo),
            ]);
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid role ID is required.']);
            }
            if (in_array($id, [ADMIN_ROLE_ID, USER_TEACHING_ROLE_ID, USER_NONTEACHING_ROLE_ID], true)) {
                ref_send_json(409, ['success' => false, 'message' => 'Core system roles (Admin, Teaching Personnel, Non-Teaching Personnel) cannot be deleted.']);
            }

            $useStmt = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE role_id = ?');
            $useStmt->execute([$id]);
            if ((int) $useStmt->fetchColumn() > 0) {
                ref_send_json(409, ['success' => false, 'message' => 'Cannot delete this role because it is assigned to existing accounts.']);
            }

            $del = $pdo->prepare('DELETE FROM roles WHERE role_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Role deleted successfully.',
                'data'    => ref_fetch_roles($pdo),
            ]);
        }
    }

    /* ── 2. POSITIONS ──────────────────────────────────────── */
    if ($entity === 'positions') {
        $hasPlantillaCode = ref_column_exists($pdo, 'positions', 'plantilla_code');

        if ($action === 'create' || $action === 'update') {
            if ($action === 'update' && $id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid position ID is required.']);
            }

            $posCheck = ref_validate_position_name((string) ($input['position_name'] ?? ''));
            if (!$posCheck['ok']) {
                ref_send_json(422, ['success' => false, 'message' => $posCheck['error']]);
            }
            $posName = $posCheck['normalized'];

            $codeVal = null;
            if ($hasPlantillaCode) {
                $codeCheck = ref_validate_plantilla_code($input['plantilla_code'] ?? null);
                if (!$codeCheck['ok']) {
                    ref_send_json(422, ['success' => false, 'message' => $codeCheck['error']]);
                }
                $codeVal = $codeCheck['value'];
            }

            $dupSql = $action === 'create'
                ? 'SELECT 1 FROM positions WHERE LOWER(position_name) = LOWER(?) LIMIT 1'
                : 'SELECT 1 FROM positions WHERE LOWER(position_name) = LOWER(?) AND position_id <> ? LIMIT 1';
            $dup = $pdo->prepare($dupSql);
            $dup->execute($action === 'create' ? [$posName] : [$posName, $id]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'That position already exists.']);
            }

            if ($action === 'create') {
                if ($hasPlantillaCode) {
                    $stmt = $pdo->prepare('INSERT INTO positions (position_name, plantilla_code) VALUES (?, ?)');
                    $stmt->execute([$posName, $codeVal]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO positions (position_name) VALUES (?)');
                    $stmt->execute([$posName]);
                }
                ref_send_json(201, [
                    'success' => true,
                    'message' => 'Position added successfully.',
                    'data'    => ref_fetch_positions($pdo),
                ]);
            } else {
                if ($hasPlantillaCode) {
                    $stmt = $pdo->prepare('UPDATE positions SET position_name = ?, plantilla_code = ? WHERE position_id = ?');
                    $stmt->execute([$posName, $codeVal, $id]);
                } else {
                    $stmt = $pdo->prepare('UPDATE positions SET position_name = ? WHERE position_id = ?');
                    $stmt->execute([$posName, $id]);
                }
                ref_send_json(200, [
                    'success' => true,
                    'message' => 'Position updated successfully.',
                    'data'    => ref_fetch_positions($pdo),
                ]);
            }
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid position ID is required.']);
            }

            if (ref_column_exists($pdo, 'employees', 'position_id')) {
                $useStmt = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE position_id = ?');
                $useStmt->execute([$id]);
                if ((int) $useStmt->fetchColumn() > 0) {
                    ref_send_json(409, ['success' => false, 'message' => 'Cannot delete this position because it is assigned to existing employees.']);
                }
            }

            $del = $pdo->prepare('DELETE FROM positions WHERE position_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Position deleted successfully.',
                'data'    => ref_fetch_positions($pdo),
            ]);
        }
    }

    /* ── 3. LEAVE TYPES ────────────────────────────────────── */
    if ($entity === 'leave_types') {
        if ($action === 'toggle') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid leave type ID is required.']);
            }
            $isActive = !empty($input['is_active']) ? 1 : 0;
            $stmt = $pdo->prepare('UPDATE leave_types SET is_active = ? WHERE leave_type_id = ?');
            $stmt->execute([$isActive, $id]);
            ref_send_json(200, [
                'success' => true,
                'message' => $isActive ? 'Leave type activated.' : 'Leave type deactivated.',
                'data'    => ref_fetch_leave_types($pdo),
            ]);
        }

        if ($action === 'create' || $action === 'update') {
            if ($action === 'update' && $id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid leave type ID is required.']);
            }
            $name = persys_normalize_title((string) ($input['leave_type_name'] ?? ''));
            $desc = trim((string) ($input['description'] ?? ''));
            $isActive = array_key_exists('is_active', $input) ? (!empty($input['is_active']) ? 1 : 0) : 1;

            if ($name === '' || strlen($name) > 150) {
                ref_send_json(422, ['success' => false, 'message' => 'Leave type name is required (max 150 characters).']);
            }

            $dupSql = $action === 'create'
                ? 'SELECT 1 FROM leave_types WHERE LOWER(leave_type_name) = LOWER(?) LIMIT 1'
                : 'SELECT 1 FROM leave_types WHERE LOWER(leave_type_name) = LOWER(?) AND leave_type_id <> ? LIMIT 1';
            $dup = $pdo->prepare($dupSql);
            $dup->execute($action === 'create' ? [$name] : [$name, $id]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'That leave type name already exists.']);
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare('INSERT INTO leave_types (leave_type_name, description, is_active) VALUES (?, ?, ?)');
                $stmt->execute([$name, $desc !== '' ? $desc : null, $isActive]);
                ref_send_json(201, [
                    'success' => true,
                    'message' => 'Leave type added successfully.',
                    'data'    => ref_fetch_leave_types($pdo),
                ]);
            } else {
                $stmt = $pdo->prepare('UPDATE leave_types SET leave_type_name = ?, description = ?, is_active = ? WHERE leave_type_id = ?');
                $stmt->execute([$name, $desc !== '' ? $desc : null, $isActive, $id]);
                ref_send_json(200, [
                    'success' => true,
                    'message' => 'Leave type updated successfully.',
                    'data'    => ref_fetch_leave_types($pdo),
                ]);
            }
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid leave type ID is required.']);
            }
            $useStmt = $pdo->prepare('SELECT COUNT(*) FROM leave_requests WHERE leave_type_id = ?');
            $useStmt->execute([$id]);
            if ((int) $useStmt->fetchColumn() > 0) {
                ref_send_json(409, ['success' => false, 'message' => 'Cannot delete this leave type because existing leave requests reference it. Deactivate it instead.']);
            }

            $del = $pdo->prepare('DELETE FROM leave_types WHERE leave_type_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Leave type deleted successfully.',
                'data'    => ref_fetch_leave_types($pdo),
            ]);
        }
    }

    /* ── 4. LEAVE SIGNATORIES (Form 6 Section 7) ───────────── */
    if ($entity === 'leave_signatories') {
        if ($action === 'toggle') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid signatory ID is required.']);
            }
            $isActive = !empty($input['is_active']) ? 1 : 0;

            $pdo->beginTransaction();
            $rowStmt = $pdo->prepare('SELECT template_type, slot_code FROM leave_signatories WHERE signatory_id = ? FOR UPDATE');
            $rowStmt->execute([$id]);
            $existing = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                $pdo->rollBack();
                ref_send_json(404, ['success' => false, 'message' => 'Signatory record not found.']);
            }

            if ($isActive === 1) {
                $deact = $pdo->prepare('UPDATE leave_signatories SET is_active = 0 WHERE template_type = ? AND slot_code = ? AND signatory_id <> ?');
                $deact->execute([$existing['template_type'], $existing['slot_code'], $id]);
            }
            $upd = $pdo->prepare('UPDATE leave_signatories SET is_active = ? WHERE signatory_id = ?');
            $upd->execute([$isActive, $id]);
            $pdo->commit();

            ref_send_json(200, [
                'success' => true,
                'message' => $isActive ? 'Signatory set as active for this Form 6 slot.' : 'Signatory deactivated.',
                'data'    => ref_fetch_leave_signatories($pdo),
            ]);
        }

        if ($action === 'create' || $action === 'update') {
            if ($action === 'update' && $id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid signatory ID is required.']);
            }

            $templateType = strtoupper(trim((string) ($input['template_type'] ?? '')));
            $slotCode     = strtoupper(trim((string) ($input['slot_code'] ?? '')));
            $sigName      = preg_replace('/\s+/', ' ', trim((string) ($input['signatory_name'] ?? '')));
            $sigPosition  = trim((string) ($input['signatory_position'] ?? ''));
            $isActive     = array_key_exists('is_active', $input) ? (!empty($input['is_active']) ? 1 : 0) : 1;

            if (!in_array($templateType, ['REGULAR', 'SCHOOL_HEAD'], true)) {
                ref_send_json(422, ['success' => false, 'message' => 'Template type must be REGULAR or SCHOOL_HEAD.']);
            }
            if (!in_array($slotCode, ['7A', '7B', '7C'], true)) {
                ref_send_json(422, ['success' => false, 'message' => 'Slot code must be 7A, 7B, or 7C.']);
            }
            if ($sigName === '' || strlen($sigName) > 150) {
                ref_send_json(422, ['success' => false, 'message' => 'Signatory name is required (max 150 characters).']);
            }
            if ($sigPosition === '' || strlen($sigPosition) > 255) {
                ref_send_json(422, ['success' => false, 'message' => 'Signatory position/title is required (max 255 characters).']);
            }

            $pdo->beginTransaction();
            if ($isActive === 1) {
                if ($action === 'create') {
                    $deact = $pdo->prepare('UPDATE leave_signatories SET is_active = 0 WHERE template_type = ? AND slot_code = ?');
                    $deact->execute([$templateType, $slotCode]);
                } else {
                    $deact = $pdo->prepare('UPDATE leave_signatories SET is_active = 0 WHERE template_type = ? AND slot_code = ? AND signatory_id <> ?');
                    $deact->execute([$templateType, $slotCode, $id]);
                }
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare('
                    INSERT INTO leave_signatories (template_type, slot_code, signatory_name, signatory_position, is_active)
                    VALUES (?, ?, ?, ?, ?)
                ');
                $stmt->execute([$templateType, $slotCode, $sigName, $sigPosition, $isActive]);
                $pdo->commit();
                ref_send_json(201, [
                    'success' => true,
                    'message' => 'Signatory added successfully.',
                    'data'    => ref_fetch_leave_signatories($pdo),
                ]);
            } else {
                $stmt = $pdo->prepare('
                    UPDATE leave_signatories
                    SET template_type = ?, slot_code = ?, signatory_name = ?, signatory_position = ?, is_active = ?
                    WHERE signatory_id = ?
                ');
                $stmt->execute([$templateType, $slotCode, $sigName, $sigPosition, $isActive, $id]);
                $pdo->commit();
                ref_send_json(200, [
                    'success' => true,
                    'message' => 'Signatory updated successfully.',
                    'data'    => ref_fetch_leave_signatories($pdo),
                ]);
            }
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid signatory ID is required.']);
            }
            $del = $pdo->prepare('DELETE FROM leave_signatories WHERE signatory_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Signatory deleted successfully.',
                'data'    => ref_fetch_leave_signatories($pdo),
            ]);
        }
    }

    /* ── 5. SERVICE CREDIT TYPES ───────────────────────────── */
    if ($entity === 'service_credit_types') {
        if ($action === 'create' || $action === 'update') {
            if ($action === 'update' && $id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid service credit type ID is required.']);
            }
            $name = persys_normalize_title((string) ($input['credit_type_name'] ?? ''));
            if ($name === '' || strlen($name) > 50) {
                ref_send_json(422, ['success' => false, 'message' => 'Service credit type name is required (max 50 characters).']);
            }

            $dupSql = $action === 'create'
                ? 'SELECT 1 FROM service_credit_types WHERE LOWER(credit_type_name) = LOWER(?) LIMIT 1'
                : 'SELECT 1 FROM service_credit_types WHERE LOWER(credit_type_name) = LOWER(?) AND credit_type_id <> ? LIMIT 1';
            $dup = $pdo->prepare($dupSql);
            $dup->execute($action === 'create' ? [$name] : [$name, $id]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'That service credit type already exists.']);
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare('INSERT INTO service_credit_types (credit_type_name) VALUES (?)');
                $stmt->execute([$name]);
                ref_send_json(201, [
                    'success' => true,
                    'message' => 'Service credit type added successfully.',
                    'data'    => ref_fetch_service_credit_types($pdo),
                ]);
            } else {
                $stmt = $pdo->prepare('UPDATE service_credit_types SET credit_type_name = ? WHERE credit_type_id = ?');
                $stmt->execute([$name, $id]);
                ref_send_json(200, [
                    'success' => true,
                    'message' => 'Service credit type updated successfully.',
                    'data'    => ref_fetch_service_credit_types($pdo),
                ]);
            }
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid service credit type ID is required.']);
            }
            if (in_array($id, [1, 2, 3], true)) {
                ref_send_json(409, ['success' => false, 'message' => 'Core service credit types (Local, National, Wellness) cannot be deleted.']);
            }

            $lrStmt = $pdo->prepare('SELECT COUNT(*) FROM leave_requests WHERE credit_type_id = ?');
            $lrStmt->execute([$id]);
            $txStmt = $pdo->prepare('SELECT COUNT(*) FROM service_credit_transactions WHERE credit_type_id = ?');
            $txStmt->execute([$id]);

            if ((int) $lrStmt->fetchColumn() > 0 || (int) $txStmt->fetchColumn() > 0) {
                ref_send_json(409, ['success' => false, 'message' => 'Cannot delete this service credit type because existing leave requests or credit transactions reference it.']);
            }

            $del = $pdo->prepare('DELETE FROM service_credit_types WHERE credit_type_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Service credit type deleted successfully.',
                'data'    => ref_fetch_service_credit_types($pdo),
            ]);
        }
    }

    /* ── 6. ACTIVITIES ─────────────────────────────────────── */
    if ($entity === 'activities') {
        if ($action === 'toggle') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid activity ID is required.']);
            }
            $isActive = !empty($input['is_active']) ? 1 : 0;
            $stmt = $pdo->prepare('UPDATE activities SET is_active = ? WHERE activity_id = ?');
            $stmt->execute([$isActive, $id]);
            ref_send_json(200, [
                'success' => true,
                'message' => $isActive ? 'Activity activated.' : 'Activity deactivated.',
                'data'    => ref_fetch_activities($pdo),
            ]);
        }

        if ($action === 'create' || $action === 'update') {
            if ($action === 'update' && $id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid activity ID is required.']);
            }
            $name = persys_normalize_title((string) ($input['activity_name'] ?? ''));
            $desc = trim((string) ($input['description'] ?? ''));
            $isActive = array_key_exists('is_active', $input) ? (!empty($input['is_active']) ? 1 : 0) : 1;

            if ($name === '' || strlen($name) > 150) {
                ref_send_json(422, ['success' => false, 'message' => 'Activity name is required (max 150 characters).']);
            }

            $dupSql = $action === 'create'
                ? 'SELECT 1 FROM activities WHERE LOWER(activity_name) = LOWER(?) LIMIT 1'
                : 'SELECT 1 FROM activities WHERE LOWER(activity_name) = LOWER(?) AND activity_id <> ? LIMIT 1';
            $dup = $pdo->prepare($dupSql);
            $dup->execute($action === 'create' ? [$name] : [$name, $id]);
            if ($dup->fetchColumn()) {
                ref_send_json(409, ['success' => false, 'message' => 'That activity name already exists.']);
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare('INSERT INTO activities (activity_name, description, is_active) VALUES (?, ?, ?)');
                $stmt->execute([$name, $desc !== '' ? $desc : null, $isActive]);
                ref_send_json(201, [
                    'success' => true,
                    'message' => 'Activity added successfully.',
                    'data'    => ref_fetch_activities($pdo),
                ]);
            } else {
                $stmt = $pdo->prepare('UPDATE activities SET activity_name = ?, description = ?, is_active = ? WHERE activity_id = ?');
                $stmt->execute([$name, $desc !== '' ? $desc : null, $isActive, $id]);
                ref_send_json(200, [
                    'success' => true,
                    'message' => 'Activity updated successfully.',
                    'data'    => ref_fetch_activities($pdo),
                ]);
            }
        }

        if ($action === 'delete') {
            if ($id <= 0) {
                ref_send_json(422, ['success' => false, 'message' => 'Valid activity ID is required.']);
            }
            if (ref_column_exists($pdo, 'service_credit_transactions', 'activity_id')) {
                $useStmt = $pdo->prepare('SELECT COUNT(*) FROM service_credit_transactions WHERE activity_id = ?');
                $useStmt->execute([$id]);
                if ((int) $useStmt->fetchColumn() > 0) {
                    ref_send_json(409, ['success' => false, 'message' => 'Cannot delete this activity because existing service credit transactions reference it. Deactivate it instead.']);
                }
            }

            $del = $pdo->prepare('DELETE FROM activities WHERE activity_id = ?');
            $del->execute([$id]);
            ref_send_json(200, [
                'success' => true,
                'message' => 'Activity deleted successfully.',
                'data'    => ref_fetch_activities($pdo),
            ]);
        }
    }

    ref_send_json(400, ['success' => false, 'message' => 'Invalid request.']);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('PERSYS referenceData DB error: ' . $e->getMessage());
    if ((string) $e->getCode() === '23000') {
        ref_send_json(409, [
            'success' => false,
            'message' => 'This entry conflicts with an existing record or is referenced by other data.',
        ]);
    }
    ref_send_json(500, ['success' => false, 'message' => 'A database error occurred while managing reference data.']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('PERSYS referenceData error: ' . $e->getMessage());
    ref_send_json(500, ['success' => false, 'message' => 'An unexpected error occurred.']);
}
