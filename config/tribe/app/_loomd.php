<?php

require __DIR__ . '/_access.php';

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
    return is_array($data) ? $data : ['status' => 'error', 'error_message' => 'loomd sent an invalid response.'];
}
