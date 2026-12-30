<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_oauth.php';

function connections(): array
{
    $grants = array_filter(read_grants(), fn($grant) => $grant['refresh'] !== '');
    return ['status' => 'success', 'address' => oauth_resource(), 'connections' => array_values(array_map(fn($id, $grant) => [
        'id'         => (string) $id,
        'app'        => $grant['app'],
        'level'      => $grant['level'],
        'created_at' => $grant['created'],
        'used_at'    => $grant['used_at'],
    ], array_keys($grants), $grants))];
}

umask(0007);
$method = begin_request('Sign in to Junction to manage connected apps.');

if ($method === 'POST') {
    $id = body_string(json_body(), 'disconnect');
    change_grants(function (array &$grants) use ($id) {
        unset($grants[$id]);
    });
} elseif ($method !== 'GET') {
    fail('Unsupported method.', 405);
}

respond(connections());
