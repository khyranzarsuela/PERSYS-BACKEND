<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/database.php';
require_once dirname(__DIR__, 3) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_batch_recipients_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    send_batch_recipients_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_batch_recipients_json(401, [
            'success' => false,
            'message' => 'Unauthorized. Please log in.'
        ]);
    }

    require_view_json(VIEW_ADMIN);

    $batchId = (int) ($_GET['upload_batch_id'] ?? 0);

    if ($batchId <= 0) {
        send_batch_recipients_json(422, [
            'success' => false,
            'message' => 'A valid upload batch ID is required.'
        ]);
    }

    $pdo = db();

    $batchStmt = $pdo->prepare("
        SELECT
            upload_batch_id,
            file_name,
            status,
            uploaded_at,
            posted_at
        FROM credit_upload_batches
        WHERE upload_batch_id = ?
        LIMIT 1
    ");
    $batchStmt->execute([$batchId]);
    $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);

    if (!$batch) {
        send_batch_recipients_json(404, [
            'success' => false,
            'message' => 'Service credit upload batch not found.'
        ]);
    }

    $recipientsStmt = $pdo->prepare("
        SELECT
            t.transaction_id,
            t.credit_type_id,
            t.credit_amount,
            t.activity_id,
            COALESCE(act.activity_name, '') AS activity_name,
            t.activity_start_date,
            t.activity_end_date,
            sct.credit_type_name,
            e.employee_id,
            e.employee_number,
            e.first_name,
            e.middle_name,
            e.last_name,
            e.personnel_type
        FROM service_credit_transactions t
        INNER JOIN employees e
            ON e.employee_id = t.employee_id
        LEFT JOIN activities act
            ON act.activity_id = t.activity_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = t.credit_type_id
        WHERE t.upload_batch_id = ?
        ORDER BY t.transaction_id ASC
    ");
    $recipientsStmt->execute([$batchId]);
    $rows = $recipientsStmt->fetchAll(PDO::FETCH_ASSOC);

    $recipients = [];
    foreach ($rows as $row) {
        $fullNameParts = array_filter([
            trim((string) ($row['first_name'] ?? '')),
            trim((string) ($row['middle_name'] ?? '')),
            trim((string) ($row['last_name'] ?? ''))
        ], static fn(string $part): bool => $part !== '');

        $rawCreditType = strtoupper(trim((string) ($row['credit_type_name'] ?? '')));
        $creditTypeId = (int) ($row['credit_type_id'] ?? 0);

        if ($rawCreditType === 'LOCAL' || $creditTypeId === 1) {
            $creditTypeLabel = 'Local';
        } elseif ($rawCreditType === 'NATIONAL' || $creditTypeId === 2) {
            $creditTypeLabel = 'National';
        } elseif ($rawCreditType === 'WELLNESS' || $creditTypeId === 3) {
            $creditTypeLabel = 'Wellness';
        } elseif ($rawCreditType !== '') {
            $creditTypeLabel = ucfirst(strtolower($rawCreditType));
        } else {
            $creditTypeLabel = '—';
        }

        $recipients[] = [
            'transaction_id'  => (int) $row['transaction_id'],
            'employee_id'     => (int) $row['employee_id'],
            'employee_number' => (string) ($row['employee_number'] ?? ''),
            'employee_name'   => implode(' ', $fullNameParts),
            'current_role'    => (string) ($row['personnel_type'] ?? ''),
            'credit_type'     => $creditTypeLabel,
            'credit_amount'   => (float) ($row['credit_amount'] ?? 0)
        ];
    }

    send_batch_recipients_json(200, [
        'success' => true,
        'data' => [
            'batch' => [
                'upload_batch_id' => (int) $batch['upload_batch_id'],
                'file_name'       => (string) ($batch['file_name'] ?? ''),
                'status'          => (string) ($batch['status'] ?? ''),
                'uploaded_at'     => (string) ($batch['uploaded_at'] ?? ''),
                'posted_at'       => (string) ($batch['posted_at'] ?? '')
            ],
            'recipients' => $recipients
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS batchRecipients API error: ' . $e->getMessage());

    send_batch_recipients_json(500, [
        'success' => false,
        'message' => 'Unable to load service credit recipients.'
    ]);
}
