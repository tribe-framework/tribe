<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';

function with_url(array $data): array
{
    return $data + ['url' => rtrim(env_value('TRIBE_API_URL'), '/') . '/git/' . ($data['repository'] ?? '')];
}

$method = begin_request('Sign in to Junction to manage git.');

if ($method === 'GET') {
    if (isset($_GET['diff'])) {
        respond(control('git', [
            'action' => 'diff',
            'kind'   => (string) $_GET['diff'],
            'path'   => (string) ($_GET['path'] ?? ''),
            'sha'    => (string) ($_GET['sha'] ?? ''),
        ]));
    }
    respond(with_url(control('git', ['action' => 'status'])));
}

if ($method !== 'POST') {
    fail('Unsupported method.', 405);
}

ignore_user_abort(true);
set_time_limit(0);

$body   = json_body();
$action = body_string($body, 'action');

if ($action === 'rotate_token') {
    $result = control('git', ['action' => $action, 'level' => body_string($body, 'level')]);
    respond($result + (delete_agent_keys() ? [] : ['warning' => 'The token changed, but an older API key could not be deleted. Delete it under API keys.']));
}

if ($action !== 'setup' && $action !== 'sync') {
    fail('Unknown action.', 400);
}

$lock = fopen(VERSIONS_DIR . '/.lock', 'c');
if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
    fail('A version upgrade or revert is running. Try again when it is done.', 409);
}

$result = control('git', [
    'action'      => $action,
    'message'     => body_string($body, 'message'),
    'resolutions' => (object) array_filter(is_array($body['resolutions'] ?? null) ? $body['resolutions'] : [], 'is_string'),
    'conflict_id' => body_string($body, 'conflict_id'),
    'accepted'    => body_string($body, 'accepted'),
]);

if (function_exists('opcache_reset')) {
    @opcache_reset();
}

respond(with_url($result));
