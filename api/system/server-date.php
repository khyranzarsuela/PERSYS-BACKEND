<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
    exit;
}

$info = DateValidator::getServerDateInfo();

echo json_encode([
    'success'     => true,
    'server_date' => $info['server_date'],
    'server_year' => $info['server_year'],
    'timezone'    => $info['timezone'],
    'global_min'  => $info['global_min'],
    'global_max'  => $info['global_max'],
]);
