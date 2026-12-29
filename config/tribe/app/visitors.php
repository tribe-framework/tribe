<?php

require __DIR__ . '/_access.php';
require __DIR__ . '/_plausible.php';

const RANGES = [
    'days'   => ['interval' => 'day', 'count' => 30],
    'weeks'  => ['interval' => 'week', 'count' => 12],
    'months' => ['interval' => 'month', 'count' => 12],
];

const SOURCES_LIMIT = 5;

function fail(string $message, int $status): never
{
    respond(['status' => 'error', 'error_message' => $message], $status);
}

function query_points(string $interval, ?array $dates): ?array
{
    $data = plausible('/query', [], [
        'date_range' => $dates ?? 'realtime_30m',
        'metrics'    => ['visitors'],
        'dimensions' => ['time:' . $interval],
        'filters'    => [],
        'include'    => ['time_labels' => true, 'present_index' => true, 'imports' => true],
    ]);
    if (! is_array($data['meta']['time_labels'] ?? null) || ! is_array($data['results'] ?? null)) {
        return null;
    }

    $values = [];
    foreach ($data['results'] as $row) {
        $values[$row['dimensions'][0]] = $row['metrics'][0];
    }

    $labels = $data['meta']['time_labels'];
    return [$labels, array_map(fn($label) => $values[$label] ?? 0, $labels), $data['meta']['present_index'] ?? null];
}

function graph_points(string $interval, ?array $dates): ?array
{
    $data = plausible('/main-graph', ['interval' => $interval, 'metric' => 'visitors', 'with_imported' => 'true'] + match (true) {
        $dates === null      => ['period' => 'realtime'],
        $interval === 'hour' => ['period' => 'day', 'date' => $dates[0]],
        default              => ['period' => 'custom', 'from' => $dates[0], 'to' => $dates[1]],
    });
    if (! is_array($data['labels'] ?? null) || ! is_array($data['plot'] ?? null) || count($data['labels']) !== count($data['plot'])) {
        return null;
    }

    return [$data['labels'], $data['plot'], $data['present_index'] ?? null];
}

function points(string $interval, ?array $dates): array
{
    [$labels, $values, $present] = query_points($interval, $dates) ?? graph_points($interval, $dates) ?? fail('Plausible did not return any visitors.', 502);

    $points = array_map(fn($date, $value) => ['date' => $date, 'value' => (int) $value], $labels, $values);
    return $present === null ? $points : array_slice($points, 0, $present + 1);
}

function recent(string $interval, int $count): array
{
    $points = points($interval, [
        gmdate('Y-m-d', strtotime('-' . ($count + 1) . " $interval")),
        gmdate('Y-m-d', strtotime('+1 day')),
    ]);
    return array_slice($points, -$count);
}

function hours(): array
{
    $today     = recent('day', 1)[0]['date'];
    $yesterday = gmdate('Y-m-d', strtotime("$today UTC -1 day"));
    return array_slice([...points('hour', [$yesterday, $yesterday]), ...points('hour', [$today, $today])], -24);
}

function minutes(): array
{
    $points = points('minute', null);
    return array_map(fn($point, $index) => ['date' => $index - count($points)] + $point, $points, array_keys($points));
}

function online(): int
{
    $online = plausible('/current-visitors');
    return is_int($online) ? $online : fail('Plausible did not return any visitors.', 502);
}

function own_domains(): array
{
    $domains = array_map(
        fn($key) => preg_replace('#^(?:https?://)?(?:www\.)?([^/:?\#]*).*$#', '$1', strtolower(trim(env_value($key)))),
        ['DIST_URL', 'DIST_PHP_URL'],
    );
    return array_values(array_unique(array_filter($domains)));
}

function query_sources(?array $dates, array $filters): ?array
{
    $data = plausible('/query', [], [
        'date_range' => $dates ?? 'realtime_30m',
        'metrics'    => ['visitors'],
        'dimensions' => ['visit:source'],
        'filters'    => $filters,
        'include'    => ['imports' => true],
        'pagination' => ['limit' => SOURCES_LIMIT, 'offset' => 0],
    ]);
    return is_array($data['results'] ?? null)
        ? array_map(fn($row) => ['name' => $row['dimensions'][0], 'value' => (int) $row['metrics'][0]], $data['results'])
        : null;
}

function breakdown_sources(?array $dates, array $filters): ?array
{
    $data = plausible('/sources', ['filters' => json_encode($filters), 'limit' => SOURCES_LIMIT, 'with_imported' => 'true'] + ($dates === null
        ? ['period' => '30m']
        : ['period' => 'custom', 'from' => $dates[0], 'to' => $dates[1]]));
    return is_array($data['results'] ?? null)
        ? array_map(fn($row) => ['name' => $row['name'], 'value' => (int) $row['visitors']], $data['results'])
        : null;
}

function sources(?array $dates): array
{
    $domains = own_domains();
    $filters = $domains ? [['contains_not', 'visit:source', $domains]] : [];
    return array_map(
        fn($source) => $source['name'] === 'Direct / None' ? ['name' => 'Direct'] + $source : $source,
        query_sources($dates, $filters) ?? breakdown_sources($dates, $filters) ?? [],
    );
}

if (begin_request('Sign in to Junction to view visitors.') !== 'GET') {
    fail('Unsupported method.', 405);
}

$range = (string) ($_GET['range'] ?? 'days');

$data = match (true) {
    $range === 'realtime'  => [
        'current' => online(),
        'points'  => minutes(),
    ],
    $range === 'hours'     => ['points' => hours()],
    isset(RANGES[$range]) => ['points' => recent(...RANGES[$range])],
    default                => fail('Unknown range.', 400),
};

respond(['status' => 'success'] + $data + ($range === 'hours' ? [] : [
    'sources' => sources($range === 'realtime' ? null : [
        substr($data['points'][0]['date'], 0, 10),
        gmdate('Y-m-d', strtotime('+1 day')),
    ]),
]));
