<?php
require __DIR__ . '/_init.php';

$api = new \Tribe\API;

function fail(\Tribe\API $api, int $status, string $title, string $detail): never
{
    $api->json(['success' => false, 'errors' => [['status' => (string) $status, 'title' => $title, 'detail' => $detail]]])->send($status);
    exit;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method !== 'GET' && $method !== 'POST') {
    fail($api, 405, 'Method Not Allowed', 'Search supports GET and POST only.');
}

if (! class_exists(\Tribe\SearchIndexer::class)) {
    fail($api, 503, 'Search Unavailable', 'Update tribe/core to use search.');
}

$input    = $_GET + $api->body();
$allowed  = $api->allowsPublicRead();
$loggedIn = \Tribe\Auth::isLoggedIn();
$public   = ! $loggedIn || filter_var($input['public'] ?? false, FILTER_VALIDATE_BOOLEAN);
$query    = is_string($input['q'] ?? null) ? trim($input['q']) : '';
$groups   = $public ? ['records', 'files'] : ['records', 'files', 'applications'];
$group    = $input['group'] ?? null;
$page     = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1, 'max_range' => 1000]]);
$perPage  = filter_var($input['per_page'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 50]]);

if (! $loggedIn && ! $allowed) {
    fail($api, 403, 'Forbidden', 'This project does not allow reading without an API key.');
}

if ($query === '') {
    fail($api, 400, 'Bad Request', 'The parameter q is required.');
}

if ($group !== null && ! in_array($group, $groups, true)) {
    fail($api, 400, 'Bad Request', 'group must be one of: ' . implode(', ', $groups) . '.');
}

header('Vary: Cookie', false);
if ($loggedIn) {
    header('Cache-Control: private, no-store');
}

$result = (new \Tribe\Typesense)->search($query, [
    'groups'   => $group === null ? $groups : [$group],
    'public'   => $public,
    'page'     => $page,
    'per_page' => $perPage,
]);

if ($result === null) {
    fail($api, 503, 'Search Unavailable', 'The search index is not reachable or has not been built yet.');
}

$response = [
    'success'     => true,
    'query'       => $query,
    'public_only' => $public,
    'page'        => $page,
    'per_page'    => $perPage,
] + $result;

if ($loggedIn) {
    $response['index'] = \Tribe\SearchIndexer::status();
}

$api->json($response)->send(200);
