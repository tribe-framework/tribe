<?php

require_once __DIR__ . '/_access.php';

const APPLICATIONS_DIR = PROJECT_DIR . '/applications';

function fail(string $message, int $status = 422): never
{
    if (defined('FAIL_THROWS')) {
        throw new RuntimeException($message);
    }
    respond(['status' => 'error', 'error_message' => $message], $status);
}

function control(string $service, array $request): array
{
    $secret  = trim((string) @file_get_contents(VERSIONS_DIR . '/' . $service . '/secret'));
    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nConnection: close\r\nX-Control-Secret: $secret\r\n",
        'content'       => json_encode($request, JSON_UNESCAPED_SLASHES),
        'timeout'       => 300,
        'ignore_errors' => true,
    ]]);

    $response = @file_get_contents('http://' . env_value('PROJECT_NAME') . '_' . $service . ':4000/', false, $context);
    $data     = $response === false ? null : json_decode($response, true);
    if (! is_array($data)) {
        fail('The ' . $service . ' container is not running. Run docker compose up -d on the host.', 503);
    }
    if (($data['status'] ?? '') !== 'success') {
        fail($data['error_message'] ?? 'The request failed.');
    }

    return $data;
}

function json_body(): array
{
    $body = json_decode((string) file_get_contents('php://input'), true);
    return is_array($body) ? $body : [];
}

function body_string(array $body, string $key): string
{
    return is_string($body[$key] ?? null) ? $body[$key] : '';
}
