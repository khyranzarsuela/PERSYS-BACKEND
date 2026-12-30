<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_add_employee_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function employee_validation_error(string $message): never
{
    send_add_employee_json(422, [
        'success' => false,
        'message' => $message
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    send_add_employee_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_add_employee_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can access this endpoint.
    require_view_json(VIEW_ADMIN);
    require_principal_feature_json('can_edit_employees', 'Adding employees is disabled for Principal accounts.');

    $fields = [
        'employee_number',
        'last_name',
        'first_name',
        'middle_name',
        'sex',
        'plantilla_item_number',
        'position_id',
        'position',
        'salary_grade',
        'step_increment',
        'date_original_appointment',
        'date_last_promotion',
        'deped_email',
        'personnel_type'
    ];

    $input = [];

    foreach ($fields as $field) {
        $value = $_POST[$field] ?? '';

        if (!is_string($value)) {
            employee_validation_error('Invalid input for ' . $field . '.');
        }

        $input[$field] = trim($value);
    }

    // Required fields
    $required = [
        'employee_number' => 'Employee number',
        'last_name' => 'Last name',
        'first_name' => 'First name',
        'sex' => 'Sex',
        'plantilla_item_number' => 'Plantilla item number',
        'salary_grade' => 'Salary grade',
        'step_increment' => 'Step increment',
        'date_original_appointment' => 'Date of original appointment',
        'deped_email' => 'DepEd email',
        'personnel_type' => 'Personnel type'
    ];

    foreach ($required as $field => $label) {
        if ($input[$field] === '') {
            employee_validation_error($label . ' is required.');
        }
    }

    // Normalize employee names (uniform ALL CAPS) and email (lowercase)
    $input['last_name']   = persys_normalize_employee_name($input['last_name']);
    $input['first_name']  = persys_normalize_employee_name($input['first_name']);
    $input['middle_name'] = $input['middle_name'] !== ''
        ? persys_normalize_employee_name($input['middle_name'])
        : '';
    $input['deped_email'] = persys_normalize_email($input['deped_email']);

    // Employee Number format: strictly 7 digits (0000000)
    $empNumCheck = persys_validate_employee_number($input['employee_number']);
    if (!$empNumCheck['ok']) {
        employee_validation_error($empNumCheck['error']);
    }
    $input['employee_number'] = $empNumCheck['value'];

    // Sex validation: Male or Female
    $sexCheck = persys_validate_sex($input['sex']);
    if (!$sexCheck['ok']) {
        employee_validation_error($sexCheck['error']);
    }
    $input['sex'] = $sexCheck['value'];

    // Numeric validation: Salary Grade (1–20) & Step Increment (1–5), no negative numbers.
    if (str_starts_with($input['salary_grade'], '-')) {
        employee_validation_error('Negative numbers are not allowed for Salary Grade.');
    }
    if (!ctype_digit($input['salary_grade']) || (int) $input['salary_grade'] < 1 || (int) $input['salary_grade'] > 20) {
        employee_validation_error('Salary grade must be a whole number from 1 to 20.');
    }

    if (str_starts_with($input['step_increment'], '-')) {
        employee_validation_error('Negative numbers are not allowed for Step Increment.');
    }
    if (!ctype_digit($input['step_increment']) || (int) $input['step_increment'] < 1 || (int) $input['step_increment'] > 5) {
        employee_validation_error('Step increment must be a whole number from 1 to 5.');
    }

    // Centralized server-driven date validation (appointment preset: rolling 65-year min .. serverToday).
    $dateRangeCheck = DateValidator::validateRange(
        $input['date_original_appointment'],
        $input['date_last_promotion'],
        DateValidator::RULE_APPOINTMENT,
        [
            'start_required' => true,
            'end_required'   => false,
            'start_label'    => 'Date of original appointment',
            'end_label'      => 'Date of last promotion',
        ]
    );
    if (!$dateRangeCheck['valid']) {
        employee_validation_error($dateRangeCheck['error'] ?? 'Invalid employment date.');
    }

    // DepEd email validation.
    if (!filter_var($input['deped_email'], FILTER_VALIDATE_EMAIL)) {
        employee_validation_error(
            'DepEd email is not a valid email address.'
        );
    }

    // Personnel type validation.
    if (!in_array(
        $input['personnel_type'],
        ['Teaching', 'Non-Teaching'],
        true
    )) {
        employee_validation_error(
            'Personnel type must be Teaching or Non-Teaching.'
        );
    }

    $pdo = db();

    // Validate position against `positions` table (by position_id or position_name)
    $posRow = null;
    if ($input['position_id'] !== '' && ctype_digit($input['position_id'])) {
        $posStmt = $pdo->prepare('SELECT position_id, position_name, plantilla_code FROM positions WHERE position_id = ? LIMIT 1');
        $posStmt->execute([(int) $input['position_id']]);
        $posRow = $posStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($input['position'] !== '') {
        $posStmt = $pdo->prepare('SELECT position_id, position_name, plantilla_code FROM positions WHERE LOWER(position_name) = LOWER(?) LIMIT 1');
        $posStmt->execute([$input['position']]);
        $posRow = $posStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$posRow) {
        employee_validation_error('Please select a valid Position from the available Positions list.');
    }

    $positionId   = (int) $posRow['position_id'];
    $plantillaCode = trim((string) ($posRow['plantilla_code'] ?? ''));

    // Plantilla format: OSEC-DECSB-<plantilla_code>-000000-<YYYY> (normalized UPPERCASE)
    $plantillaCheck = persys_validate_plantilla_number($input['plantilla_item_number'], $plantillaCode);
    if (!$plantillaCheck['ok']) {
        employee_validation_error($plantillaCheck['error']);
    }
    $input['plantilla_item_number'] = $plantillaCheck['value'];

    // Duplicate employee number.
    $check = $pdo->prepare(
        'SELECT 1 FROM employees
         WHERE employee_number = :number LIMIT 1'
    );

    $check->execute([
        ':number' => $input['employee_number']
    ]);

    if ($check->fetch()) {
        send_add_employee_json(409, [
            'success' => false,
            'message' => 'Employee number already exists.'
        ]);
    }

    // Duplicate DepEd email.
    $check = $pdo->prepare(
        'SELECT 1 FROM employees
         WHERE deped_email = :email LIMIT 1'
    );

    $check->execute([
        ':email' => $input['deped_email']
    ]);

    if ($check->fetch()) {
        send_add_employee_json(409, [
            'success' => false,
            'message' => 'DepEd email already exists.'
        ]);
    }

    // Duplicate Plantilla item number.
    $check = $pdo->prepare(
        'SELECT 1 FROM employees
         WHERE plantilla_item_number = :plantilla LIMIT 1'
    );

    $check->execute([
        ':plantilla' => $input['plantilla_item_number']
    ]);

    if ($check->fetch()) {
        send_add_employee_json(409, [
            'success' => false,
            'message' => 'Plantilla item number already exists.'
        ]);
    }

    // Insert into employees only.
    $insert = $pdo->prepare("
        INSERT INTO employees (
            employee_number,
            last_name,
            first_name,
            middle_name,
            sex,
            plantilla_item_number,
            position_id,
            salary_grade,
            step_increment,
            date_original_appointment,
            date_last_promotion,
            deped_email,
            personnel_type
        ) VALUES (
            :employee_number,
            :last_name,
            :first_name,
            :middle_name,
            :sex,
            :plantilla_item_number,
            :position_id,
            :salary_grade,
            :step_increment,
            :date_original_appointment,
            :date_last_promotion,
            :deped_email,
            :personnel_type
        )
    ");

    $insert->execute([
        ':employee_number' => $input['employee_number'],
        ':last_name' => $input['last_name'],
        ':first_name' => $input['first_name'],
        ':middle_name' => $input['middle_name'] !== ''
            ? $input['middle_name'] : null,
        ':sex' => $input['sex'],
        ':plantilla_item_number' => $input['plantilla_item_number'],
        ':position_id' => $positionId,
        ':salary_grade' => (int) $input['salary_grade'],
        ':step_increment' => (int) $input['step_increment'],
        ':date_original_appointment' =>
            $input['date_original_appointment'],
        ':date_last_promotion' =>
            $input['date_last_promotion'] !== ''
                ? $input['date_last_promotion'] : null,
        ':deped_email' => $input['deped_email'],
        ':personnel_type' => $input['personnel_type']
    ]);

    send_add_employee_json(201, [
        'success' => true,
        'message' => 'Employee added successfully.',
        'data' => [
            'employee_id' => (int) $pdo->lastInsertId()
        ]
    ]);

} catch (PDOException $e) {
    error_log('PERSYS add employee database error: ' . $e->getMessage());

    // Handle database unique-constraint conflicts with specific cause message.
    if ($e->getCode() === '23000') {
        $errMsg = strtolower($e->getMessage());
        if (str_contains($errMsg, 'deped_email') || str_contains($errMsg, 'email')) {
            $dupMessage = 'DepEd email already exists.';
        } elseif (str_contains($errMsg, 'employee_number')) {
            $dupMessage = 'Employee number already exists.';
        } elseif (str_contains($errMsg, 'plantilla')) {
            $dupMessage = 'Plantilla item number already exists.';
        } else {
            $dupMessage = 'Employee number, Plantilla item number, or DepEd email already exists.';
        }

        send_add_employee_json(409, [
            'success' => false,
            'message' => $dupMessage
        ]);
    }

    send_add_employee_json(500, [
        'success' => false,
        'message' => 'Unable to save employee record.'
    ]);

} catch (Throwable $e) {
    error_log('PERSYS add employee error: ' . $e->getMessage());

    send_add_employee_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred.'
    ]);
}
