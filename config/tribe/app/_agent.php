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

function is_agent_request(): bool
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '') {
        return false;
    }

    load_env_file(TRIBE_DIR . '/.env');
    $token = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';
    if ($token === '' || ! control('git', ['action' => 'authorize', 'token' => $token])['authorized']) {
        fail('The token is not valid. Copy the current one from the Git page in Junction.', 403);
    }

    return true;
}
