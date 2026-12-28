<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

//role id must 1
define('ADMIN_ROLE_ID', 1);
define('USER_TEACHING_ROLE_ID', 2);
define('USER_NONTEACHING_ROLE_ID', 3);

// ============================================================
// AUTH & PASSWORD CONFIGURATION (Easy to update in one place)
// ============================================================
if (!defined('PERSYS_MIN_PASSWORD_LENGTH')) {
    define('PERSYS_MIN_PASSWORD_LENGTH', 6);
}
if (!defined('PERSYS_REMEMBER_LOGIN_COOKIE')) {
    define('PERSYS_REMEMBER_LOGIN_COOKIE', 'persys_saved_login');
}
if (!defined('PERSYS_REMEMBER_LOGIN_DAYS')) {
    define('PERSYS_REMEMBER_LOGIN_DAYS', 30);
}
if (!defined('PERSYS_TEMP_PASSWORD_DAYS')) {
    define('PERSYS_TEMP_PASSWORD_DAYS', 7);
}

/*
 * session.php — everything about the login SESSION lives here.
 *
 * A "session" lets the server remember who you are between page loads. PHP
 * stores your data on the server and gives the browser a cookie with a
 * session id. On every request the browser sends that cookie back, and PHP
 * loads your $_SESSION data again.
 */

/**
 * Start the session with safe cookie settings.
 * Call this at the top of every page that uses $_SESSION.
 */
function start_app_session(): void
{
    // Already started earlier in this request? Do nothing.
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Keep the session data alive on the server for the same length of time
    // as the cookie below.
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);

    // Control the session cookie the browser stores.
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,  // how long the cookie survives
        'path'     => '/',               // valid for the whole site
        // Only send over HTTPS when the connection is actually HTTPS.
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,              // JavaScript cannot read the cookie
        'samesite' => 'Lax',             // basic protection against CSRF
    ]);

    session_start();
}

/**
 * Is someone logged in right now?
 */

/**
 * Verify that the current PHP session still matches
 * an active account in the PERSYS database.
 *
 * Returns false and destroys the session when the
 * account is no longer authorized.
 *
 * Database failures are allowed to propagate so APIs
 * can return HTTP 500 instead of treating them as logout.
 */
function validate_account_session(): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        start_app_session();
    }

    if (!isset(
        $_SESSION['account_id'],
        $_SESSION['employee_id'],
        $_SESSION['role_id'],
        $_SESSION['role_name'],
        $_SESSION['username']
    )) {
        return false;
    }

    $accountId = (int) $_SESSION['account_id'];

    if ($accountId <= 0) {
        logout_session();
        return false;
    }

    $stmt = db()->prepare("
        SELECT
            a.account_id,
            a.employee_id,
            a.role_id,
            a.username,
            a.is_active,
            p.position_name AS position,
            e.personnel_type,
            r.role_name
        FROM accounts a
        INNER JOIN employees e
            ON e.employee_id = a.employee_id
        LEFT JOIN positions p
            ON p.position_id = e.position_id
        INNER JOIN roles r
            ON r.role_id = a.role_id
        WHERE a.account_id = ?
        LIMIT 1
    ");

    $stmt->execute([$accountId]);
    $account = $stmt->fetch();

    if (!$account || (int) $account['is_active'] !== 1) {
        logout_session();
        return false;
    }

    // Detect changes to the employee/account relationship.
    if (
        (int) $account['employee_id'] !==
        (int) $_SESSION['employee_id']
    ) {
        logout_session();
        return false;
    }

    // Reject unknown roles.
    if (!in_array((int) $account['role_id'], [
        ADMIN_ROLE_ID,
        USER_TEACHING_ROLE_ID,
        USER_NONTEACHING_ROLE_ID
    ], true)) {
        logout_session();
        return false;
    }

    // Sync role changes (e.g., promoted to Admin or demoted to User) live.
    if ((int) $account['role_id'] !== (int) $_SESSION['role_id']) {
        $_SESSION['role_id'] = (int) $account['role_id'];
        $_SESSION['role_name'] = $account['role_name'];
        // Clamp active_view so demoted users cannot stay in admin view.
        get_active_view();
    }

    // Keep non-security display information current.
    $_SESSION['username'] = $account['username'];
    $_SESSION['role_name'] = $account['role_name'];
    $_SESSION['position'] = trim((string) ($account['position'] ?? ''));
    $_SESSION['personnel_type'] = trim((string) ($account['personnel_type'] ?? ''));

    return true;
}

