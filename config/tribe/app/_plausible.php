<?php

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

function plausible_response(string $path, array $params = [], ?array $body = null): mixed
{
    static $site;
    $site ??= plausible_site();

    $http = ['timeout' => 10, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nContent-Type: application/json\r\nUser-Agent: Tribe\r\n"];
    if ($body !== null) {
        $http += ['method' => 'POST', 'content' => json_encode($body)];
    }

    $response = @file_get_contents($site['url'] . $path . '?' . http_build_query($params + $site['auth']), false, stream_context_create(['http' => $http]));
    if ($response === false) {
        fail('Plausible could not be reached.', 502);
    }

    return json_decode($response, true);
}

function plausible(string $path, array $params = [], ?array $body = null): mixed
{
    $data = plausible_response($path, $params, $body);
    return isset($data['error']) || isset($data['errors']) ? null : $data;
}
