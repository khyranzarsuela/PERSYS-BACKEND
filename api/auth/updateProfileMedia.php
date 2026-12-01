<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_media_update_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    send_media_update_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_media_update_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $accountId = (int) ($_SESSION['account_id'] ?? 0);
    if ($accountId <= 0) {
        send_media_update_json(401, [
            'success' => false,
            'message' => 'Invalid session. Please log in again.'
        ]);
    }

    $pdo = db();
    $result = save_account_media_from_request($pdo, $accountId, $_FILES, $_POST);

    send_media_update_json(200, [
        'success' => true,
        'changed' => $result['changed'],
        'message' => $result['changed']
            ? 'Profile appearance updated successfully.'
            : 'No profile picture or banner changes were selected.',
        'data' => $result['meta']
    ]);
} catch (InvalidArgumentException $e) {
    send_media_update_json(422, [
        'success' => false,
        'message' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('PERSYS updateProfileMedia error: ' . $e->getMessage());
    send_media_update_json(500, [
        'success' => false,
        'message' => 'Unable to save profile picture or banner. Please try again.'
    ]);
}
