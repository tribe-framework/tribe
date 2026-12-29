<?php

const TRIBE_DIR    = __DIR__;
const VERSIONS_DIR = '/var/www/versions';
const PHP_CLI      = '/usr/local/bin/php';
const PROJECT_DIR  = '/var/www/project';

function load_env_file(string $path): void
{
    if (! is_file($path)) {
        return;
    }

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key           = trim($key);
        $value         = trim(trim($value), "\"'");
        if ($key === '') {
            continue;
        }

        $_ENV[$key] = $value;
        putenv("$key=$value");
    }
}

function env_value(string $key): string
{
    $value = $_ENV[$key] ?? getenv($key);
    return ($value === false || $value === null) ? '' : (string) $value;
}

function normalized_origin(?string $url): ?string
{
    if (! $url) {
        return null;
    }

    $parts = parse_url(trim($url));
    if (empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    $host   = strtolower($parts['host']);
    $port   = $parts['port'] ?? null;

    if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
        $port = null;
    }

    return $scheme . '://' . $host . ($port ? ':' . $port : '');
}

function trusted_origins(): array
{
    $origins  = [];
    $junction = normalized_origin(env_value('JUNCTION_URL'));
    if ($junction) {
        $origins[] = $junction;
    }

    $port = env_value('JUNCTION_PORT');
    if ($port !== '' && ctype_digit($port)) {
        $origins[] = 'http://localhost:' . $port;
        $origins[] = 'http://127.0.0.1:' . $port;
    }

    return array_values(array_unique($origins));
}

function origin_is_trusted(?string $origin): bool
{
    $normalized = normalized_origin($origin);
    return $normalized !== null && in_array($normalized, trusted_origins(), true);
}

function request_origin_is_trusted(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        return origin_is_trusted($origin);
    }

    return ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin';
}

function apply_cors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && origin_is_trusted($origin)) {
        header('Access-Control-Allow-Origin: ' . normalized_origin($origin));
        header('Access-Control-Allow-Credentials: true');
    }

    header('Access-Control-Allow-Headers: Content-Type, Accept');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Vary: Origin', false);
}

function junction_name(): string
{
    return ucwords(trim(preg_replace('/[-_]+/', ' ', env_value('JUNCTION_SLUG') ?: 'junction')));
}

function brand_text(string $text): string
{
    return strtr($text, [
        'a Tribe project'  => 'a valid project',
        'Tribe folder'     => 'project folder',
        'Tribe core'       => 'Core',
        'Tribe\\'          => 'Tribe\\',
        'Tribe API'        => 'API',
        'Tribe'            => 'Framework',
        'Junction'         => junction_name(),
    ]);
}

function brand_fields(array $data): array
{
    foreach (['urls', 'fields'] as $list) {
        foreach ($data[$list] ?? [] as $index => $field) {
            foreach (array_intersect(['label', 'hint'], array_keys($field)) as $key) {
                $data[$list][$index][$key] = brand_text((string) $field[$key]);
            }
        }
    }
    if (is_string($data['job']['error'] ?? null)) {
        $data['job']['error'] = brand_text($data['job']['error']);
    }
    return $data;
}

function respond(array $data, int $status = 200): never
{
    foreach (['message', 'error_message'] as $key) {
        if (is_string($data[$key] ?? null)) {
            $data[$key] = brand_text($data[$key]);
        }
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function run_command(array $command, string $cwd): array
{
    $env = [
        'PATH'                     => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
        'HOME'                     => VERSIONS_DIR,
        'COMPOSER_HOME'            => VERSIONS_DIR . '/.composer',
        'COMPOSER_NO_INTERACTION'  => '1',
        'COMPOSER_MEMORY_LIMIT'    => '-1',
        'COMPOSER_ALLOW_SUPERUSER' => '1',
    ];

    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (! is_resource($process)) {
        return [1, 'Could not start: ' . implode(' ', $command)];
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);

    return [$code, (string) $output];
}

function vendor_is_healthy(): bool
{
    if (! is_file(TRIBE_DIR . '/vendor/autoload.php')) {
        return false;
    }

    $probe  = 'require "vendor/autoload.php"; exit(class_exists("Tribe\\\\Auth") && class_exists("Tribe\\\\API") && class_exists("Dotenv\\\\Dotenv") ? 0 : 3);';
    [$code] = run_command([PHP_CLI, '-r', $probe], TRIBE_DIR);
    return $code === 0;
}

function fallback_session_is_valid(): bool
{
    $password = env_value('JUNCTION_PASSWORD');
    if (empty($_COOKIE['tribe_session']) || $password === '') {
        return false;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start([
            'name'             => 'tribe_session',
            'use_strict_mode'  => 1,
            'use_only_cookies' => 1,
            'use_trans_sid'    => 0,
            'gc_maxlifetime'   => 43200,
            'read_and_close'   => true,
        ]);
    }

    $data = $_SESSION ?? [];
    $now  = time();

    return ! empty($data['apikey'])
    && hash_equals((string) ($data['fingerprint'] ?? ''), hash_hmac('sha256', 'tribe-session', $password))
    && ($now - (int) ($data['created'] ?? 0)) < 604800
    && ($now - (int) ($data['last_seen'] ?? 0)) < 43200;
}

function is_authorized(): bool
{
    if (! request_origin_is_trusted()) {
        return false;
    }

    if (vendor_is_healthy()) {
        try {
            require_once TRIBE_DIR . '/vendor/autoload.php';
            return \Tribe\Auth::isLoggedIn();
        } catch (\Throwable $e) {
            return fallback_session_is_valid();
        }
    }

    return fallback_session_is_valid();
}

function begin_request(string $deniedMessage): string
{
    load_env_file(TRIBE_DIR . '/.env');
    apply_cors();
    header('Cache-Control: no-store');

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if (! is_authorized()) {
        respond(['status' => 'error', 'error_message' => $deniedMessage], 403);
    }

    return $method;
}
