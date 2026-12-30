<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';
require __DIR__ . '/_data.php';
require __DIR__ . '/_deploy.php';

umask(0002);
ini_set('display_errors', '0');
header('Cache-Control: no-store');

if (! is_agent_request(true)) {
    fail('Send the token as a bearer token.', 403);
}
if (! is_file(TRIBE_DIR . '/vendor/autoload.php')) {
    fail('tribe/core is not installed.', 503);
}
require_once TRIBE_DIR . '/_init.php';

ignore_user_abort(true);
set_time_limit(0);

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'GET') {
        respond(['status' => 'success', 'builds' => builds()]);
    }
    if ($method !== 'POST') {
        fail('Send a GET or POST request.', 405);
    }

    $lock = fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        fail('A version upgrade, a sync or another deploy is running. Try again when it is done.', 409);
    }
    respond(['status' => 'success'] + deploy_changes(json_body()));
} catch (\Throwable $e) {
    error_log('[Deploy] ' . $e->getMessage());
    fail('The request failed. ' . $e->getMessage(), 500);
}
