<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';
require __DIR__ . '/_plausible.php';

const TOTALS   = ['visitors', 'visits', 'pageviews', 'views_per_visit', 'bounce_rate', 'visit_duration'];
const VISITS   = ['visitors', 'percentage', 'bounce_rate', 'visit_duration'];
const PLACES   = ['visitors', 'percentage'];
const PERIODS  = ['day', '7d', '28d', '30d', '91d', 'month', '6mo', '12mo', 'year', 'all'];
const REPORTS  = [
    'event:page'         => ['pages', ['visitors', 'percentage', 'pageviews', 'bounce_rate', 'time_on_page', 'scroll_depth']],
    'event:goal'         => ['conversions', ['visitors', 'events', 'conversion_rate']],
    'visit:entry_page'   => ['entry-pages', ['visitors', 'percentage', 'visits', 'bounce_rate', 'visit_duration']],
    'visit:exit_page'    => ['exit-pages', ['visitors', 'percentage', 'visits', 'exit_rate']],
    'visit:source'       => ['sources', VISITS],
    'visit:channel'      => ['channels', VISITS],
    'visit:utm_medium'   => ['utm_mediums', VISITS],
    'visit:utm_source'   => ['utm_sources', VISITS],
    'visit:utm_campaign' => ['utm_campaigns', VISITS],
    'visit:utm_content'  => ['utm_contents', VISITS],
    'visit:utm_term'     => ['utm_terms', VISITS],
    'visit:browser'      => ['browsers', VISITS],
    'visit:os'           => ['operating-systems', VISITS],
    'visit:device'       => ['screen-sizes', VISITS],
    'visit:country'      => ['countries', PLACES],
    'visit:region'       => ['regions', PLACES],
    'visit:city'         => ['cities', PLACES],
];
const TIMES    = ['time:day' => 'day', 'time:week' => 'week', 'time:month' => 'month', 'time:hour' => 'hour'];
const MAX_ROWS = 1000;

function is_date(mixed $value): bool
{
    $date = is_string($value) ? DateTime::createFromFormat('!Y-m-d', $value) : false;
    return $date !== false && $date->format('Y-m-d') === $value;
}

function date_params(mixed $range): array
{
    if (is_array($range) && array_is_list($range) && count($range) === 2 && is_date($range[0]) && is_date($range[1]) && $range[0] <= $range[1]) {
        return $range[0] === $range[1] ? ['period' => 'day', 'date' => $range[0]] : ['period' => 'custom', 'from' => $range[0], 'to' => $range[1]];
    }
    if (is_string($range) && in_array($range, PERIODS, true)) {
        return ['period' => $range];
    }
    fail('Send date_range as two dates, such as ["2026-12-01", "2026-12-30"], or as one of: ' . implode(', ', PERIODS) . '.', 400);
}

function query_filters(mixed $filters): array
{
    foreach (is_array($filters) && array_is_list($filters) ? $filters : [null] as $filter) {
        if (! is_array($filter) || ! array_is_list($filter) || count($filter) !== 3
            || ! in_array($filter[0], ['is', 'is_not', 'contains', 'contains_not'], true)
            || ! is_string($filter[1]) || preg_match('/^(event|visit):[a-z_]+$/', $filter[1]) !== 1
            || ! is_array($filter[2]) || ! $filter[2] || ! array_is_list($filter[2]) || array_filter($filter[2], fn($value) => ! is_string($value))) {
            fail('Send filters as a list, such as [["contains", "event:page", ["/blog"]]]. The operators are is, is_not, contains and contains_not.', 400);
        }
    }
    return $filters;
}

function answer(string $path, array $params): array
{
    $data = plausible_response($path, $params);
    if (! is_array($data) || isset($data['error']) || isset($data['errors'])) {
        $error = is_string($data['error'] ?? null) ? $data['error'] : 'It did not accept the date range, the metrics or the filters.';
        fail('Plausible refused the request. ' . $error);
    }
    return $data;
}

function query_rows(array $body, array $metrics, ?string $dimension): ?array
{
    $data = plausible('/query', [], [
        'date_range' => $body['date_range'],
        'metrics'    => $metrics,
        'dimensions' => $dimension === null ? [] : [$dimension],
        'filters'    => $body['filters'],
        'include'    => ['imports' => true],
        'pagination' => ['limit' => $body['limit'], 'offset' => 0],
    ]);
    return is_array($data['results'] ?? null)
        ? array_map(fn($row) => ($dimension === null ? [] : [$dimension => $row['dimensions'][0]]) + array_combine($metrics, $row['metrics']), $data['results'])
        : null;
}

function report_rows(array $params, array $metrics, ?string $dimension, int $limit): array
{
    if ($dimension === null) {
        $values = array_column(answer('/top-stats', $params)['top_stats'] ?? [], 'value', 'graph_metric');
        return [array_combine($metrics, array_map(fn($metric) => $values[$metric] ?? null, $metrics))];
    }

    if (isset(TIMES[$dimension])) {
        $rows = [];
        foreach ($metrics as $metric) {
            $data = answer('/main-graph', $params + ['interval' => TIMES[$dimension], 'metric' => $metric]);
            foreach ($data['labels'] ?? [] as $index => $label) {
                $rows[$label] ??= [$dimension => $label];
                $rows[$label][$metric] = $data['plot'][$index] ?? null;
            }
        }
        return array_slice(array_values($rows), 0, $limit);
    }

    $results = answer('/' . REPORTS[$dimension][0], $params + ['detailed' => 'true', 'limit' => $limit])['results'] ?? [];
    return array_map(fn($row) => [$dimension => $row['name'] ?? null] + array_combine($metrics, array_map(fn($metric) => $row[$metric] ?? null, $metrics)), $results);
}

header('Cache-Control: no-store');
ini_set('display_errors', '0');

if (! is_agent_request()) {
    begin_request('Sign in to Junction to read analytics.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    fail('Send a POST request.', 405);
}

$body       = json_body();
$metrics    = $body['metrics'] ?? ['visitors'];
$dimensions = $body['dimensions'] ?? [];
$dimension  = is_array($dimensions) ? ($dimensions[0] ?? null) : null;

if (! is_array($dimensions) || count($dimensions) > 1 || ($dimension !== null && ! (is_string($dimension) && (isset(REPORTS[$dimension]) || isset(TIMES[$dimension]))))) {
    fail('Send at most one dimension. The dimensions are: ' . implode(', ', [...array_keys(TIMES), ...array_keys(REPORTS)]) . '.', 400);
}

$allowed = REPORTS[$dimension ?? ''][1] ?? TOTALS;
if (! is_array($metrics) || ! $metrics || array_filter($metrics, fn($metric) => ! in_array($metric, $allowed, true))) {
    fail('The metrics for ' . ($dimension ?? 'totals') . ' are: ' . implode(', ', $allowed) . '.', 400);
}

$metrics            = array_values(array_unique($metrics));
$body['date_range'] = $body['date_range'] ?? '30d';
$body['filters']    = query_filters($body['filters'] ?? []);
$body['limit']      = filter_var($body['limit'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['default' => 100, 'min_range' => 1, 'max_range' => MAX_ROWS]]);
$params             = date_params($body['date_range']) + ['filters' => json_encode($body['filters']), 'with_imported' => 'true'];

respond([
    'status'     => 'success',
    'date_range' => $body['date_range'],
    'results'    => query_rows($body, $metrics, $dimension) ?? report_rows($params, $metrics, $dimension, $body['limit']),
]);