/* ============================================================
 * .ENV READER & PRINCIPAL ("SUPER ADMIN") FEATURE FLAGS
 * ============================================================ */

/**
 * Load environment variables from PERSYS-BACKEND/.env and system env.
 *
 * @return array<string, string>
 */
function session_load_dotenv(): array
{
    static $env = null;
    if ($env !== null) {
        return $env;
    }

    $env = [];
    $envPath = __DIR__ . '/.env';

    if (is_file($envPath) && is_readable($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                $pos = strpos($trimmed, '=');
                if ($pos === false) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $pos));
                $val = trim(substr($trimmed, $pos + 1));
                if (
                    strlen($val) >= 2 &&
                    (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                     ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
                ) {
                    $val = substr($val, 1, -1);
                }
                if ($key !== '') {
                    $env[$key] = $val;
                }
            }
        }
    }

    return $env;
}

function session_env(string $key, string $default = ''): string
{
    $sysVal = getenv($key);
    if ($sysVal !== false && trim((string) $sysVal) !== '') {
        return trim((string) $sysVal);
    }
    if (isset($_ENV[$key]) && trim((string) $_ENV[$key]) !== '') {
        return trim((string) $_ENV[$key]);
    }
    $dotenv = session_load_dotenv();
    if (isset($dotenv[$key]) && trim($dotenv[$key]) !== '') {
        return trim($dotenv[$key]);
    }
    return $default;
}

