<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/mailer.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_eq_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    send_eq_json(405, ['success' => false, 'message' => 'Method not allowed.']);
}

start_app_session();

if (!is_logged_in()) {
    send_eq_json(401, ['success' => false, 'message' => 'Unauthorized. Please log in.']);
}

if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
    send_eq_json(403, ['success' => false, 'message' => 'Forbidden. Administrator access is required.']);
}

// Keep Email Queue UI strictly Admin-only (hide from Principal accounts)
if (is_principal_admin()) {
    send_eq_json(403, ['success' => false, 'message' => 'Forbidden. Email queue monitor is restricted to Administrators.']);
}

// Release PHP session lock immediately so live polling & sending never block other requests
session_write_close();

/**
 * Normalize a raw `email_queue` row for the real-time UI.
 * Maps DB statuses into the 3 UI states: 'sending' | 'sent' | 'failed'.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function format_queue_item(array $row): array
{
    $dbStatus = strtolower(trim((string) ($row['status'] ?? 'pending')));
    $lastError = $row['last_error'] !== null && trim((string) $row['last_error']) !== ''
        ? trim((string) $row['last_error'])
        : null;
    $nextRetryAt = $row['next_retry_at'] !== null && trim((string) $row['next_retry_at']) !== ''
        ? (string) $row['next_retry_at']
        : null;

    $isRetryBackoff = false;
    if ($dbStatus === 'pending' && $nextRetryAt !== null) {
        $retryTs = strtotime($nextRetryAt);
        if ($retryTs !== false && $retryTs > time()) {
            $isRetryBackoff = true;
        }
    }

    if ($dbStatus === 'sent') {
        $uiState = 'sent';
    } elseif ($dbStatus === 'failed' || ($isRetryBackoff && $lastError !== null)) {
        $uiState = 'failed';
    } else {
        $uiState = 'sending';
    }

    $attachmentCount = 0;
    if (!empty($row['attachments_json'])) {
        $decoded = json_decode((string) $row['attachments_json'], true);
        if (is_array($decoded)) {
            $attachmentCount = count($decoded);
        }
    }

    return [
        'id'               => (int) $row['id'],
        'recipient_email'  => (string) ($row['recipient_email'] ?? ''),
        'recipient_name'   => isset($row['recipient_name']) && trim((string) $row['recipient_name']) !== ''
            ? trim((string) $row['recipient_name'])
            : null,
        'subject'          => (string) ($row['subject'] ?? 'PERSYS Notification'),
        'db_status'        => $dbStatus,
        'ui_state'         => $uiState, // 'sending' | 'sent' | 'failed'
        'is_processing'    => $dbStatus === 'processing',
        'is_retry_backoff' => $isRetryBackoff,
        'attempts'         => (int) ($row['attempts'] ?? 0),
        'max_attempts'     => (int) ($row['max_attempts'] ?? 5),
        'last_error'       => $lastError,
        'next_retry_at'    => $nextRetryAt,
        'created_at'       => (string) ($row['created_at'] ?? ''),
        'sent_at'          => $row['sent_at'] !== null ? (string) $row['sent_at'] : null,
        'attachment_count' => $attachmentCount,
    ];
}

/**
 * Fetch summary stats and recent queue rows.
 *
 * @return array{stats: array<string, int>, items: array<int, array<string, mixed>>}
 */
