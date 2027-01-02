<?php

require __DIR__ . '/_loom.php';

function backup(array $request): never
{
    $request = ['action' => 'backup'] + $request;
    $data    = loomd(LOOMD_SOCKET, $request);
    if ($data === null || ($data['error_message'] ?? '') === 'Unknown action.') {
        respond(agent_missing());
    }
    respond(['is_loom' => true, 'agent' => true] + $data, ($data['status'] ?? '') === 'success' ? 200 : 422);
}

$method = begin_request('Sign in to Junction to manage backups.');

if (! compose_includes('config/docker-compose.loom.yml')) {
    respond(['status' => 'success', 'is_loom' => false, 'agent' => false]);
}

if ($method === 'GET') {
    backup(isset($_GET['job'])
        ? ['task' => 'job', 'id' => (string) $_GET['job'], 'offset' => max(0, (int) ($_GET['offset'] ?? 0))]
        : ['task' => 'status']);
}

if ($method !== 'POST') {
    respond(['status' => 'error', 'error_message' => 'Unsupported method.'], 405);
}

$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$text = fn(string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
$task = $text('action');

match ($task) {
    'set'           => backup(['task' => $task, 'folder' => $text('folder'), 'daily' => ($body['daily'] ?? null) === true, 'at' => $text('at')]),
    'run', 'update' => backup(['task' => $task]),
    'contents'      => backup(['task' => $task, 'snapshot' => $text('snapshot')]),
    'restore'       => backup(['task' => $task, 'snapshot' => $text('snapshot'), 'name' => $text('name')]),
    default         => respond(['status' => 'error', 'error_message' => 'Unknown action.'], 400),
};
