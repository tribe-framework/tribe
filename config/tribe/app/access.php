<?php

require __DIR__ . '/_loomd.php';

const ACCESS_SOCKET = '/var/www/loom-access/access.sock';
const OPTIONAL_DIR  = VERSIONS_DIR . '/optional';
const OPTIONAL      = ['centrifugo' => 'Centrifugo', 'cronicle' => 'Cronicle'];

function mode(): string
{
    return match (true) {
        compose_includes('config/docker-compose.thread.yml') => 'thread',
        compose_includes('config/docker-compose.loom.yml')   => 'loom',
        default                                              => 'tribe',
    };
}

function optional_file(string $name): string
{
    return 'config/' . $name . '/docker-compose.' . $name . '.yml';
}

function optional_is_on(string $name): bool
{
    return compose_includes(optional_file($name));
}

function env_urls(string $mode): array
{
    $labels = [
        'TRIBE_API_URL'       => 'Tribe API URL',
        'TRIBE_API_URL_ALIAS' => 'Tribe API URL Alias',
        'JUNCTION_URL'        => 'Junction URL',
        'DIST_URL'            => 'Dist URL',
        'DIST_PHP_URL'        => 'Dist PHP URL',
        'SERVE_URL'           => 'Serve URL',
        'CENTRIFUGO_URL'      => 'Centrifugo URL',
        'PLAUSIBLE_BASE_URL'  => 'Plausible Base URL',
    ];
    if ($mode !== 'thread') {
        unset($labels['TRIBE_API_URL_ALIAS']);
    }
    if (! optional_is_on('centrifugo')) {
        unset($labels['CENTRIFUGO_URL']);
    }
    if ($mode !== 'loom' || ! optional_is_on('plausible')) {
        unset($labels['PLAUSIBLE_BASE_URL']);
    }

    $urls = [];
    foreach ($labels as $key => $label) {
        $urls[] = ['key' => $key, 'label' => $label, 'value' => trim(env_value($key)), 'editable' => false];
    }
    return $urls;
}

function services(string $mode): array
{
    $bind   = env_value('ADMIN_BIND_ADDRESS');
    $target = in_array($bind, ['', '0.0.0.0', '::'], true) ? '127.0.0.1' : (str_contains($bind, ':') ? "[$bind]" : $bind);
    $ports  = [
        'phpmyadmin' => env_value('PHPMYADMIN_PORT') ?: '12001',
        'centrifugo' => env_value('CENTRIFUGO_ADMIN_PORT'),
        'cronicle'   => env_value('CRONICLE_PORT') ?: '12007',
    ];

    $services = [];
    foreach (($mode === 'thread' ? [] : ['phpmyadmin' => 'phpMyAdmin']) + OPTIONAL as $name => $label) {
        $optional   = isset(OPTIONAL[$name]);
        $port       = $ports[$name];
        $services[] = [
            'name'      => $name,
            'label'     => $label,
            'optional'  => $optional,
            'on'        => ! $optional || optional_is_on($name),
            'available' => ! $optional || is_file(PROJECT_DIR . '/' . optional_file($name)),
            'url'       => ctype_digit($port) ? 'http://localhost:' . $port : null,
            'command'   => ctype_digit($port) ? "ssh -N -L $port:$target:$port -i ~/path/to/your.pem user@ipv4" : null,
        ];
    }
    return $services;
}

function switcher_is_running(): bool
{
    clearstatcache();
    return time() - (int) @filemtime(OPTIONAL_DIR . '/heartbeat') < 20;
}