function fetch_queue_snapshot(PDO $pdo, int $limit = 40): array
{
    // Recover stuck 'processing' rows older than 5 minutes
    $pdo->exec("
        UPDATE email_queue
        SET status = 'pending'
        WHERE status = 'processing'
          AND created_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
    ");

    $stats = [
        'pending'    => 0,
        'processing' => 0,
        'sent'       => 0,
        'failed'     => 0,
        'due_now'    => 0,
        'sending_ui' => 0,
        'failed_ui'  => 0,
    ];

    $stStmt = $pdo->query("
        SELECT
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt,
            SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing_cnt,
            SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_cnt,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_cnt,
            SUM(CASE WHEN status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= NOW()) THEN 1 ELSE 0 END) AS due_cnt,
            SUM(CASE WHEN status = 'processing' OR (status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= NOW() OR last_error IS NULL)) THEN 1 ELSE 0 END) AS sending_ui_cnt,
            SUM(CASE WHEN status = 'failed' OR (status = 'pending' AND last_error IS NOT NULL AND next_retry_at > NOW()) THEN 1 ELSE 0 END) AS failed_ui_cnt
        FROM email_queue
    ");
    $stRow = $stStmt ? $stStmt->fetch(PDO::FETCH_ASSOC) : null;
    if (is_array($stRow)) {
        $stats['pending']    = (int) ($stRow['pending_cnt'] ?? 0);
        $stats['processing'] = (int) ($stRow['processing_cnt'] ?? 0);
        $stats['sent']       = (int) ($stRow['sent_cnt'] ?? 0);
        $stats['failed']     = (int) ($stRow['failed_cnt'] ?? 0);
        $stats['due_now']    = (int) ($stRow['due_cnt'] ?? 0);
        $stats['sending_ui'] = (int) ($stRow['sending_ui_cnt'] ?? 0);
        $stats['failed_ui']  = (int) ($stRow['failed_ui_cnt'] ?? 0);
    }

    $limit = max(5, min(100, $limit));
    $itemsStmt = $pdo->query("
        SELECT
            q.id,
            q.recipient_email,
            q.subject,
            q.attachments_json,
            q.status,
            q.attempts,
            q.max_attempts,
            q.last_error,
            q.next_retry_at,
            q.created_at,
            q.sent_at,
            (
                SELECT CONCAT(e.first_name, ' ', e.last_name)
                FROM employees e
                WHERE LOWER(TRIM(e.deped_email)) = LOWER(TRIM(q.recipient_email))
                LIMIT 1
            ) AS recipient_name
        FROM email_queue q
        ORDER BY
            CASE
                WHEN q.status = 'processing' THEN 0
                WHEN q.status = 'pending' AND (q.next_retry_at IS NULL OR q.next_retry_at <= NOW()) THEN 1
                WHEN q.status = 'failed' OR (q.status = 'pending' AND q.last_error IS NOT NULL) THEN 2
                ELSE 3
            END ASC,
            q.id DESC
        LIMIT {$limit}
    ");

    $rawItems = $itemsStmt ? $itemsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $items = array_map('format_queue_item', $rawItems);

    return [
        'stats' => $stats,
        'items' => $items,
    ];
}

/**
 * Atomically claim and send a single email item by ID (or next due pending item if $targetId === null).
 *
 * @return array<string, mixed>|null Updated formatted item, or null if nothing was due/claimable.
 */
function process_single_queue_item(PDO $pdo, ?int $targetId = null): ?array
{
    if ($targetId !== null && $targetId > 0) {
        $selectStmt = $pdo->prepare("
            SELECT id, recipient_email, subject, body_html, body_text, attachments_json, attempts, max_attempts
            FROM email_queue
            WHERE id = ?
              AND status = 'pending'
            LIMIT 1
        ");
        $selectStmt->execute([$targetId]);
    } else {
        $selectStmt = $pdo->query("
            SELECT id, recipient_email, subject, body_html, body_text, attachments_json, attempts, max_attempts
            FROM email_queue
            WHERE status = 'pending'
              AND (next_retry_at IS NULL OR next_retry_at <= NOW())
            ORDER BY id ASC
            LIMIT 1
        ");
    }

    $item = $selectStmt ? $selectStmt->fetch(PDO::FETCH_ASSOC) : false;
    if (!$item) {
        return null;
    }

    $queueId = (int) $item['id'];

    // Atomically claim the row so concurrent tabs/cron never double-send
    $claimStmt = $pdo->prepare("
        UPDATE email_queue
        SET status = 'processing'
        WHERE id = ?
          AND status = 'pending'
    ");
    $claimStmt->execute([$queueId]);
    if ($claimStmt->rowCount() !== 1) {
        return null;
    }

    $newAttempts = ((int) ($item['attempts'] ?? 0)) + 1;
    $maxAttempts = max(1, (int) ($item['max_attempts'] ?? 5));

    $attachments = [];
    if (!empty($item['attachments_json'])) {
        $decodedAtt = json_decode((string) $item['attachments_json'], true);
        if (is_array($decodedAtt)) {
            $attachments = $decodedAtt;
        }
    }

    $sendResult = send_raw_smtp_email(
        (string) $item['recipient_email'],
        (string) $item['subject'],
        $item['body_html'] !== null ? (string) $item['body_html'] : null,
        $item['body_text'] !== null ? (string) $item['body_text'] : null,
        '',
        $attachments
    );

    $backoffMinutes = [
        1 => 5,
        2 => 15,
        3 => 30,
        4 => 60,
    ];

    if (!empty($sendResult['success'])) {
        $upd = $pdo->prepare("
            UPDATE email_queue
            SET status = 'sent',
                attempts = ?,
                last_error = NULL,
                next_retry_at = NULL,
                sent_at = NOW()
            WHERE id = ?
        ");
        $upd->execute([$newAttempts, $queueId]);
    } else {
        $errText = (string) ($sendResult['error'] ?? 'Unknown SMTP error');
        if ($newAttempts < $maxAttempts) {
            $delayMins = $backoffMinutes[$newAttempts] ?? 60;
            $upd = $pdo->prepare("
                UPDATE email_queue
                SET status = 'pending',
                    attempts = ?,
                    last_error = ?,
                    next_retry_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
                WHERE id = ?
            ");
            $upd->execute([$newAttempts, $errText, $delayMins, $queueId]);
        } else {
            $upd = $pdo->prepare("
                UPDATE email_queue
                SET status = 'failed',
                    attempts = ?,
                    last_error = ?,
                    next_retry_at = NULL
                WHERE id = ?
            ");
            $upd->execute([$newAttempts, $errText, $queueId]);
        }
    }

    $refetch = $pdo->prepare("
        SELECT
            q.id,
            q.recipient_email,
            q.subject,
            q.attachments_json,
            q.status,
            q.attempts,
            q.max_attempts,
            q.last_error,
            q.next_retry_at,
            q.created_at,
            q.sent_at,
            (
                SELECT CONCAT(e.first_name, ' ', e.last_name)
                FROM employees e
                WHERE LOWER(TRIM(e.deped_email)) = LOWER(TRIM(q.recipient_email))
                LIMIT 1
            ) AS recipient_name
        FROM email_queue q
        WHERE q.id = ?
        LIMIT 1
    ");
    $refetch->execute([$queueId]);
    $updatedRow = $refetch->fetch(PDO::FETCH_ASSOC);

    return $updatedRow ? format_queue_item($updatedRow) : null;
}

try {
    $pdo = db();
    ensure_email_queue_table($pdo);

    if ($method === 'GET') {
        process_pending_service_credit_digests($pdo);
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $snapshot = fetch_queue_snapshot($pdo, $limit);

        send_eq_json(200, [
            'success' => true,
            'data'    => $snapshot,
        ]);
    }

    // POST actions: process_one | retry | retry_all_failed
    $rawBody = file_get_contents('php://input');
    $input = [];
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
    if (empty($input) && !empty($_POST)) {
        $input = $_POST;
    }

    $action = strtolower(trim((string) ($input['action'] ?? 'process_one')));

    if ($action === 'process_one') {
        $targetId = isset($input['id']) && is_numeric($input['id']) ? (int) $input['id'] : null;
        $processedItem = process_single_queue_item($pdo, $targetId);
        process_pending_service_credit_digests($pdo);
        $snapshot = fetch_queue_snapshot($pdo, 40);

        send_eq_json(200, [
            'success' => true,
            'data'    => [
                'processed_item' => $processedItem,
                'stats'          => $snapshot['stats'],
                'items'          => $snapshot['items'],
                'has_more_due'   => ((int) ($snapshot['stats']['due_now'] ?? 0)) > 0,
            ],
        ]);
    }

    if ($action === 'retry') {
        $id = isset($input['id']) && is_numeric($input['id']) ? (int) $input['id'] : 0;
        if ($id <= 0) {
            send_eq_json(422, ['success' => false, 'message' => 'A valid email queue ID is required.']);
        }

        // Reset item so it can be immediately attempted right now
        $resetStmt = $pdo->prepare("
            UPDATE email_queue
            SET status = 'pending',
                attempts = CASE WHEN attempts >= max_attempts THEN 0 ELSE attempts END,
                last_error = NULL,
                next_retry_at = NULL
            WHERE id = ?
              AND status IN ('failed', 'pending')
        ");
        $resetStmt->execute([$id]);

        $processedItem = process_single_queue_item($pdo, $id);
        $snapshot = fetch_queue_snapshot($pdo, 40);

        send_eq_json(200, [
            'success' => true,
            'message' => $processedItem && $processedItem['ui_state'] === 'sent'
                ? 'Email sent successfully.'
                : ($processedItem && $processedItem['last_error']
                    ? 'Retry failed: ' . $processedItem['last_error']
                    : 'Retry processed.'),
            'data'    => [
                'processed_item' => $processedItem,
                'stats'          => $snapshot['stats'],
                'items'          => $snapshot['items'],
                'has_more_due'   => ((int) ($snapshot['stats']['due_now'] ?? 0)) > 0,
            ],
        ]);
    }

    if ($action === 'retry_all_failed') {
        $resetAll = $pdo->prepare("
            UPDATE email_queue
            SET status = 'pending',
                attempts = 0,
                last_error = NULL,
                next_retry_at = NULL
            WHERE status = 'failed'
               OR (status = 'pending' AND last_error IS NOT NULL)
        ");
        $resetAll->execute();
        $requeued = $resetAll->rowCount();
        $snapshot = fetch_queue_snapshot($pdo, 40);

        send_eq_json(200, [
            'success' => true,
            'message' => sprintf('Re-queued %d failed email(s) for immediate sending.', $requeued),
            'data'    => [
                'requeued_count' => $requeued,
                'stats'          => $snapshot['stats'],
                'items'          => $snapshot['items'],
                'has_more_due'   => ((int) ($snapshot['stats']['due_now'] ?? 0)) > 0,
            ],
        ]);
    }

    send_eq_json(422, ['success' => false, 'message' => 'Unsupported action.']);
} catch (Throwable $e) {
    error_log('PERSYS emailQueue API error: ' . $e->getMessage());
    send_eq_json(500, ['success' => false, 'message' => 'Unable to load or process the email queue.']);
}
