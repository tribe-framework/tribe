<?php

require __DIR__ . '/_access.php';

const ACCESS_SOCKET = '/var/www/loom-access/access.sock';
const OPTIONAL_DIR  = VERSIONS_DIR . '/optional';
const OPTIONAL      = ['centrifugo' => 'Centrifugo', 'cronicle' => 'Cronicle'];

function compose_includes(string $path): bool
{
    $compose = PROJECT_DIR . '/docker-compose.yml';
    return is_file($compose)
    && preg_match('#^\s*-\s*(\./)?' . preg_quote($path, '#') . '\s*$#m', (string) file_get_contents($compose)) === 1;
}

function loomd(string $socket, array $request): ?array
{
    $conn = @stream_socket_client('unix://' . $socket, $errno, $errstr, 5);
    if ($conn === false) {
        return null;
    }

    stream_set_timeout($conn, 60);
    fwrite($conn, json_encode($request, JSON_UNESCAPED_SLASHES) . "\n");
    $line = fgets($conn);
    fclose($conn);

    $data = json_decode((string) $line, true);
    return is_array($data) ? brand_fields($data) : ['status' => 'error', 'error_message' => 'loomd sent an invalid response.'];
}

function mode(): string
{
    return match (true) {
        compose_includes('config/docker-compose.thread.yml') => 'thread',
        compose_includes('config/docker-compose.loom.yml')   => 'loom',
        default                                              => 'tribe',
    };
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
        'error'  => match (true) {
            $result !== 'error' => null,
            $name === 'up'      => 'docker compose up -d failed. Run it on the host.',
            default             => "$label could not be switched $state.",
        },
    ];
    if ($offset === null) {
        return $job;
    }
    $log = $request !== '' ? '' : (string) @file_get_contents(OPTIONAL_DIR . '/log');
    return $job + ['log' => substr($log, $offset), 'offset' => strlen($log)];
}

function request_job(string $name, string $state): array
{
    if (! switcher_is_running()) {
        return ['status' => 'error', 'error_message' => 'The setup container is not running. Run docker compose up -d on the host.', 'code' => 503];
    }
    if ((optional_job()['state'] ?? '') === 'running') {
        return ['status' => 'error', 'error_message' => 'Another switch is still running.', 'code' => 409];
    }

    $temporary = OPTIONAL_DIR . '/request.' . bin2hex(random_bytes(4));
    if (@file_put_contents($temporary, bin2hex(random_bytes(6)) . ' ' . $name . ' ' . $state . "\n") === false
        || ! rename($temporary, OPTIONAL_DIR . '/request')) {
        return ['status' => 'error', 'error_message' => 'Could not write the request for the setup container.', 'code' => 500];
    }
    return ['status' => 'success', 'job' => optional_job()];
}
