<?php

require __DIR__ . '/_access.php';

const RANGES = [
    'days'   => ['interval' => 'day', 'count' => 30],
    'weeks'  => ['interval' => 'week', 'count' => 12],
    'months' => ['interval' => 'month', 'count' => 12],
];

function fail(string $message, int $status): never
{
    respond(['status' => 'error', 'error_message' => $message], $status);
}

function plausible_site(): array
{
    $parts = parse_url(trim(env_value('PLAUSIBLE_EMBED_URL'))) ?: [];
    if (empty($parts['scheme']) || empty($parts['host']) || ! preg_match('#^/(?:share/)?([^/]+)/?$#', $parts['path'] ?? '', $match)) {
        fail('PLAUSIBLE_EMBED_URL is not set to a Plausible shared link.', 503);
    }

    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (in_array($parts['host'], ['localhost', '127.0.0.1'], true)) {
        $origin = 'http://' . (env_value('LOOM_PROJECT_NAME') ?: env_value('PROJECT_NAME')) . '_plausible:8000';
    }

    parse_str($parts['query'] ?? '', $query);
    return [
        'url'  => $origin . '/api/stats/' . rawurlencode(rawurldecode($match[1])),
        'auth' => is_string($query['auth'] ?? null) ? ['auth' => $query['auth']] : [],
    ];
}

function plausible(string $path, array $params = []): mixed
{
    static $site;
    $site ??= plausible_site();

    $context  = stream_context_create(['http' => ['timeout' => 10, 'header' => "Accept: application/json\r\nUser-Agent: Tribe\r\n"]]);
    $response = @file_get_contents($site['url'] . $path . '?' . http_build_query($params + $site['auth']), false, $context);
    $data     = $response === false ? null : json_decode($response, true);
    if ($data === null) {
        fail('Plausible did not return any data.', 502);
    }

    return $data;
}

function points(array $params): array
{
    $graph = plausible('/main-graph', $params + ['metric' => 'visitors', 'with_imported' => 'true']);
    if (! is_array($graph['labels'] ?? null) || ! is_array($graph['plot'] ?? null) || count($graph['labels']) !== count($graph['plot'])) {
        fail('Plausible sent an unexpected response.', 502);
    }

    $points = array_map(fn($date, $value) => ['date' => $date, 'value' => (int) $value], $graph['labels'], $graph['plot']);
    return isset($graph['present_index']) ? array_slice($points, 0, $graph['present_index'] + 1) : $points;
}

function recent(string $interval, int $count): array
{
    $points = points([
        'period'   => 'custom',
        'interval' => $interval,
        'from'     => gmdate('Y-m-d', strtotime('-' . ($count + 1) . " $interval")),
        'to'       => gmdate('Y-m-d', strtotime('+1 day')),
    ]);
    return array_slice($points, -$count);
}

function hours(): array
{
    $today     = recent('day', 1)[0]['date'];
    $yesterday = gmdate('Y-m-d', strtotime("$today UTC -1 day"));
    $day       = fn(string $date) => points(['period' => 'day', 'interval' => 'hour', 'date' => $date]);
    return array_slice([...$day($yesterday), ...$day($today)], -24);
}

if (begin_request('Sign in to Junction to view visitors.') !== 'GET') {
    fail('Unsupported method.', 405);
}

$range = (string) ($_GET['range'] ?? 'days');

respond(['status' => 'success'] + match (true) {
    $range === 'realtime'  => [
        'current' => (int) plausible('/current-visitors'),
        'points'  => points(['period' => 'realtime', 'interval' => 'minute']),
    ],
    $range === 'hours'     => ['points' => hours()],
    isset(RANGES[$range]) => ['points' => recent(...RANGES[$range])],
    default                => fail('Unknown range.', 400),
});