function optional_job(?int $offset = null): ?array
{
    $request = trim((string) @file_get_contents(OPTIONAL_DIR . '/request'));
    $line    = $request !== '' ? $request . ' running' : trim((string) @file_get_contents(OPTIONAL_DIR . '/job'));
    $parts   = explode(' ', $line);
    if (count($parts) !== 4) {
        return null;
    }

    [$id, $name, $state, $result] = $parts;
    if ($result === 'running' && ! switcher_is_running()) {
        $result = 'error';
    }
    $label = OPTIONAL[$name] ?? $name;
    $job   = [
        'id'     => $id,
        'kind'   => $name,
        'thread' => env_value('PROJECT_NAME'),
        'state'  => $result,
        'error'  => $result === 'error' ? "$label could not be switched $state." : null,
    ];
    if ($offset === null) {
        return $job;
    }
    $log = $request !== '' ? '' : (string) @file_get_contents(OPTIONAL_DIR . '/log');
    return $job + ['log' => substr($log, $offset), 'offset' => strlen($log)];
}

function request_switch(string $name, bool $enabled): never
{
    if (! switcher_is_running()) {
        respond(['status' => 'error', 'error_message' => 'The setup container is not running. Run docker compose up -d on the host.'], 503);
    }
    if ((optional_job()['state'] ?? '') === 'running') {
        respond(['status' => 'error', 'error_message' => 'Another switch is still running.'], 409);
    }

    $temporary = OPTIONAL_DIR . '/request.' . bin2hex(random_bytes(4));
    if (@file_put_contents($temporary, bin2hex(random_bytes(6)) . ' ' . $name . ' ' . ($enabled ? 'on' : 'off') . "\n") === false
        || ! rename($temporary, OPTIONAL_DIR . '/request')) {
        respond(['status' => 'error', 'error_message' => 'Could not write the request for the setup container.'], 500);
    }
    respond(['status' => 'success', 'job' => optional_job()]);
}

function forward(array $request): never
{
    $data = loomd(ACCESS_SOCKET, $request) ?? ['status' => 'error', 'error_message' => 'loomd is not running on this server.'];
    respond($data, ($data['status'] ?? '') === 'success' ? 200 : 422);
}

$method = begin_request('Sign in to Junction to view access.');
$mode   = mode();

if ($method === 'GET') {
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    if ($mode !== 'thread') {
        if (isset($_GET['job'])) {
            $job = optional_job($offset);
            ($job['id'] ?? null) === $_GET['job']
                ? respond(['status' => 'success', 'job' => $job])
                : respond(['status' => 'error', 'error_message' => 'Unknown job.'], 422);
        }
        respond([
            'status'     => 'success',
            'mode'       => $mode,
            'editable'   => false,
            'can_switch' => switcher_is_running(),
            'urls'       => env_urls($mode),
            'services'   => services($mode),
            'job'        => optional_job(),
        ]);
    }
    if (isset($_GET['job'])) {
        forward(['action' => 'job', 'id' => (string) $_GET['job'], 'offset' => $offset]);
    }
    $data = loomd(ACCESS_SOCKET, ['action' => 'status']);
    if ($data === null) {
        $data = ['status' => 'success', 'editable' => false, 'can_switch' => false, 'urls' => env_urls($mode)];
    }
    respond($data + ['mode' => $mode, 'editable' => true, 'can_switch' => true, 'services' => services($mode)]);
}

if ($method !== 'POST') {
    respond(['status' => 'error', 'error_message' => 'Unsupported method.'], 405);
}

$body   = json_decode((string) file_get_contents('php://input'), true) ?: [];
$action = is_string($body['action'] ?? null) ? $body['action'] : '';

if (isset(OPTIONAL[$action])) {
    if (! is_bool($body['enabled'] ?? null)) {
        respond(['status' => 'error', 'error_message' => 'enabled must be true or false.'], 400);
    }
    if ($mode !== 'thread') {
        request_switch($action, $body['enabled']);
    }
    forward(['action' => $action, 'enabled' => $body['enabled']]);
}

if ($action !== 'set' || $mode !== 'thread') {
    respond(['status' => 'error', 'error_message' => 'Unknown action.'], 400);
}

forward([
    'action'   => 'set',
    'values'   => (object) (is_array($body['values'] ?? null) ? array_filter($body['values'], 'is_string') : []),
    'use_slug' => ($body['use_slug'] ?? null) === true,
]);
