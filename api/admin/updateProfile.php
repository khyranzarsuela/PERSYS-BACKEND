<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_update_profile_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function profile_validation_error(string $message): never
{
    send_update_profile_json(422, [
        'success' => false,
        'message' => $message
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    send_update_profile_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_update_profile_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can access this endpoint.
    require_view_json(VIEW_ADMIN);

    if (is_principal_admin() && !empty(get_principal_feature_flags()['profile_media_only'])) {
        send_update_profile_json(403, [
            'success' => false,
            'message' => 'For Principal accounts, only Profile Picture and Banner uploads are editable here. Please use "Request Edit Profile" on your Dashboard to request record changes.'
        ]);
    }

    $employeeId = (int) ($_SESSION['employee_id'] ?? 0);
    $accountId  = (int) ($_SESSION['account_id'] ?? 0);

    if ($employeeId < 1 || $accountId < 1) {
        send_update_profile_json(401, [
            'success' => false,
            'message' => 'Invalid session state. Please log in again.'
        ]);
    }

    $fields = [
        'employee_number',
        'last_name',
        'first_name',
        'middle_name',
        'plantilla_item_number',
        'position',
        'salary_grade',
        'step_increment',
        'date_original_appointment',
        'date_last_promotion',
        'deped_email',
        'username',
        'new_password',
        'confirm_password'
    ];

    $input = [];
    foreach ($fields as $field) {
        $val = $_POST[$field] ?? '';
        if (!is_string($val)) {
            profile_validation_error('Invalid input for ' . $field . '.');
        }
        $input[$field] = ($field === 'new_password' || $field === 'confirm_password')
            ? $val
            : trim($val);
    }

    $required = [
        'last_name'                 => 'Last Name',
        'first_name'                => 'First Name',
        'employee_number'           => 'Employee Number',
        'plantilla_item_number'     => 'Plantilla Item Number',
        'position'                  => 'Position',
        'salary_grade'              => 'Salary Grade',
        'step_increment'            => 'Step Increment',
        'date_original_appointment' => 'Date of Original Appointment',
        'deped_email'               => 'DepEd Email',
        'username'                  => 'Username'
    ];

    foreach ($required as $field => $label) {
        if ($input[$field] === '') {
            profile_validation_error($label . ' is required.');
        }
    }

    foreach (['salary_grade', 'step_increment'] as $field) {
        if (!ctype_digit($input[$field]) || (int) $input[$field] < 1) {
            profile_validation_error(
                $field === 'salary_grade'
                    ? 'Salary Grade must be a positive integer.'
                    : 'Step Increment must be a positive integer.'
            );
        }
    }

    foreach (['date_original_appointment', 'date_last_promotion'] as $field) {
        $value = $input[$field];
        if ($field === 'date_last_promotion' && $value === '') {
            continue;
        }
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            profile_validation_error('Invalid date for ' . $field . '.');
        }
    }

    if (!filter_var($input['deped_email'], FILTER_VALIDATE_EMAIL)) {
        profile_validation_error('Invalid DepEd email address.');
    }

    $newPassword     = $input['new_password'];
    $confirmPassword = $input['confirm_password'];
    $shouldUpdatePassword = ($newPassword !== '' || $confirmPassword !== '');

    if ($shouldUpdatePassword) {
        if (strlen($newPassword) < 6) {
            profile_validation_error('New Password must be at least 6 characters long.');
        }
        if ($newPassword !== $confirmPassword) {
            profile_validation_error('New Password and Confirm Password do not match.');
        }
    }

    $pdo = db();
    ensure_account_media_columns($pdo);
    $pdo->beginTransaction();

    // Lock the logged-in admin's own employee & account rows
    $lockStmt = $pdo->prepare("
        SELECT e.employee_id, a.account_id
        FROM employees e
        INNER JOIN accounts a
            ON a.employee_id = e.employee_id
        WHERE e.employee_id = :employee_id
          AND a.account_id = :account_id
          AND a.is_active = 1
        FOR UPDATE
    ");
    $lockStmt->execute([
        ':employee_id' => $employeeId,
        ':account_id'  => $accountId
    ]);

    if (!$lockStmt->fetch(PDO::FETCH_ASSOC)) {
        $pdo->rollBack();
        send_update_profile_json(404, [
            'success' => false,
            'message' => 'Administrator profile not found.'
        ]);
    }

    // Check duplicate employee_number against other employees
    $dupEmpNumStmt = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE employee_number = :employee_number
          AND employee_id <> :employee_id
        LIMIT 1
    ");
    $dupEmpNumStmt->execute([
        ':employee_number' => $input['employee_number'],
        ':employee_id'     => $employeeId
    ]);
    if ($dupEmpNumStmt->fetch()) {
        $pdo->rollBack();
        send_update_profile_json(409, [
            'success' => false,
            'message' => 'Employee Number already belongs to another employee.'
        ]);
    }

    // Check duplicate deped_email against other employees
    $dupEmailStmt = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE deped_email = :deped_email
          AND employee_id <> :employee_id
        LIMIT 1
    ");
    $dupEmailStmt->execute([
        ':deped_email' => $input['deped_email'],
        ':employee_id' => $employeeId
    ]);
    if ($dupEmailStmt->fetch()) {
        $pdo->rollBack();
        send_update_profile_json(409, [
            'success' => false,
            'message' => 'DepEd Email already belongs to another employee.'
        ]);
    }

    // Check duplicate username against other accounts
    $dupUserStmt = $pdo->prepare("
        SELECT account_id
        FROM accounts
        WHERE username = :username
          AND account_id <> :account_id
        LIMIT 1
    ");
    $dupUserStmt->execute([
        ':username'   => $input['username'],
        ':account_id' => $accountId
    ]);
    if ($dupUserStmt->fetch()) {
        $pdo->rollBack();
        send_update_profile_json(409, [
            'success' => false,
            'message' => 'Username is already taken by another account.'
        ]);
    }

    // Update employees row
    $updateEmpStmt = $pdo->prepare("
        UPDATE employees SET
            employee_number           = :employee_number,
            last_name                 = :last_name,
            first_name                = :first_name,
            middle_name               = :middle_name,
            plantilla_item_number     = :plantilla_item_number,
            position                  = :position,
            salary_grade              = :salary_grade,
            step_increment            = :step_increment,
            date_original_appointment = :date_original_appointment,
            date_last_promotion       = :date_last_promotion,
            deped_email               = :deped_email
        WHERE employee_id = :employee_id
    ");

    $updateEmpStmt->execute([
        ':employee_id'               => $employeeId,
        ':employee_number'           => $input['employee_number'],
        ':last_name'                 => $input['last_name'],
        ':first_name'                => $input['first_name'],
        ':middle_name'               => $input['middle_name'] !== '' ? $input['middle_name'] : null,
        ':plantilla_item_number'     => $input['plantilla_item_number'],
        ':position'                  => $input['position'],
        ':salary_grade'              => (int) $input['salary_grade'],
        ':step_increment'            => (int) $input['step_increment'],
        ':date_original_appointment' => $input['date_original_appointment'],
        ':date_last_promotion'       => $input['date_last_promotion'] !== '' ? $input['date_last_promotion'] : null,
        ':deped_email'               => $input['deped_email']
    ]);

    // Update accounts row (username + optional password)
    if ($shouldUpdatePassword) {
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $updateAccStmt = $pdo->prepare("
            UPDATE accounts
            SET username = :username,
                password_hash = :password_hash
            WHERE account_id = :account_id
        ");
        $updateAccStmt->execute([
            ':username'      => $input['username'],
            ':password_hash' => $passwordHash,
            ':account_id'    => $accountId
        ]);
    } else {
        $updateAccStmt = $pdo->prepare("
            UPDATE accounts
            SET username = :username
            WHERE account_id = :account_id
        ");
        $updateAccStmt->execute([
            ':username'   => $input['username'],
            ':account_id' => $accountId
        ]);
    }

    // Also save any uploaded or reset Profile Picture / Banner image in `accounts`
    $mediaResult = save_account_media_from_request($pdo, $accountId, $_FILES, $_POST);

    $pdo->commit();

    // Sync session username immediately
    $_SESSION['username'] = $input['username'];

    send_update_profile_json(200, [
        'success' => true,
        'message' => 'Your profile has been updated successfully.',
        'data'    => $mediaResult['meta']
    ]);

} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    send_update_profile_json(422, [
        'success' => false,
        'message' => $e->getMessage()
    ]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('PERSYS updateProfile DB error: ' . $e->getMessage());

    if ($e->getCode() === '23000') {
        send_update_profile_json(409, [
            'success' => false,
            'message' => 'Employee Number, DepEd Email, or Username already exists.'
        ]);
    }

    send_update_profile_json(500, [
        'success' => false,
        'message' => 'Unable to update your profile information.'
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('PERSYS updateProfile error: ' . $e->getMessage());

    send_update_profile_json(500, [
        'success' => false,
        'message' => 'Unable to update your profile information.'
    ]);
}