function session_env_bool(string $key, bool $default): bool
{
    $raw = strtolower(session_env($key, $default ? 'true' : 'false'));
    if (in_array($raw, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($raw, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }
    return $default;
}

/**
 * Return the logged-in employee's position string (from session or DB).
 */
function current_employee_position(): string
{
    if (isset($_SESSION['position']) && is_string($_SESSION['position'])) {
        return trim($_SESSION['position']);
    }

    $empId = (int) ($_SESSION['employee_id'] ?? 0);
    if ($empId <= 0) {
        return '';
    }

    try {
        $stmt = db()->prepare('
            SELECT p.position_name
            FROM employees e
            LEFT JOIN positions p ON p.position_id = e.position_id
            WHERE e.employee_id = ?
            LIMIT 1
        ');
        $stmt->execute([$empId]);
        $pos = trim((string) ($stmt->fetchColumn() ?: ''));
        $_SESSION['position'] = $pos;
        return $pos;
    } catch (Throwable $ignore) {
        return '';
    }
}

/**
 * Determine whether the currently logged-in account is an Admin whose position
 * contains PRINCIPAL_POSITION_KEYWORD (default: "Principal") while
 * PRINCIPAL_RESTRICTIONS_ENABLED is true.
 */
function is_principal_admin(): bool
{
    if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID) {
        return false;
    }

    if (!session_env_bool('PRINCIPAL_RESTRICTIONS_ENABLED', true)) {
        return false;
    }

    $keyword = session_env('PRINCIPAL_POSITION_KEYWORD', 'Principal');
    if ($keyword === '') {
        return false;
    }

    $position = current_employee_position();
    return $position !== '' && stripos($position, $keyword) !== false;
}

/**
 * Return the full set of computed feature flags for the current Admin/Principal session.
 * For regular Admins (not Principal), all Admin capabilities are enabled and Principal-specific
 * overrides are false.
 *
 * @return array<string, mixed>
 */
function get_principal_feature_flags(): array
{
    $isPrincipal = is_principal_admin();

    if (!$isPrincipal) {
        return [
            'is_principal'                => false,
            'sidebar_role_label'          => (string) ($_SESSION['role_name'] ?? 'Admin'),
            'can_switch_account'          => can_switch_view(),
            'can_view_history_tab'        => true,
            'use_personal_dashboard'      => false,
            'profile_media_only'          => false,
            'can_edit_employees'          => true,
            'can_view_accounts_subtab'    => true,
            'can_upload_service_credits'  => true,
            'personal_leave_request_mode' => false,
            'show_records_in_reports'     => false,
        ];
    }

    return [
        'is_principal'                => true,
        'sidebar_role_label'          => session_env('PRINCIPAL_SIDEBAR_ROLE_LABEL', 'Principal'),
        'can_switch_account'          => session_env_bool('PRINCIPAL_CAN_SWITCH_ACCOUNT', false),
        'can_view_history_tab'        => session_env_bool('PRINCIPAL_CAN_VIEW_HISTORY_TAB', false),
        'use_personal_dashboard'      => session_env_bool('PRINCIPAL_USE_PERSONAL_DASHBOARD', true),
        'profile_media_only'          => session_env_bool('PRINCIPAL_PROFILE_MEDIA_ONLY', true),
        'can_edit_employees'          => session_env_bool('PRINCIPAL_CAN_EDIT_EMPLOYEES', false),
        'can_view_accounts_subtab'    => session_env_bool('PRINCIPAL_CAN_VIEW_ACCOUNTS_SUBTAB', false),
        'can_upload_service_credits'  => session_env_bool('PRINCIPAL_CAN_UPLOAD_SERVICE_CREDITS', false),
        'personal_leave_request_mode' => session_env_bool('PRINCIPAL_PERSONAL_LEAVE_REQUEST_MODE', true),
        'show_records_in_reports'     => session_env_bool('PRINCIPAL_SHOW_RECORDS_IN_REPORTS', true),
    ];
}

/**
 * Guard helper for backend Admin endpoints that can be turned off for the Principal via .env.
 */
function require_principal_feature_json(string $featureKey, string $deniedMessage = 'This action is disabled for your account.'): void
{
    if (!is_principal_admin()) {
        return;
    }

    $flags = get_principal_feature_flags();
    if (empty($flags[$featureKey])) {
        session_guard_json(403, [
            'success' => false,
            'message' => $deniedMessage
        ]);
    }
}

/**
 * Check whether the current session belongs to
 * a currently authorized PERSYS account.
 */
function is_logged_in(): bool
{
    // Cache a successful check for the rest of this request so guards
    // that call is_logged_in() more than once only hit MySQL once.
    static $validated = false;

    if ($validated && isset($_SESSION['account_id'])) {
        return true;
    }

    $validated = validate_account_session();

    return $validated;
}

/* ============================================================
 * ACTIVE VIEW (Switch Account)
 * ------------------------------------------------------------
 * role_id says WHO the account is. active_view says WHICH SIDE
 * of the system the account is using right now.
 *
 *   Admin (role 1)            -> may use 'admin' or 'user'
 *   Teaching / Non-Teaching   -> may only use 'user'
 *
 * Guards check the active view, so an admin can switch to their
 * own user side without a second account, while regular users
 * can still never reach the admin side.
 * ============================================================ */

define('VIEW_ADMIN', 'admin');
define('VIEW_USER', 'user');

/**
 * Views the logged-in account is allowed to use.
 *
 * @return string[]
 */
function allowed_views(): array
{
    $roleId = (int) ($_SESSION['role_id'] ?? 0);

    if ($roleId === ADMIN_ROLE_ID) {
        return [VIEW_ADMIN, VIEW_USER];
    }

    if ($roleId === USER_TEACHING_ROLE_ID || $roleId === USER_NONTEACHING_ROLE_ID) {
        return [VIEW_USER];
    }

    return [];
}

/**
 * Can this account switch between views?
 */
function can_switch_view(): bool
{
    if (is_principal_admin() && !session_env_bool('PRINCIPAL_CAN_SWITCH_ACCOUNT', false)) {
        return false;
    }

    return count(allowed_views()) > 1;
}

/**
 * The view currently in use. Falls back to the account's first
 * allowed view if the session value is missing or not allowed.
 */
function get_active_view(): string
{
    $allowed = allowed_views();
    $view = (string) ($_SESSION['active_view'] ?? '');

    if (!in_array($view, $allowed, true)) {
        $view = $allowed[0] ?? VIEW_USER;
        $_SESSION['active_view'] = $view;
    }

    return $view;
}

function is_active_view(string $view): bool
{
    return get_active_view() === $view;
}

/**
 * Frontend dashboard for a view. Uses the same local XAMPP prefix
 * as login.php; the frontend strips it for online deployment.
 */
function view_dashboard_path(string $view): string
{
    return $view === VIEW_ADMIN
        ? '/PERSYS-FRONTEND/Pages/Admin/adminDashboard.html'
        : '/PERSYS-FRONTEND/Pages/Users/userDashboard.html';
}

/**
 * The view an admin used last (accounts.last_active_view).
 * Returns 'admin' if the column doesn't exist yet or on error.
 */
function load_last_active_view(int $accountId): string
{
    try {
        $stmt = db()->prepare(
            'SELECT last_active_view FROM accounts WHERE account_id = ? LIMIT 1'
        );
        $stmt->execute([$accountId]);
        $view = (string) $stmt->fetchColumn();

        return in_array($view, [VIEW_ADMIN, VIEW_USER], true) ? $view : VIEW_ADMIN;
    } catch (PDOException $e) {
        // Most likely the migration has not been run yet.
        error_log('PERSYS last_active_view read skipped: ' . $e->getMessage());
        return VIEW_ADMIN;
    }
}

/**
 * Remember the view for the next login. Never fatal.
 */
function save_last_active_view(int $accountId, string $view): void
{
    try {
        $stmt = db()->prepare(
            'UPDATE accounts SET last_active_view = ? WHERE account_id = ?'
        );
        $stmt->execute([$view, $accountId]);
    } catch (PDOException $e) {
        error_log('PERSYS last_active_view save skipped: ' . $e->getMessage());
    }
}

/**
 * Initial view right after login.
 */
function initial_view_for_login(int $accountId, int $roleId): string
{
    return $roleId === ADMIN_ROLE_ID
        ? load_last_active_view($accountId)
        : VIEW_USER;
}

/**
 * Personnel type (Teaching / Non-Teaching) of the logged-in employee.
 */
function current_personnel_type(): ?string
{
    static $cache = null;

    if ($cache !== null) {
        return $cache ?: null;
    }

    $stmt = db()->prepare(
        'SELECT personnel_type FROM employees WHERE employee_id = ? LIMIT 1'
    );
    $stmt->execute([(int) ($_SESSION['employee_id'] ?? 0)]);
    $cache = (string) ($stmt->fetchColumn() ?: '');

    return $cache ?: null;
}

/**
 * Role label to show in the UI for the active view.
 * - Principal in admin view is shown as "Principal" (configurable via PRINCIPAL_SIDEBAR_ROLE_LABEL).
 * - An admin in user view is shown as their personnel type.
 */
function display_role_name(): string
{
    if (
        (int) ($_SESSION['role_id'] ?? 0) === ADMIN_ROLE_ID &&
        get_active_view() === VIEW_USER
    ) {
        return current_personnel_type() ?? (string) ($_SESSION['role_name'] ?? '');
    }

    if (is_principal_admin()) {
        return session_env('PRINCIPAL_SIDEBAR_ROLE_LABEL', 'Principal');
    }

    return (string) ($_SESSION['role_name'] ?? '');
}

/**
 * Send a JSON error from a guard and stop.
 */
function session_guard_json(int $status, array $data): never
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }

    http_response_code($status);
    echo json_encode($data);
    exit;
}

