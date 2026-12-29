<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';
require __DIR__ . '/_data.php';

function string_list(array $body, string $key): array
{
    $list = $body[$key] ?? [];
    if (! is_array($list) || array_filter($list, fn($value) => ! is_string($value))) {
        fail('Send ' . $key . ' as a list of names.', 400);
    }
    return array_values(array_unique($list));
}

function site_url(string $target): string
{
    $url = env_value($target === 'dist' ? 'DIST_URL' : 'DIST_PHP_URL');
    return $url === '' || preg_match('#^https?://#i', $url) === 1 ? $url : 'https://' . $url;
}

function builds(): array
{
    $builds = control('applications', ['action' => 'builds'])['builds'];
    return array_map(fn($build) => $build + ['url' => site_url($build['target'])], $builds);
}

function call_hooks(array $events): array
{
    $types  = (new \Tribe\Config)->getTypes() ?: [];
    $multi  = curl_multi_init();
    $calls  = [];
    $failed = [];

    foreach ($events as ['type' => $type, 'event' => $event, 'id' => $id]) {
        $url = $types[$type]['api_hooks'][$event] ?? '';
        if (! is_string($url) || $url === '') {
            continue;
        }
        $call = curl_init($url);
        curl_setopt_array($call, [
            CURLOPT_POSTFIELDS     => json_encode(['id' => (string) $id]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        curl_multi_add_handle($multi, $call);
        $calls[] = [$call, "$event of $type $id"];
    }

    do {
        $state = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1);
        }
    } while ($running && $state === CURLM_OK);

    foreach ($calls as [$call, $label]) {
        $code = curl_getinfo($call, CURLINFO_RESPONSE_CODE);
        if ($code < 200 || $code >= 300) {
            $failed[] = $label;
        }
        curl_multi_remove_handle($multi, $call);
    }
    return $failed;
}

function deploy_changes(array $body): array
{
    $commit   = body_string($body, 'commit');
    $branches = string_list($body, 'data');
    $apps     = string_list($body, 'apps');

    if ($commit === '' && ! $branches && ! $apps) {
        fail('Send commit, data, apps, or more than one of them.', 400);
    }
    if ($commit !== '' && preg_match('/^[a-f0-9]{40}$/', $commit) !== 1) {
        fail('Send commit as the full id that git rev-parse HEAD prints.', 400);
    }

    $known = array_column(control('git', ['action' => 'data_list'])['branches'], 'kind', 'name');
    $plans = [];
    foreach ($branches as $branch) {
        if (($known[$branch] ?? '') !== 'export') {
            fail($branch . ' is not a data branch that can be deployed. Nothing was changed.');
        }
        $plan = plan_push($branch);
        if ($plan['create'] || $plan['update'] || $plan['delete'] || $plan['upload']) {
            $plans[$branch] = $plan['tip'];
        }
    }
    control('applications', ['action' => 'check', 'names' => $apps]);

    $result = ['message' => 'No code was synced.', 'advice' => [], 'applications' => []];
    if ($commit !== '') {
        $result = control('git', ['action' => 'sync', 'expected' => $commit]);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    $data = [];
    foreach ($plans as $branch => $tip) {
        $applied = push_data($branch, $tip);
        $data[]  = [
            'branch'       => $branch,
            'backup'       => $applied['backup'],
            'records'      => count($applied['events']),
            'failed'       => $applied['failed'],
            'hooks_failed' => call_hooks($applied['events']),
        ];
    }

    $started = control('applications', ['action' => 'deploy_all', 'names' => array_values(array_unique([...$apps, ...$result['applications']]))]);

    return ['code' => $result['message'], 'data' => $data, 'unassigned' => $started['unassigned'], 'advice' => $result['advice'], 'builds' => $started['started'] ? builds() : []];
}

umask(0002);
ini_set('display_errors', '0');
header('Cache-Control: no-store');

if (! is_agent_request()) {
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
