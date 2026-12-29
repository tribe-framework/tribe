<?php

const AGENT_KEY_MARKER = 'git_agent';

function agent_keys(): array
{
    $core = new \Tribe\Core;
    $ids  = $core->getIDs(['type' => 'apikey_record'], '', 'id', 'DESC', false);
    $keys = $ids ? ($core->getObjects($ids) ?: []) : [];

    return array_values(array_filter($keys, fn($key) => ($key['managed_by'] ?? '') === AGENT_KEY_MARKER && ! empty($key['apikey'])));
}

function agent_key(): string
{
    foreach (agent_keys() as $key) {
        if (! empty($key['readonly']) && ($key['content_privacy'] ?? '') === 'private') {
            return $key['apikey'];
        }
    }

    $apikey = bin2hex(random_bytes(32));
    $id     = (new \Tribe\Core)->pushObject([
        'type'            => 'apikey_record',
        'title'           => 'AI agent, deleted with the git token',
        'apikey'          => $apikey,
        'readonly'        => true,
        'managed_by'      => AGENT_KEY_MARKER,
        'content_privacy' => 'private',
    ]);

    return $id ? $apikey : fail('Could not create the agent key.');
}

function delete_agent_keys(): bool
{
    try {
        $core = new \Tribe\Core;
        foreach (agent_keys() as $key) {
            $core->deleteObject((int) $key['id']);
            if ($core->getObject($key['id'])) {
                $core->deleteObject((int) $key['id']);
            }
        }
        return agent_keys() === [];
    } catch (\Throwable $e) {
        error_log('[Git] ' . $e->getMessage());
        return false;
    }
}

function is_agent_request(): bool
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($header, 'Bearer ') !== 0) {
        return false;
    }

    foreach (agent_keys() as $key) {
        if (! empty($key['readonly']) && ($key['content_privacy'] ?? '') === 'private' && hash_equals($key['apikey'], trim(substr($header, 7)))) {
            return true;
        }
    }

    fail('This key cannot create data branches. Use the agent key from the Git page in Junction.', 403);
}
