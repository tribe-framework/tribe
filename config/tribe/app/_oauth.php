<?php

const OAUTH_DIR      = VERSIONS_DIR . '/oauth';
const CODE_SECONDS   = 300;
const ACCESS_SECONDS = 3600;
const GRANT_SECONDS  = 7776000;
const REPLAY_SECONDS = 60;
const HOSTED_APPS    = [
    'Claude'  => '#^https://claude\.(ai|com)/api/mcp/auth_callback$#',
    'ChatGPT' => '#^https://chatgpt\.com/(connector_platform_oauth_redirect|connector/oauth/[A-Za-z0-9_-]+)$#',
];
const LOCAL_APP      = '#^http://(localhost|127\.0\.0\.1)(:\d{1,5})?(/[A-Za-z0-9/_.-]*)$#';

function oauth_issuer(): string
{
    return rtrim(env_value('TRIBE_API_URL'), '/');
}

function oauth_resource(): string
{
    return oauth_issuer() . '/mcp.php';
}

function oauth_lock(string $name): mixed
{
    if (! is_dir(OAUTH_DIR) && ! @mkdir(OAUTH_DIR, 0770, true) && ! is_dir(OAUTH_DIR)) {
        fail('Could not create uploads/.versions/oauth. Run docker compose restart setup on the host.', 500);
    }
    $lock = fopen(OAUTH_DIR . '/' . $name . '.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX)) {
        fail('Could not lock uploads/.versions/oauth.', 500);
    }
    return $lock;
}

function oauth_write(string $name, string $content): void
{
    $temporary = OAUTH_DIR . '/' . $name . '.' . bin2hex(random_bytes(6));
    if (@file_put_contents($temporary, $content) !== strlen($content) || ! chmod($temporary, 0640) || ! rename($temporary, OAUTH_DIR . '/' . $name)) {
        @unlink($temporary);
        fail('Could not write to uploads/.versions/oauth.', 500);
    }
}

function oauth_key(): string
{
    $key = trim((string) @file_get_contents(OAUTH_DIR . '/key'));
    if ($key !== '') {
        return $key;
    }
    $lock = oauth_lock('key');
    $key  = trim((string) @file_get_contents(OAUTH_DIR . '/key'));
    if ($key === '') {
        $key = bin2hex(random_bytes(32));
        oauth_write('key', $key);
    }
    fclose($lock);
    return $key;
}

function password_mark(): string
{
    return hash_hmac('sha256', 'tribe-oauth', env_value('JUNCTION_PASSWORD'));
}

function read_grants(): array
{
    $grants = json_decode((string) @file_get_contents(OAUTH_DIR . '/grants.json'), true);
    $mark   = password_mark();
    return array_filter(is_array($grants) ? $grants : [], fn($grant) => $grant['expires'] > time() && hash_equals($mark, $grant['mark']));
}

function change_grants(Closure $change): mixed
{
    $lock   = oauth_lock('grants');
    $grants = read_grants();
    $result = $change($grants);
    oauth_write('grants.json', json_encode($grants, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    fclose($lock);
    return $result;
}

function secret_hash(string $secret): string
{
    return hash('sha256', $secret);
}

function base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function app_of(string $redirect): string
{
    foreach (HOSTED_APPS as $name => $pattern) {
        if (preg_match($pattern, $redirect) === 1) {
            return $name;
        }
    }
    return preg_match(LOCAL_APP, $redirect) === 1 ? 'An app on this computer' : '';
}

function issue_client(array $redirects): string
{
    $payload = base64url(json_encode($redirects, JSON_UNESCAPED_SLASHES));
    return $payload . '.' . base64url(hash_hmac('sha256', $payload, oauth_key(), true));
}

function client_redirects(string $client): array
{
    [$payload, $signature] = explode('.', $client, 2) + ['', ''];
    if (! hash_equals(base64url(hash_hmac('sha256', $payload, oauth_key(), true)), $signature)) {
        return [];
    }
    $redirects = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
    return is_array($redirects) ? $redirects : [];
}

function redirect_matches(string $redirect, array $registered): bool
{
    $plain = fn(string $uri) => preg_match(LOCAL_APP, $uri, $part) === 1 ? $part[1] . $part[3] : $uri;
    return app_of($redirect) !== '' && in_array($plain($redirect), array_map($plain, $registered), true);
}

function issue_tokens(array &$grant): array
{
    $access           = 'mcp_' . bin2hex(random_bytes(32));
    $refresh          = 'mcpr_' . bin2hex(random_bytes(32));
    $now              = time();
    $grant['access']  = [...array_slice(array_filter($grant['access'], fn($token) => $token['expires'] > $now), -4), ['hash' => secret_hash($access), 'expires' => $now + ACCESS_SECONDS]];
    $grant['refresh'] = secret_hash($refresh);
    $grant['expires'] = $now + GRANT_SECONDS;
    $grant['used_at'] = $now;

    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => ACCESS_SECONDS, 'refresh_token' => $refresh, 'scope' => $grant['level'] === 'deploy' ? 'read write' : 'read'];
}

function oauth_level(string $token): string
{
    $hash = secret_hash($token);
    foreach (read_grants() as $id => $grant) {
        foreach ($grant['access'] as $access) {
            if (hash_equals($access['hash'], $hash) && $access['expires'] > time()) {
                if (time() - $grant['used_at'] > 300) {
                    change_grants(function (array &$grants) use ($id) {
                        if (isset($grants[$id])) {
                            $grants[$id]['used_at'] = time();
                        }
                    });
                }
                return $grant['level'];
            }
        }
    }
    return '';
}
