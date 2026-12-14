<?php

require __DIR__ . '/_access.php';

const LOOMD_SOCKET = PROJECT_DIR . '/.loomd/loomd.sock';
const LOOM_COMPOSE = PROJECT_DIR . '/docker-compose.yml';

function is_loom(): bool
{
    return is_file(LOOM_COMPOSE)
    && preg_match('#^\s*-\s*(\./)?config/docker-compose\.loom\.yml\s*$#m', (string) file_get_contents(LOOM_COMPOSE)) === 1;
}

function loomd(array $request): ?array
{
    $conn = @stream_socket_client('unix://' . LOOMD_SOCKET, $errno, $errstr, 5);
    if ($conn === false) {
        return null;
    }

    stream_set_timeout($conn, 60);
    fwrite($conn, json_encode($request, JSON_UNESCAPED_SLASHES) . "\n");
    $line = fgets($conn);
    fclose($conn);

    $data = json_decode((string) $line, true);
    return is_array($data) ? $data : ['status' => 'error', 'error_message' => 'loomd sent an invalid response.'];
}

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
    $data = loomd($request);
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

if (! is_loom()) {
    respond(['status' => 'success', 'is_loom' => false, 'agent' => false]);
}

if ($method === 'GET') {
    if (isset($_GET['job'])) {
        forward(['action' => 'job', 'id' => (string) $_GET['job'], 'offset' => max(0, (int) ($_GET['offset'] ?? 0))]);
    }
    $data = loomd(['action' => 'status']);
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

match ($action) {
    'env'                        => forward(['action' => 'env', 'name' => $name, 'port_base' => $base, 'values' => (object) $values]),
    'create'                     => forward(['action' => 'create', 'name' => $name, 'port_base' => $base, 'values' => (object) $values]),
    'start', 'stop', 'restart'   => forward(['action' => $action, 'thread' => $thread]),
    'vhost'                      => forward(['action' => 'vhost', 'thread' => $thread, 'services' => string_list($body['services'] ?? null), 'www' => string_list($body['www'] ?? null)]),
    'centrifugo', 'cronicle'     => forward(['action' => $action, 'thread' => $thread, 'enabled' => is_bool($body['enabled'] ?? null) ? $body['enabled'] : null]),
    default                      => respond(['status' => 'error', 'error_message' => 'Unknown action.'], 400),
};
