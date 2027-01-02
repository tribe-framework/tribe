<?php

require __DIR__ . '/_loomd.php';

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
    return brand_fields(['urls' => $urls])['urls'];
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

function request_switch(string $name, bool $enabled): never
{
    $data = request_job($name, $enabled ? 'on' : 'off');
    $code = $data['code'] ?? 200;
    unset($data['code']);
    respond($data, $code);
}

function forward(array $request): never
{
    $data = loomd(ACCESS_SOCKET, $request) ?? ['status' => 'error', 'error_message' => 'loomd is not running on this server.'];
    respond($data, ($data['status'] ?? '') === 'success' ? 200 : 422);
}

$method = begin_request('Sign in to Junction to view access.');
$mode   = mode();

if ($method === 'GET' && isset($_GET['mode'])) {
    respond(['status' => 'success', 'mode' => $mode]);
}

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
