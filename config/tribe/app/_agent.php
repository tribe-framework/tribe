<?php

function delete_agent_keys(): bool
{
    try {
        $core = new \Tribe\Core;
        $ids  = $core->getIDs(['type' => 'apikey_record', 'managed_by' => 'git_agent'], '', 'id', 'DESC', false, [], false, false, '=');
        foreach (array_column($ids ?: [], 'id') as $id) {
            $core->deleteObject((int) $id);
            if ($core->getObject($id)) {
                $core->deleteObject((int) $id);
            }
        }
        return true;
    } catch (\Throwable $e) {
        error_log('[Git] ' . $e->getMessage());
        return false;
    }
}

function agent_level(string $token): string
{
    return $token === '' ? '' : control('git', ['action' => 'authorize', 'token' => $token])['level'];
}

function is_agent_request(bool $writes = false): bool
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '') {
        return false;
    }

    load_env_file(TRIBE_DIR . '/.env');
    $token = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';
    $level = agent_level($token);
    if ($level === '') {
        fail('The token is not valid. Copy the current one from the Git page in Junction.', 403);
    }
    if ($writes && $level !== 'deploy') {
        fail('This token is read-only. Ask the user for the all access URL from the Git page in Junction.', 403);
    }

    return true;
}
