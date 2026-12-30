<?php
declare(strict_types=1);

/**
 * PERSYS Holiday REST API Router
 * ------------------------------
 * Supports both clean REST paths (via .htaccess rewrite) and direct `?route=` queries:
 *   - GET    /api/holidays?start=YYYY-MM-DD&end=YYYY-MM-DD (or ?year=YYYY)   [All authenticated roles]
 *   - GET    /api/holidays/calculate-leave-days?start=YYYY-MM-DD&end=YYYY-MM-DD [All authenticated roles]
 *   - POST   /api/holidays/sync  (optional JSON/POST `year`)                  [Admin only]
 *   - POST   /api/holidays/manual (JSON/POST `date` + `name`)                 [Admin only]
 *   - DELETE /api/holidays/manual/:id                                         [Admin only]
 */

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/HolidayService.php';
require_once dirname(__DIR__, 2) . '/mailer.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_holidays_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function read_holidays_request_body(): array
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

function require_holiday_admin_json(): string
{
    if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
        send_holidays_json(403, [
            'success' => false,
            'message' => 'Forbidden. Administrator access is required.'
        ]);
    }
    return (string) ($_SESSION['employee_id'] ?? $_SESSION['account_id'] ?? '');
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_holidays_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    // Resolve sub-route from rewrite query param or PATH_INFO
    $route = trim((string) ($_GET['route'] ?? ''), '/');
    if ($route === '' && !empty($_SERVER['PATH_INFO'])) {
        $route = trim((string) $_SERVER['PATH_INFO'], '/');
    }
    // Strip optional trailing index.php if accessed directly
    if (strcasecmp($route, 'index.php') === 0) {
        $route = '';
    }

    $service = new HolidayService();

    // ── 1. GET /api/holidays/calculate-leave-days ────────────────────────────
    if ($route === 'calculate-leave-days') {
        if ($method !== 'GET') {
            header('Allow: GET');
            send_holidays_json(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        // Release session lock early for fast read-only calculation
        session_write_close();

        $start = trim((string) ($_GET['start'] ?? ''));
        $end   = trim((string) ($_GET['end'] ?? ''));

        $calcRange = DateValidator::validateRange($start, $end, DateValidator::RULE_LEAVE, [
            'start_required' => true,
            'end_required'   => true,
            'start_label'    => 'Start date',
            'end_label'      => 'End date',
        ]);
        if (!$calcRange['valid']) {
            send_holidays_json(422, [
                'success' => false,
                'message' => $calcRange['error']
            ]);
        }

        try {
            $calc = $service->calculateLeaveDays($calcRange['start'], $calcRange['end']);
        } catch (InvalidArgumentException $e) {
            send_holidays_json(422, [
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }

        $calc['zero_working_days_message'] = $calc['net_working_days'] === 0
            ? HolidayService::buildZeroWorkingDaysMessage($calc)
            : null;

        send_holidays_json(200, [
            'success' => true,
            'data'    => $calc
        ]);
    }

    // ── 2. POST /api/holidays/sync (Admin only) ──────────────────────────────
    if ($route === 'sync') {
        if ($method !== 'POST') {
            header('Allow: POST');
            send_holidays_json(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        require_holiday_admin_json();
        // Release session lock before external cURL call
        session_write_close();

        $input = read_holidays_request_body();
        $yearParam = isset($input['year']) && $input['year'] !== '' && $input['year'] !== null
            ? (int) $input['year']
            : null;

        $syncResult = ($yearParam !== null && $yearParam > 0)
            ? $service->syncYear($yearParam)
            : $service->syncCurrentAndNextYear();

        $summary = $service->getStatusSummary();
        $statusCode = !empty($syncResult['success'])
            ? 200
            : (!empty($syncResult['offline']) ? 503 : 422);

        send_holidays_json($statusCode, [
            'success' => !empty($syncResult['success']),
            'offline' => !empty($syncResult['offline']),
            'message' => (string) ($syncResult['message'] ?? 'Holiday sync finished.'),
            'data'    => [
                'sync'    => $syncResult,
                'summary' => $summary,
            ]
        ]);
    }

    // ── 3. POST /api/holidays/manual & DELETE /api/holidays/manual/:id ───────
    if ($route === 'manual' || str_starts_with($route, 'manual/')) {
        $adminActorId = require_holiday_admin_json();
        session_write_close();

        if ($method === 'POST' && $route === 'manual') {
            $input = read_holidays_request_body();
            $date  = trim((string) ($input['date'] ?? ($input['holiday_date'] ?? '')));
            $name  = trim((string) ($input['name'] ?? ''));

            $dateCheck = DateValidator::validate($date, DateValidator::RULE_HOLIDAY, [
                'required' => true,
                'label'    => 'Holiday date',
            ]);
            if (!$dateCheck['valid']) {
                send_holidays_json(422, [
                    'success' => false,
                    'message' => $dateCheck['error']
                ]);
            }

            try {
                $created = $service->addManualHoliday($dateCheck['value'], $name, $adminActorId);
            } catch (InvalidArgumentException $e) {
                send_holidays_json(422, [
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }

            // Reconcile overlapping Approved (refund deducted credits) & Pending leave requests
            $reconciliation = [
                'approved_adjusted_count' => 0,
                'pending_adjusted_count'  => 0,
                'total_credits_refunded'  => 0.0,
                'emails_queued'           => 0,
                'refunded_items'          => [],
            ];
            try {
                $reconRes = $service->reconcileOverlappingLeavesForHoliday(
                    $created['holiday_date'],
                    $created['name']
                );
                $emailsQueued = 0;
                foreach ($reconRes['refunded_items'] as $item) {
                    if (!empty($item['deped_email']) && (float) ($item['refunded_amount'] ?? 0) > 0) {
                        try {
                            $queued = enqueue_holiday_credit_refund_email(
                                (string) $item['deped_email'],
                                (string) $item['employee_name'],
                                (string) $item['request_number'],
                                (string) $item['leave_type_name'],
                                (string) $item['start_date'],
                                (string) $item['end_date'],
                                $created['holiday_date'],
                                $created['name'],
                                (float) $item['previous_deduction'],
                                (float) $item['refunded_amount'],
                                (float) $item['new_deduction'],
                                isset($item['credit_pool']) ? (string) $item['credit_pool'] : null
                            );
                            if ($queued) {
                                $emailsQueued++;
                            }
                        } catch (Throwable $mailErr) {
                            error_log('PERSYS holiday refund email enqueue error: ' . $mailErr->getMessage());
                        }
                    }
                }
                $reconRes['emails_queued'] = $emailsQueued;
                $reconciliation = $reconRes;
            } catch (Throwable $reconErr) {
                error_log('PERSYS holiday leave reconciliation error: ' . $reconErr->getMessage());
            }

            $msgParts = [
                sprintf('Saved school/local holiday "%s" on %s.', $created['name'], $created['holiday_date'])
            ];
            $approvedAdj = (int) ($reconciliation['approved_adjusted_count'] ?? 0);
            $pendingAdj  = (int) ($reconciliation['pending_adjusted_count'] ?? 0);
            $refundTotal = (float) ($reconciliation['total_credits_refunded'] ?? 0);
            $emailsSent  = (int) ($reconciliation['emails_queued'] ?? 0);

            if ($approvedAdj > 0 && $refundTotal > 0) {
                $msgParts[] = sprintf(
                    'Adjusted %d overlapping approved leave(s) and refunded +%.2f service credit(s)%s.',
                    $approvedAdj,
                    $refundTotal,
                    $emailsSent > 0 ? sprintf(' (%d email notification(s) queued)', $emailsSent) : ''
                );
            } elseif ($approvedAdj > 0) {
                $msgParts[] = sprintf('Updated working days on %d overlapping approved leave(s).', $approvedAdj);
            }

            if ($pendingAdj > 0) {
                $msgParts[] = sprintf('Recalculated working days on %d overlapping pending leave(s).', $pendingAdj);
            }

            send_holidays_json(201, [
                'success' => true,
                'message' => implode(' ', $msgParts),
                'data'    => [
                    'holiday'        => $created,
                    'reconciliation' => $reconciliation,
                    'summary'        => $service->getStatusSummary(),
                ]
            ]);
        }

        if ($method === 'DELETE') {
            $idPart = '';
            if (preg_match('#^manual/(\d+)$#', $route, $m)) {
                $idPart = $m[1];
            } elseif (isset($_GET['id']) && ctype_digit((string) $_GET['id'])) {
                $idPart = (string) $_GET['id'];
            }

            if ($idPart === '' || (int) $idPart <= 0) {
                send_holidays_json(422, [
                    'success' => false,
                    'message' => 'A valid manual holiday ID is required.'
                ]);
            }

            $delRes = $service->deleteManualHoliday((int) $idPart);
            $status = (int) ($delRes['status'] ?? ($delRes['deleted'] ? 200 : 400));

            send_holidays_json($status, [
                'success' => (bool) $delRes['deleted'],
                'message' => (string) $delRes['message'],
                'data'    => [
                    'summary' => $service->getStatusSummary(),
                ]
            ]);
        }

        header('Allow: POST, DELETE');
        send_holidays_json(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    // ── 4. GET /api/holidays (all authenticated roles) ───────────────────────
    if ($route === '') {
        if ($method !== 'GET') {
            header('Allow: GET');
            send_holidays_json(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        session_write_close();

        $startParam = trim((string) ($_GET['start'] ?? ''));
        $endParam   = trim((string) ($_GET['end'] ?? ''));
        $yearParam  = isset($_GET['year']) && trim((string) $_GET['year']) !== ''
            ? trim((string) $_GET['year'])
            : '';

        if ($startParam !== '' || $endParam !== '') {
            $rangeCheck = DateValidator::validateRange($startParam, $endParam, DateValidator::RULE_FILTER, [
                'start_required' => true,
                'end_required'   => true,
                'start_label'    => 'Start date',
                'end_label'      => 'End date',
            ]);
            if (!$rangeCheck['valid']) {
                send_holidays_json(422, [
                    'success' => false,
                    'message' => $rangeCheck['error']
                ]);
            }
            $holidays = $service->getHolidaysInRange($rangeCheck['start'], $rangeCheck['end']);
        } elseif ($yearParam !== '' && strtolower($yearParam) !== 'all' && ctype_digit($yearParam)) {
            $holidays = $service->getHolidaysByYear((int) $yearParam);
        } else {
            $holidays = $service->getHolidaysByYear(null);
        }

        send_holidays_json(200, [
            'success' => true,
            'data'    => [
                'holidays' => $holidays,
                'summary'  => $service->getStatusSummary(),
            ]
        ]);
    }

    send_holidays_json(404, [
        'success' => false,
        'message' => 'Holiday endpoint not found.'
    ]);
} catch (Throwable $e) {
    error_log('PERSYS holidays API error: ' . $e->getMessage());
    send_holidays_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred while processing the holiday request.'
    ]);
}