/**
 * API guard: require a logged-in account that is currently using
 * $view ('admin' or 'user').
 *
 *  - Not logged in                    -> 401
 *  - Allowed the view, but using the
 *    other one (admin in user view)   -> 403 + code WRONG_VIEW + redirect
 *  - Never allowed (user -> admin)    -> 403
 */
function require_view_json(string $view): void
{
    if (!is_logged_in()) {
        session_guard_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $active = get_active_view();

    if ($active === $view) {
        return;
    }

    // Allow a Principal in Admin view (or any Admin calling personal user endpoints for their own employee_id)
    // to access VIEW_USER personal endpoints (dashboard, serviceCredits, request) without WRONG_VIEW 403.
    if ($view === VIEW_USER && (int) ($_SESSION['role_id'] ?? 0) === ADMIN_ROLE_ID && is_principal_admin()) {
        return;
    }

    $body = [
        'success' => false,
        'message' => $view === VIEW_ADMIN
            ? 'Administrator access is required.'
            : 'Access restricted to personnel accounts.'
    ];

    if (in_array($view, allowed_views(), true)) {
        $body['message']     = 'You are currently using the ' . $active . ' view. Switch accounts to continue.';
        $body['code']        = 'WRONG_VIEW';
        $body['active_view'] = $active;
        $body['redirect']    = view_dashboard_path($active);
    }

    session_guard_json(403, $body);
}



function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: /PERSYS/index.php');
        exit;
    }
}
/**
 * Guard a page: if the visitor is NOT logged in, send them to the login
 * page and stop. Call this at the top of pages that need a login.
 */
