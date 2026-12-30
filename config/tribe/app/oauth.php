<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_oauth.php';

function refuse(string $error, string $description, int $status = 400): never
{
    respond(['error' => $error, 'error_description' => $description], $status);
}

function param(string $key): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($value) ? $value : '';
}

function register_client(): never
{
    $redirects = json_body()['redirect_uris'] ?? null;
    if (! is_array($redirects) || ! $redirects || count($redirects) > 10 || array_filter($redirects, fn($uri) => ! is_string($uri) || app_of($uri) === '')) {
        refuse('invalid_redirect_uri', 'Only Claude, ChatGPT and apps on the computer of the user can connect.');
    }
    $redirects = array_values($redirects);
    respond([
        'client_id'                  => issue_client($redirects),
        'client_id_issued_at'        => time(),
        'client_name'                => app_of($redirects[0]),
        'redirect_uris'              => $redirects,
        'grant_types'                => ['authorization_code', 'refresh_token'],
        'response_types'             => ['code'],
        'token_endpoint_auth_method' => 'none',
    ], 201);
}

function page(string $title, string $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    $title = htmlspecialchars($title);
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>$title</title>
<style>
:root { color-scheme: light dark; --page: #fff7ee; --pane: #ffffff; --ink: #001621; --muted: #4d5f68; --line: #cfd6d9; --accent: #40b2ff; --bad: #b3261e; }
@media (prefers-color-scheme: dark) { :root { --page: #001621; --pane: #0b2430; --ink: #f4f1ec; --muted: #a9b8bf; --line: #2c4552; --bad: #ff9a91; } }
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; background: var(--page); color: var(--ink); font: 16px/1.5 system-ui, sans-serif; }
main { width: 100%; max-width: 420px; padding: 28px; background: var(--pane); border: 1px solid var(--line); }
h1 { margin: 0 0 8px; font-size: 24px; line-height: 1.25; font-weight: 600; }
p { margin: 0 0 20px; color: var(--muted); }
fieldset { margin: 0 0 20px; padding: 0; border: 0; }
legend, .label { display: block; margin-bottom: 6px; padding: 0; font-weight: 600; }
.choice { display: grid; grid-template-columns: 20px 1fr; gap: 0 10px; padding: 12px 0; border-top: 1px solid var(--line); cursor: pointer; }
.choice input { margin: 4px 0 0; width: 16px; height: 16px; accent-color: var(--accent); }
.choice small { grid-column: 2; color: var(--muted); font-size: 14px; }
input[type=password] { width: 100%; padding: 10px 12px; border: 1px solid var(--muted); background: transparent; color: inherit; font: inherit; }
.bad { color: var(--bad); }
.actions { display: flex; align-items: center; gap: 20px; margin-top: 24px; }
button { padding: 10px 20px; border: 0; background: var(--accent); color: #001621; font: inherit; font-weight: 600; cursor: pointer; }
a { color: inherit; }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
</style>
</head>
<body><main>$body</main></body>
</html>
HTML;
    exit;
}

function send_back(string $redirect, array $answer): never
{
    header('Location: ' . $redirect . '?' . http_build_query($answer + ['state' => param('state'), 'iss' => oauth_issuer()]), true, 303);
    exit;
}

function consent(string $app, string $redirect, string $error = '', int $status = 200): never
{
    $safe   = fn(string $text) => htmlspecialchars($text, ENT_QUOTES);
    $name   = $safe(junction_name());
    $hidden = '';
    foreach (['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'] as $key) {
        if (param($key) !== '') {
            $hidden .= '<input type="hidden" name="' . $key . '" value="' . $safe(param($key)) . '">';
        }
    }
    $error  = $error === '' ? '' : '<p class="bad" role="alert">' . $safe($error) . '</p>';
    $cancel = $safe($redirect . '?' . http_build_query(['error' => 'access_denied', 'state' => param('state'), 'iss' => oauth_issuer()]));
    $writes = param('access') === 'deploy' ? ' checked' : '';
    $reads  = $writes === '' ? ' checked' : '';
    $host   = $safe((string) parse_url($redirect, PHP_URL_HOST));

    page("Connect $app", <<<HTML
<h1>Connect {$safe($app)} to $name</h1>
<p>After you connect, you return to $host.</p>
$error
<form method="post">
$hidden
<fieldset>
<legend>Access</legend>
<label class="choice"><input type="radio" name="access" value="read"$reads><span>Read only</span><small>It can see everything, and cannot change anything.</small></label>
<label class="choice"><input type="radio" name="access" value="deploy"$writes><span>All access</span><small>It can see everything, and can also edit records, structure and code. Edits are live at once.</small></label>
</fieldset>
<label class="label" for="password">$name password</label>
<input id="password" type="password" name="password" autocomplete="current-password" required autofocus>
<div class="actions"><button>Connect</button><a href="$cancel">Cancel</a></div>
</form>
HTML, $status);
}

function authorize(string $method): never
{
    $redirect = param('redirect_uri');
    $app      = app_of($redirect);
    if (! redirect_matches($redirect, client_redirects(param('client_id')))) {
        page('This app cannot connect', '<h1>This app cannot connect</h1><p>Remove it in the app where you started, then add it again.</p>', 400);
    }
    if (param('response_type') !== 'code') {
        send_back($redirect, ['error' => 'unsupported_response_type']);
    }
    if (param('code_challenge_method') !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/', param('code_challenge')) !== 1) {
        send_back($redirect, ['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
    }
    if (! in_array(rtrim(param('resource'), '/'), ['', oauth_resource(), oauth_issuer()], true)) {
        send_back($redirect, ['error' => 'invalid_target']);
    }
    if ($method === 'GET') {
        consent($app, $redirect);
    }

    require_once TRIBE_DIR . '/_init.php';
    $password         = $_POST['password'] ?? '';
    [$status, $login] = \Tribe\Auth::login(is_string($password) ? $password : '');
    if ($status !== 200) {
        consent($app, $redirect, $login['error'] ?? 'This password is not correct.', $status);
    }

    $code = bin2hex(random_bytes(32));
    change_grants(function (array &$grants) use ($app, $redirect, $code) {
        $now                               = time();
        $grants[bin2hex(random_bytes(8))] = [
            'app'       => $app,
            'level'     => ($_POST['access'] ?? '') === 'deploy' ? 'deploy' : 'read',
            'mark'      => password_mark(),
            'client'    => secret_hash(param('client_id')),
            'redirect'  => $redirect,
            'challenge' => param('code_challenge'),
            'code'      => secret_hash($code),
            'access'    => [],
            'refresh'   => '',
            'created'   => $now,
            'used_at'   => $now,
            'expires'   => $now + CODE_SECONDS,
        ];
    });
    send_back($redirect, ['code' => $code]);
}

function exchange(): never
{
    $type   = param('grant_type');
    $secret = param($type === 'refresh_token' ? 'refresh_token' : 'code');
    if (! in_array($type, ['authorization_code', 'refresh_token'], true)) {
        refuse('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    }

    $tokens = change_grants(function (array &$grants) use ($type, $secret) {
        $hash = secret_hash($secret);
        foreach ($grants as $id => &$grant) {
            $mine = hash_equals($grant['client'], secret_hash(param('client_id')));

            if ($type === 'authorization_code' && hash_equals($grant['code'], $hash)) {
                $valid = $mine && $grant['refresh'] === '' && $grant['redirect'] === param('redirect_uri')
                    && hash_equals($grant['challenge'], base64url(hash('sha256', param('code_verifier'), true)));
                if (! $valid) {
                    unset($grants[$id]);
                    return null;
                }
                return issue_tokens($grant);
            }

            if ($type === 'refresh_token' && $secret !== '' && $mine) {
                $last = $grant['last'] ?? ['hash' => '', 'at' => 0];
                if (hash_equals($grant['refresh'], $hash)) {
                    $grant['last'] = ['hash' => $hash, 'at' => time()];
                    return issue_tokens($grant);
                }
                if (hash_equals($last['hash'], $hash)) {
                    if (time() - $last['at'] <= REPLAY_SECONDS) {
                        return issue_tokens($grant);
                    }
                    unset($grants[$id]);
                    return null;
                }
            }
        }
        return null;
    });

    $tokens ? respond($tokens) : refuse('invalid_grant', 'Connect the app again.');
}

umask(0007);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
load_env_file(TRIBE_DIR . '/.env');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$issuer = oauth_issuer();

match ($method . ' ' . ($_SERVER['PATH_INFO'] ?? '')) {
    'GET /server'                       => respond([
        'issuer'                                         => $issuer,
        'authorization_endpoint'                         => $issuer . '/oauth.php/authorize',
        'token_endpoint'                                 => $issuer . '/oauth.php/token',
        'registration_endpoint'                          => $issuer . '/oauth.php/register',
        'scopes_supported'                               => ['read', 'write'],
        'response_types_supported'                       => ['code'],
        'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported'               => ['S256'],
        'token_endpoint_auth_methods_supported'          => ['none'],
        'authorization_response_iss_parameter_supported' => true,
    ]),
    'GET /resource'                     => respond([
        'resource'                 => oauth_resource(),
        'authorization_servers'    => [$issuer],
        'scopes_supported'         => ['read', 'write'],
        'bearer_methods_supported' => ['header'],
    ]),
    'POST /register'                    => register_client(),
    'GET /authorize', 'POST /authorize' => authorize($method),
    'POST /token'                       => exchange(),
    default                             => refuse('invalid_request', 'Unknown address.', 404),
};
