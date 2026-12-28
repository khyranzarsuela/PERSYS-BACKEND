<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_profile_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_profile_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}


start_app_session();

try {
    // Verify that the session belongs to an active account.
    if (!is_logged_in()) {
        send_profile_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can access this endpoint.
    require_view_json(VIEW_ADMIN);

    $pdo = db();


    $stmt = $pdo->prepare("
        SELECT
            e.employee_id,
            e.employee_number,
            e.last_name,
            e.first_name,
            e.middle_name,
            e.personnel_type,
            e.sex,
            e.plantilla_item_number,
            e.position_id,
            p.position_name AS position,
            e.salary_grade,
            e.step_increment,
            e.date_original_appointment,
            e.date_last_promotion,
            e.deped_email,
            a.username,
            a.is_active,
            r.role_name
        FROM employees e
        LEFT JOIN positions p
            ON p.position_id = e.position_id
        INNER JOIN accounts a
            ON a.employee_id = e.employee_id
        INNER JOIN roles r
            ON r.role_id = a.role_id
        WHERE e.employee_id = ?
          AND a.account_id = ?
          AND a.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([(int) $_SESSION['employee_id'], (int) $_SESSION['account_id']]);
    $profile = $stmt->fetch();

    if (!$profile) {
        send_profile_json(404, [
            'success' => false,
            'message' => 'Administrator profile not found.'
        ]);
    }

    $mediaMeta = get_account_media_meta($pdo, (int) $_SESSION['account_id']);

    // Never return password hashes or passwords from a profile API.
    send_profile_json(200, [
        'success' => true,
        'data' => [
            'profile' => [
                'employee_number' => $profile['employee_number'],
                'last_name' => $profile['last_name'],
                'first_name' => $profile['first_name'],
                'middle_name' => $profile['middle_name'],
                'personnel_type' => $profile['personnel_type'],
                'sex' => $profile['sex'] ?? null,
                'plantilla_item_number' => $profile['plantilla_item_number'],
                'position_id' => isset($profile['position_id']) ? (int) $profile['position_id'] : null,
                'position' => $profile['position'],
                'salary_grade' => $profile['salary_grade'],
                'step_increment' => $profile['step_increment'],
                'date_original_appointment' => $profile['date_original_appointment'],
                'date_last_promotion' => $profile['date_last_promotion'],
                'deped_email' => $profile['deped_email'],
                'username' => $profile['username'],
                'role_name' => display_role_name(),
                'is_active' => (int) $profile['is_active'],
                'has_profile_picture' => $mediaMeta['has_profile_picture'],
                'has_profile_banner' => $mediaMeta['has_profile_banner'],
                'media_version' => $mediaMeta['media_version']
            ]
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS profile API error: ' . $e->getMessage());

    send_profile_json(500, [
        'success' => false,
        'message' => 'Unable to load profile information.'
    ]);
}
