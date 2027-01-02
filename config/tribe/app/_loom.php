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
