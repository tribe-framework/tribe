<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';
require __DIR__ . '/_data.php';

umask(0002);
ini_set('display_errors', '0');
header('Cache-Control: no-store');

$is_agent = is_agent_request(! in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true));
$method   = $is_agent ? strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') : begin_request('Sign in to Junction to manage data branches.');

if (! is_file(TRIBE_DIR . '/vendor/autoload.php')) {
    fail('tribe/core is not installed.', 503);
}
require_once TRIBE_DIR . '/_init.php';

ignore_user_abort(true);
set_time_limit(0);

try {
    if ($is_agent) {
        if ($method === 'GET') {
            respond(['status' => 'success'] + read_data(['ids' => preg_split('/[\s,]+/', (string) ($_GET['ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)] + $_GET));
        }
        if ($method !== 'POST') {
            fail('Send a GET or POST request.', 405);
        }
        respond(['status' => 'success'] + export_data(json_body()), 201);
    }

    if ($method === 'GET') {
        respond(control('git', ['action' => 'data_list']));
    }
    if ($method !== 'POST') {
        fail('Unsupported method.', 405);
    }

    $body   = json_body();
    $action = body_string($body, 'action');
    $branch = body_string($body, 'branch');

    if ($action === 'delete') {
        respond(control('git', ['action' => 'data_delete', 'branch' => $branch]));
    }
    if ($action === 'preview') {
        $plan = plan_push($branch);
        respond(['status' => 'success', 'tip' => $plan['tip']] + plan_counts($plan));
    }
    if ($action !== 'push') {
        fail('Unknown action.', 400);
    }

    $lock = fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        fail('A version upgrade, a sync or another push is running. Try again when it is done.', 409);
    }
    respond(['status' => 'success'] + push_data($branch, body_string($body, 'tip')));
} catch (\Throwable $e) {
    error_log('[Data] ' . $e->getMessage());
    fail('The request failed. ' . $e->getMessage(), 500);
}
