<?php

require __DIR__ . '/_loomd.php';

const LOOMD_SOCKET = PROJECT_DIR . '/.loomd/loomd.sock';

function agent_missing(): array
{
    return [
        'status'        => 'success',
        'is_loom'       => true,
        'agent'         => false,
        'project_dir'   => PROJECT_DIR,
        'error_message' => 'loomd is not running. Run sudo node loomd install once in the Loom folder.',
    ];
}

function forward(array $request): never
{
    $data = loomd(LOOMD_SOCKET, $request);
    if ($data === null) {
        respond(agent_missing(), 503);
    }
    respond(['is_loom' => true, 'agent' => true] + $data, ($data['status'] ?? '') === 'success' ? 200 : 422);
}

function string_list(mixed $value): array
{
    return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
}

$method = begin_request('Sign in to Junction to manage Threads.');

if (! compose_includes('config/docker-compose.loom.yml')) {
    respond(['status' => 'success', 'is_loom' => false, 'agent' => false]);
}

if ($method === 'GET') {
    if (isset($_GET['job'])) {
        forward(['action' => 'job', 'id' => (string) $_GET['job'], 'offset' => max(0, (int) ($_GET['offset'] ?? 0))]);
    }
    $data = loomd(LOOMD_SOCKET, ['action' => 'status']);
    respond($data === null ? agent_missing() : ['is_loom' => true, 'agent' => true] + $data);
}

if ($method !== 'POST') {
    respond(['status' => 'error', 'error_message' => 'Unsupported method.'], 405);
}

$body   = json_decode((string) file_get_contents('php://input'), true) ?: [];
$action = is_string($body['action'] ?? null) ? $body['action'] : '';
$values = is_array($body['values'] ?? null) ? array_filter($body['values'], 'is_string') : [];
$base   = isset($body['port_base']) && is_numeric($body['port_base']) ? (int) $body['port_base'] : null;
$name   = is_string($body['name'] ?? null) ? $body['name'] : '';
$thread = is_string($body['thread'] ?? null) ? $body['thread'] : '';
$slug   = is_string($body['slug'] ?? null) ? ['slug' => $body['slug']] : [];

match ($action) {
    'env'                        => forward(['action' => 'env', 'name' => $name, 'port_base' => $base, 'values' => (object) $values] + $slug),
    'create'                     => forward(['action' => 'create', 'name' => $name, 'port_base' => $base, 'values' => (object) $values] + $slug),
    'start', 'stop', 'restart'   => forward(['action' => $action, 'thread' => $thread]),
    'vhost'                      => forward(['action' => 'vhost', 'thread' => $thread, 'services' => string_list($body['services'] ?? null), 'www' => string_list($body['www'] ?? null)]),
    'centrifugo', 'cronicle'     => forward(['action' => $action, 'thread' => $thread, 'enabled' => is_bool($body['enabled'] ?? null) ? $body['enabled'] : null]),
    default                      => respond(['status' => 'error', 'error_message' => 'Unknown action.'], 400),
};
