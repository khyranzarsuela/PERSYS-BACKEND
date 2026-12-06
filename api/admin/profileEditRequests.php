<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileEditRequestStore.php';
require_once dirname(__DIR__, 2) . '/mailer.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_admin_edit_req_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'PATCH' && $method !== 'POST') {
    header('Allow: GET, PATCH, POST');
    send_admin_edit_req_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_admin_edit_req_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Reject non-admin users with HTTP 403 Forbidden
    if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
        send_admin_edit_req_json(403, [
            'success' => false,
            'message' => 'Forbidden. Administrator access is required.'
        ]);
    }

    $store = new ProfileEditRequestStore();

    if ($method === 'GET') {
        $statusFilter = isset($_GET['status']) ? (string) $_GET['status'] : null;
        $searchQuery  = isset($_GET['search']) ? (string) $_GET['search'] : null;

        try {
            $result = $store->listAllForAdmin($statusFilter, $searchQuery);
        } catch (InvalidArgumentException $filterErr) {
            send_admin_edit_req_json(422, [
                'success' => false,
                'message' => $filterErr->getMessage()
            ]);
        }

        send_admin_edit_req_json(200, [
            'success' => true,
            'data'    => [
                'requests'      => $result['requests'],
                'pending_count' => $result['pending_count']
            ]
        ]);
    }

    // PATCH or POST — Resolve or Decline a request
    $rawBody = file_get_contents('php://input');
    $payload = [];
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }
    if (empty($payload) && !empty($_POST)) {
        $payload = $_POST;
    }

    $requestId = is_string($payload['request_id'] ?? null)
        ? trim($payload['request_id'])
        : (isset($_GET['request_id']) ? trim((string) $_GET['request_id']) : '');
    $newStatus = is_string($payload['status'] ?? null) ? trim($payload['status']) : '';
    $adminNote = isset($payload['admin_note']) && is_string($payload['admin_note'])
        ? trim($payload['admin_note'])
        : null;

    // Resolve admin's display name from session / database
    $resolvedBy = trim((string) ($_SESSION['username'] ?? 'Admin'));
    try {
        $pdo = db();
        $admStmt = $pdo->prepare("
            SELECT first_name, middle_name, last_name
            FROM employees
            WHERE employee_id = ?
            LIMIT 1
        ");
        $admStmt->execute([(int) ($_SESSION['employee_id'] ?? 0)]);
        $admRow = $admStmt->fetch(PDO::FETCH_ASSOC);
        if ($admRow) {
            $parts = array_filter([
                trim((string) ($admRow['first_name'] ?? '')),
                trim((string) ($admRow['middle_name'] ?? '')),
                trim((string) ($admRow['last_name'] ?? ''))
            ], static fn(string $p): bool => $p !== '');
            if (!empty($parts)) {
                $resolvedBy = implode(' ', $parts);
            }
        }
    } catch (Throwable $ignore) {
        // Fallback to session username
    }

    try {
        $updated = $store->updateRequestStatus($requestId, $newStatus, $adminNote, $resolvedBy);
    } catch (InvalidArgumentException $validationErr) {
        send_admin_edit_req_json(422, [
            'success' => false,
            'message' => $validationErr->getMessage()
        ]);
    } catch (DomainException $conflictErr) {
        send_admin_edit_req_json(409, [
            'success' => false,
            'message' => $conflictErr->getMessage()
        ]);
    }

    if ($updated === null) {
        send_admin_edit_req_json(404, [
            'success' => false,
            'message' => 'Profile edit request not found.'
        ]);
    }

    // Send / enqueue email notification to the personnel when the request is RESOLVED or DECLINED
    $emailDispatched = false;
    $finalStatus = strtoupper(trim((string) ($updated['status'] ?? '')));
    if ($finalStatus === 'RESOLVED' || $finalStatus === 'DECLINED') {
        try {
            $pdo = $pdo ?? db();
            $empLookupStmt = $pdo->prepare("
                SELECT deped_email, first_name, middle_name, last_name
                FROM employees
                WHERE employee_number = ?
                LIMIT 1
            ");
            $empLookupStmt->execute([trim((string) ($updated['employee_id'] ?? ''))]);
            $empRow = $empLookupStmt->fetch(PDO::FETCH_ASSOC);

            if ($empRow && !empty($empRow['deped_email'])) {
                $recipientEmail = trim((string) $empRow['deped_email']);
                $recipientName  = trim((string) ($updated['employee_name'] ?? ''));
                if ($recipientName === '') {
                    $recipientName = trim(implode(' ', array_filter([
                        trim((string) ($empRow['first_name'] ?? '')),
                        trim((string) ($empRow['middle_name'] ?? '')),
                        trim((string) ($empRow['last_name'] ?? '')),
                    ])));
                }

                $emailDispatched = send_profile_edit_resolved_email(
                    $recipientEmail,
                    $recipientName,
                    (string) ($updated['request_id'] ?? $requestId),
                    (string) ($updated['category'] ?? 'Profile Information'),
                    $finalStatus,
                    isset($updated['admin_note']) ? (string) $updated['admin_note'] : $adminNote,
                    $resolvedBy
                );
            }
        } catch (Throwable $mailErr) {
            error_log('PERSYS profileEditRequests resolution email error: ' . $mailErr->getMessage());
        }
    }

    $summary = $store->listAllForAdmin(null, null);

    send_admin_edit_req_json(200, [
        'success' => true,
        'message' => sprintf('Request %s has been marked as %s.', $requestId, $updated['status']),
        'data'    => [
            'request'          => $updated,
            'pending_count'    => $summary['pending_count'],
            'email_dispatched' => $emailDispatched
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS admin profileEditRequests API error: ' . $e->getMessage());
    send_admin_edit_req_json(500, [
        'success' => false,
        'message' => 'Unable to process profile edit request.'
    ]);
}