//employees cannot access it. only admins
//ADMIN ONLY
// Used by JSON APIs (saveMasterFile.php, uploadMasterFile.php).
// Requires the admin view, not just the admin role.
function require_admin(): void
{
    require_view_json(VIEW_ADMIN);
}
//USER VIEW ONLY (regular users, or an admin switched to user view)
function require_user(): void
{
    require_view_json(VIEW_USER);
}

/**
 * Log the user out: wipe the data, delete the cookie, destroy the session.
 */
function logout_session(): void
{
    // 1. Empty the server-side data.
    $_SESSION = [];

    // 2. Tell the browser to delete the session cookie (set it to expire in
    //    the past).
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'] ?? '',
            $params['secure'],
            $params['httponly']
        );
    }

    // 3. Destroy the session on the server.
    session_destroy();
}

/**
 * Save or clear the "Remember me" login identifier cookie.
 * Controlled by PERSYS_REMEMBER_LOGIN_COOKIE and PERSYS_REMEMBER_LOGIN_DAYS.
 */
function apply_remember_login_cookie(bool $remember, string $loginValue): void
{
    $isSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $trimmed  = trim($loginValue);

    if ($remember && $trimmed !== '') {
        $expires = time() + (60 * 60 * 24 * PERSYS_REMEMBER_LOGIN_DAYS);
        setcookie(PERSYS_REMEMBER_LOGIN_COOKIE, $trimmed, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => $isSecure,
            'httponly' => false, // Readable by index.html login form JS
            'samesite' => 'Lax',
        ]);
    } else {
        setcookie(PERSYS_REMEMBER_LOGIN_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $isSecure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}

/**
 * Idempotently ensure `accounts.temp_password_expires_at` exists.
 * Existing accounts remain NULL (never expire).
 */
function ensure_temp_password_column(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'accounts'
              AND COLUMN_NAME = 'temp_password_expires_at'
            LIMIT 1
        ");
        if (!$stmt || !$stmt->fetchColumn()) {
            $pdo->exec("
                ALTER TABLE `accounts`
                ADD COLUMN `temp_password_expires_at` DATETIME NULL DEFAULT NULL
            ");
        }
        $checked = true;
    } catch (Throwable $e) {
        error_log('PERSYS ensure_temp_password_column warning: ' . $e->getMessage());
    }
}

/* ============================================================
 * SHARED CASE NORMALIZATION & STRICT FORMAT VALIDATION HELPERS
 * ============================================================ */

/**
 * Normalize an employee's name to uniform ALL CAPS (Unicode-safe) for `employees` table.
 * Examples:
 *   "cHe"          -> "CHE"
 *   "cherry-lyn"   -> "CHERRY-LYN"
 *   "ma. grecel"   -> "MA. GRECEL"
 *   "añonuevo"     -> "AÑONUEVO"
 */
function persys_normalize_employee_name(string $value): string
{
    $cleaned = preg_replace('/\s+/', ' ', trim($value));
    if ($cleaned === null || $cleaned === '') {
        return '';
    }
    if (function_exists('mb_strtoupper')) {
        return mb_strtoupper($cleaned, 'UTF-8');
    }
    return strtoupper($cleaned);
}

/**
 * Normalize a person's name to clean Title Case (Unicode-safe).
 * Examples:
 *   "cHe"          -> "Che"
 *   "cherry-lyn"   -> "Cherry-Lyn"
 *   "ma. grecel"   -> "Ma. Grecel"
 *   "AÑONUEVO"     -> "Añonuevo"
 */
function persys_normalize_person_name(string $value): string
{
    $cleaned = preg_replace('/\s+/', ' ', trim($value));
    if ($cleaned === null || $cleaned === '') {
        return '';
    }
    if (function_exists('mb_convert_case')) {
        return mb_convert_case($cleaned, MB_CASE_TITLE, 'UTF-8');
    }
    return ucwords(strtolower($cleaned));
}

/**
 * Normalize a title/label (roles, leave types, activities, custom positions)
 * to consistent Title Case while preserving uppercase acronyms (e.g. VAWC, OIC, CESO)
 * and Roman numerals (I–VI).
 */
function persys_normalize_title(string $value): string
{
    $cleaned = preg_replace('/\s+/', ' ', trim($value));
    if ($cleaned === null || $cleaned === '') {
        return '';
    }

    $acronyms = ['VAWC', 'OIC', 'CESO', 'DEPED', 'CSC', 'HR', 'IT', 'ICT', 'SHS', 'JHS'];
    $romans   = ['I', 'II', 'III', 'IV', 'V', 'VI'];

    $tokens = explode(' ', $cleaned);
    $out = [];
    foreach ($tokens as $tok) {
        $upper = strtoupper($tok);
        if (in_array($upper, $acronyms, true) || in_array($upper, $romans, true)) {
            $out[] = $upper;
            continue;
        }
        // Handle slash-separated or hyphenated words (e.g. "Mandatory/Forced", "Non-Teaching")
        $parts = preg_split('/([\/\-()])/', $tok, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            $out[] = persys_normalize_person_name($tok);
            continue;
        }
        $rebuilt = '';
        foreach ($parts as $p) {
            if ($p === '' || in_array($p, ['/', '-', '(', ')'], true)) {
                $rebuilt .= $p;
                continue;
            }
            $pUp = strtoupper($p);
            if (in_array($pUp, $acronyms, true) || in_array($pUp, $romans, true)) {
                $rebuilt .= $pUp;
            } else {
                $rebuilt .= persys_normalize_person_name($p);
            }
        }
        $out[] = $rebuilt;
    }

    return implode(' ', $out);
}

/**
 * Normalize an email address to lowercase trimmed format.
 */
function persys_normalize_email(string $value): string
{
    return strtolower(trim($value));
}

/**
 * Validate and normalize `sex` ('Male' or 'Female').
 *
 * @return array{ok: bool, value?: string, error?: string}
 */
function persys_validate_sex(string $raw): array
{
    $norm = strtolower(trim($raw));
    if ($norm === 'male' || $norm === 'm') {
        return ['ok' => true, 'value' => 'Male'];
    }
    if ($norm === 'female' || $norm === 'f') {
        return ['ok' => true, 'value' => 'Female'];
    }
    return ['ok' => false, 'error' => 'Sex must be Male or Female.'];
}

/**
 * Validate Employee Number: strictly 7 digits (`0000000`).
 *
 * @return array{ok: bool, value?: string, error?: string}
 */
function persys_validate_employee_number(string $raw): array
{
    $cleaned = trim($raw);
    if (!preg_match('/^\d{7}$/', $cleaned)) {
        return [
            'ok'    => false,
            'error' => 'Employee number must be exactly 7 digits (0000000 format, e.g. 5499857).',
        ];
    }
    return ['ok' => true, 'value' => $cleaned];
}

/**
 * Validate & normalize Plantilla Item Number to uppercase:
 *   OSEC-DECSB-<PLANTILLA_CODE>-000000-<YYYY>
 * Strictly requires a hyphen after OSEC-DECSB and an exact match with the selected position's plantilla_code.
 *
 * @return array{ok: bool, value?: string, error?: string}
 */
function persys_validate_plantilla_number(string $raw, string $expectedCode): array
{
    $normalized = strtoupper(trim($raw));
    $code       = strtoupper(trim($expectedCode));

    if ($code === '') {
        return [
            'ok'    => false,
            'error' => 'Selected position does not have a Plantilla Position Code configured in Reference Data.',
        ];
    }

    $pattern = '/^OSEC-DECSB-' . preg_quote($code, '/') . '-\d{6}-(19|20)\d{2}$/';
    if (!preg_match($pattern, $normalized)) {
        return [
            'ok'    => false,
            'error' => sprintf(
                'Plantilla item number must follow OSEC-DECSB-%s-000000-YYYY format (e.g. OSEC-DECSB-%s-270001-2026).',
                $code,
                $code
            ),
        ];
    }

    return ['ok' => true, 'value' => $normalized];
}


