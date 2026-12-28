<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_user_profile_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_user_profile_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Verify the session and current account status in MySQL.
    if (!is_logged_in()) {
        send_user_profile_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the user view (regular users, or an admin switched to user view).
    require_view_json(VIEW_USER);

    $pdo = db();

    // Read the profile from the logged-in account itself. An admin in user
    // view has no separate Teaching/Non-Teaching account anymore, so we no
    // longer require a role 2/3 account row.
    $stmt = $pdo->prepare("
        SELECT
            e.employee_id,
            e.employee_number,
            e.last_name,
            e.first_name,
            e.middle_name,
            e.plantilla_item_number,
            e.sex,
            e.position_id,
            p.position_name AS position,
            e.salary_grade,
            e.step_increment,
            e.date_original_appointment,
            e.date_last_promotion,
            e.deped_email,
            a.username
        FROM employees e
        LEFT JOIN positions p
            ON p.position_id = e.position_id
        INNER JOIN accounts a
            ON a.employee_id = e.employee_id
        WHERE e.employee_id = ?
          AND a.account_id = ?
          AND a.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([(int) $_SESSION['employee_id'], (int) $_SESSION['account_id']]);
    $profile = $stmt->fetch();

    if ($profile) {
        $profile['role_name'] = display_role_name();
    }

    if (!$profile) {
        send_user_profile_json(404, [
            'success' => false,
            'message' => 'User profile not found.'
        ]);
    }

    $mediaMeta = get_account_media_meta($pdo, (int) $_SESSION['account_id']);

    // Never return password hashes or passwords from a profile API.
    send_user_profile_json(200, [
        'success' => true,
        'data' => [
            'profile' => [
                'employee_number'           => $profile['employee_number'],
                'last_name'                 => $profile['last_name'],
                'first_name'                => $profile['first_name'],
                'middle_name'               => $profile['middle_name'],
                'plantilla_item_number'     => $profile['plantilla_item_number'],
                'sex'                       => $profile['sex'] ?? null,
                'position_id'               => isset($profile['position_id']) ? (int) $profile['position_id'] : null,
                'position'                  => $profile['position'],
                'salary_grade'              => $profile['salary_grade'],
                'step_increment'            => $profile['step_increment'],
                'date_original_appointment' => $profile['date_original_appointment'],
                'date_last_promotion'       => $profile['date_last_promotion'],
                'deped_email'               => $profile['deped_email'],
                'username'                  => $profile['username'],
                'role_name'                 => $profile['role_name'],
                'has_profile_picture'       => $mediaMeta['has_profile_picture'],
                'has_profile_banner'        => $mediaMeta['has_profile_banner'],
                'media_version'             => $mediaMeta['media_version'],
            ]
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS user profile API error: ' . $e->getMessage());

    send_user_profile_json(500, [
        'success' => false,
        'message' => 'Unable to load profile information.'
    ]);
}
