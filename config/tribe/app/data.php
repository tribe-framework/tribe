<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';

use Tribe\Config;
use Tribe\Core;
use Tribe\Privacy;
use Tribe\Typesense;
use Tribe\Uploads;

const UPLOADS_DIR      = TRIBE_DIR . '/uploads';
const STAGING_DIR      = VERSIONS_DIR . '/data';
const SYSTEM_UPLOADS   = ['mysql', 'typesense', 'types', 'sites', 'threads', 'cronicle', 'centrifugo', 'plausible', 'lost+found'];
const UPLOAD_COPIES    = '#^(\d{4}/\d{2}-[A-Za-z]+/\d{2}-[A-Za-z]+)/(xs|sm|md|lg|xl|tb|hls)/(.+)$#';
const UPLOAD_TYPES     = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'mp4', 'mov', 'avi', 'mkv', 'webm', 'mp3', 'm4a', 'ogg', 'oga', 'wav', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', 'txt', 'md', 'markdown', 'html', 'htm', 'csv', 'vtt', 'srt', 'json'];
const RESIZED_TYPES    = ['jpg', 'jpeg', 'png', 'webp'];
const MAX_RECORDS      = 500;
const MAX_UPLOAD_BYTES = 200 * 1024 * 1024;
const PAGE_SIZE        = 50;
const READ_LIMIT       = 20;

function staging(): string
{
    if (! is_dir(STAGING_DIR) && ! @mkdir(STAGING_DIR, 0775, true) && ! is_dir(STAGING_DIR)) {
        fail('Could not create uploads/.versions/data. Run docker compose restart setup on the host.', 500);
    }

    $id = bin2hex(random_bytes(6));
    mkdir(STAGING_DIR . '/' . $id, 0775);
    register_shutdown_function('remove_staging', STAGING_DIR . '/' . $id);
    return $id;
}

function remove_staging(string $path): void
{
    if (is_dir($path) && ! is_link($path)) {
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            remove_staging($path . '/' . $entry);
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
}

function put_file(string $target, ?string $content, ?string $source = null): void
{
    if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0775, true) && ! is_dir(dirname($target))) {
        throw new RuntimeException('Could not create the folder of ' . basename($target) . '.');
    }

    $temporary = dirname($target) . '/tmp-' . bin2hex(random_bytes(6));
    $written   = $source === null ? @file_put_contents($temporary, $content) === strlen($content) : @copy($source, $temporary);
    if (! $written || ! @chmod($temporary, 0664) || ! @rename($temporary, $target)) {
        @unlink($temporary);
        throw new RuntimeException('Could not write ' . basename($target) . '.');
    }
}

function encode_record(array $record): string
{
    return json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
}

function record_path(array $record): string
{
    return 'records/' . $record['type'] . '/' . (int) $record['id'] . '.json';
}

function type_is_allowed(string $type): bool
{
    static $types = null;
    $types ??= (new Config)->getTypes() ?: [];
    return $type !== 'webapp' && preg_match('/^[A-Za-z0-9_-]+$/', $type) === 1 && isset($types[$type]['modules']) && ($type === 'blueprint_record' || Privacy::canReadType($type, 'read'));
}

function readable_records(array $ids): array
{
    $ids     = array_filter(array_map('intval', $ids));
    $objects = $ids ? ((new Core)->getObjects(implode(',', $ids)) ?: []) : [];
    $records = [];

    foreach ($objects as $object) {
        if (type_is_allowed((string) ($object['type'] ?? ''))) {
            $records[(int) $object['id']] = Privacy::redact($object, 'read');
        }
    }

    return $records;
}

function upload_is_safe(string $path): bool
{
    $segments = explode('/', $path);
    if (preg_match('/[\x00-\x1f\x7f\\\\]/', $path) === 1 || preg_match('//u', $path) !== 1 || in_array($segments[0], SYSTEM_UPLOADS, true)) {
        return false;
    }

    foreach ($segments as $segment) {
        if ($segment === '' || $segment[0] === '.') {
            return false;
        }
    }

    $existing = UPLOADS_DIR . '/' . $path;
    while (! file_exists($existing) && ! is_link($existing)) {
        $existing = dirname($existing);
    }

    $real = realpath($existing);
    $root = realpath(UPLOADS_DIR);
    return $real !== false && ($real === $root || $real === $root . substr($existing, strlen(UPLOADS_DIR)));
}

function linked_uploads(array $record): array
{
    $paths = [];
    array_walk_recursive($record, function ($value) use (&$paths) {
        if (is_string($value) && preg_match_all('#(?:^|/)uploads/([^"\'\s<>?\#)]+)#', $value, $found)) {
            foreach ($found[1] as $path) {
                $path         = rawurldecode($path);
                $copy         = preg_match(UPLOAD_COPIES, $path, $part) === 1;
                $path         = $copy ? $part[1] . '/' . $part[3] : $path;
                $paths[$path] = ($paths[$path] ?? true) && $copy;
            }
        }
    });
    return $paths;
}

function file_record_ids(array $records, array $urls): array
{
    $types = (new Config)->getTypes() ?: [];
    $links = [];

    foreach ($records as $record) {
        foreach ($types[$record['type']]['modules'] ?? [] as $module) {
            if (($module['linked_type'] ?? '') === 'file_record') {
                foreach ((array) ($record[$module['input_slug']] ?? []) as $value) {
                    if (is_string($value) || is_int($value)) {
                        array_push($links, ...array_map('trim', explode(',', (string) $value)));
                    }
                }
            }
        }
    }

    $core  = new Core;
    $links = array_values(array_unique(array_filter($links)));
    $urls  = array_values(array_unique(array_merge($urls, array_map('rawurldecode', $urls))));
    $found = array_filter($links, 'ctype_digit');

    if ($links) {
        $objects = $core->getObjects(['type' => 'file_record', 'slugs' => $links]) ?: [];
        array_push($found, ...array_column($objects, 'id'));
    }

    if ($urls) {
        $ids     = $core->getIDs(['type' => 'file_record', 'url' => $urls], '0, ' . MAX_RECORDS, 'id', 'DESC', false, [], false, false, '=');
        $objects = $ids ? ($core->getObjects($ids) ?: []) : [];
        array_push($found, ...array_column(array_filter($objects, fn($object) => in_array($object['url'] ?? '', $urls, true)), 'id'));
    }

    return $found;
}

function search_index(string $query, string $type, int $limit): array
{
    if (! method_exists(Typesense::class, 'searchRecords')) {
        fail('Update tribe/core to use search.', 503);
    }

    $typesense = new Typesense;
    $ids       = [];
    $urls      = [];

    for ($page = 1; ($page - 1) * PAGE_SIZE < $limit; $page++) {
        $options = ['public' => false, 'page' => $page, 'per_page' => PAGE_SIZE];
        $result  = $type === '' ? $typesense->search($query, $options + ['groups' => ['records', 'files']]) : $typesense->searchRecords($query, $type, $options);
        if ($result === null) {
            fail('The search index is not reachable or has not been built yet.', 503);
        }

        if ($type === '') {
            array_push($ids, ...array_column($result['groups']['records']['hits'], 'id'));
            array_push($urls, ...array_column($result['groups']['files']['hits'], 'url'));
            $found = max($result['groups']['records']['found'], $result['groups']['files']['found']);
        } else {
            array_push($ids, ...$result['ids']);
            $found = $result['found'];
        }

        if ($page * PAGE_SIZE >= $found) {
            break;
        }
    }

    return [array_slice($ids, 0, $limit), array_slice($urls, 0, $limit), $found];
}

function read_request(array $body, int $limit): array
{
    $query = trim(body_string($body, 'q'));
    $type  = body_string($body, 'type');
    $ids   = array_values(array_filter(is_array($body['ids'] ?? null) ? $body['ids'] : [], fn($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false));
    $limit = filter_var($body['limit'] ?? $limit, FILTER_VALIDATE_INT, ['options' => ['default' => $limit, 'min_range' => 1, 'max_range' => MAX_RECORDS]]);

    if (count($ids) > MAX_RECORDS) {
        fail('One request holds at most ' . MAX_RECORDS . ' records.', 400);
    }
    if ($type !== '' && ! type_is_allowed($type)) {
        fail('The type ' . $type . ' does not exist or cannot be read.', 400);
    }

    [$matched, $urls, $found] = match (true) {
        $query !== ''          => search_index($query, $type, $limit),
        $type !== '' && ! $ids => newest_records($type, $limit),
        default                => [[], [], count($ids)],
    };

    return [$query, $type, $ids, $limit, array_slice(array_unique([...array_map('intval', $ids), ...$matched]), 0, MAX_RECORDS), $urls, $found];
}

function newest_records(string $type, int $limit): array
{
    $core = new Core;
    if ($type !== 'blueprint_record') {
        $ids = array_column($core->getIDs(['type' => $type], '0, ' . $limit, 'id', 'DESC', false) ?: [], 'id');
        return [$ids, [], $core->getTypeObjectsCount($type)];
    }

    $ids    = array_column($core->getIDs(['type' => $type], '', 'id', 'DESC', false) ?: [], 'id');
    $active = array_column(array_filter(readable_records($ids), fn($record) => ! empty($record['active'])), 'id');
    return [array_slice($active, 0, $limit), [], count($active)];
}

function read_data(array $body): array
{
    [$query, $type, $ids, , $wanted, $urls, $found] = read_request($body, READ_LIMIT);

    if ($query === '' && $type === '' && ! $ids) {
        $types = array_values(array_filter(array_map('strval', array_keys((new Config)->getTypes() ?: [])), 'type_is_allowed'));
        return ['types' => (new Core)->getTypeObjectsCounts($types)];
    }

    $records = readable_records($wanted);
    return ['found' => $found, 'records' => array_values(array_filter(array_map(fn($id) => $records[$id] ?? null, $wanted))), 'files' => $urls];
}

function export_data(array $body): array
{
    [$query, $type, $ids, $limit, $wanted, $urls, $found] = read_request($body, 100);
    if ($query === '' && $type === '' && ! $ids) {
        fail('Send q with search words, ids with a list of record ids, or type.', 400);
    }

    $records  = readable_records($wanted);
    $linked   = array_filter(readable_records(file_record_ids($records, $urls)), fn($record) => $record['type'] === 'file_record');
    $records += array_slice($linked, 0, MAX_RECORDS - count($records), true);
    $paths    = [];

    foreach ([...$records, ['url' => $urls]] as $record) {
        foreach (linked_uploads($record) as $path => $copy) {
            $paths[$path] = ($paths[$path] ?? true) && $copy;
        }
    }

    $id      = staging();
    $dir     = STAGING_DIR . '/' . $id;
    $bytes   = 0;
    $files   = 0;
    $missing = [];
    $skipped = [];

    foreach ($records as $record) {
        put_file($dir . '/' . record_path($record), encode_record($record));
    }

    foreach ($paths as $path => $copy) {
        $path   = (string) $path;
        $source = UPLOADS_DIR . '/' . $path;
        if (! upload_is_safe($path) || ! is_file($source)) {
            if (! $copy) {
                $missing[] = 'uploads/' . $path;
            }
            continue;
        }
        if ($bytes + filesize($source) > MAX_UPLOAD_BYTES) {
            $skipped[] = 'uploads/' . $path;
            continue;
        }
        $bytes += filesize($source);
        $files++;
        put_file($dir . '/uploads/' . $path, null, $source);
    }

    if (! $records && ! $files) {
        fail('Nothing matched, so no branch was created.', 404);
    }

    $summary = [
        'query'   => $query,
        'type'    => $type,
        'ids'     => array_map('intval', $ids),
        'limit'   => $limit,
        'found'   => $found,
        'records' => count($records),
        'files'   => $files,
        'missing' => $missing,
        'skipped' => $skipped,
    ];
    put_file($dir . '/query.json', encode_record($summary));

    $label = $query !== '' ? $query : trim(($type === '' ? 'records' : $type) . ' ' . implode(' ', array_slice($ids, 0, 5)));
    $saved = control('git', ['action' => 'data_create', 'id' => $id, 'name' => branch_name($label), 'message' => 'Export ' . $label, 'entry' => [
        'kind'    => 'export',
        'query'   => $label,
        'records' => count($records),
        'files'   => $files,
    ]]);

    return ['branch' => $saved['branch'], 'url' => rtrim(env_value('TRIBE_API_URL'), '/') . '/git/' . $saved['repository']] + $summary;
}

function branch_name(string $label): string
{
    $slug = trim(substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-'), 0, 40), '-');
    return 'data/' . ($slug === '' ? 'export' : $slug) . '-' . date('Ymd') . '-' . bin2hex(random_bytes(3));
}

function blueprint_is_valid(array $record, int $id): bool
{
    $blueprint = is_string($record['blueprint'] ?? null) ? json_decode($record['blueprint'], true) : null;
    $current   = (new Core)->getObject($id) ?: [];
    return is_array($blueprint) && $blueprint && ! array_is_list($blueprint) && isset($blueprint['webapp']) && ! empty($record['active']) === ! empty($current['active']);
}

function plan_push(string $branch): array
{
    $id     = staging();
    $data   = control('git', ['action' => 'data_read', 'branch' => $branch, 'id' => $id]);
    $plan   = ['tip' => $data['tip'], 'create' => [], 'update' => [], 'delete' => [], 'upload' => [], 'kept' => []];
    $errors = [];

    foreach ($data['changes'] as $change) {
        $path    = $change['path'];
        $content = $change['file'] === null ? null : STAGING_DIR . '/' . $id . '/' . $change['file'];

        if (str_starts_with($path, 'uploads/')) {
            $relative = substr($path, 8);
            if ($change['state'] === 'deleted') {
                $plan['kept'][] = $path;
            } elseif (! $change['regular'] || ! upload_is_safe($relative) || ! in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), UPLOAD_TYPES, true)) {
                $errors[] = $path . ' is not an allowed upload.';
            } else {
                $plan['upload'][$relative] = $content;
            }
            continue;
        }

        if (! str_starts_with($path, 'records/')) {
            continue;
        }
        if (preg_match('#^records/([A-Za-z0-9_-]+)/([^/]+)\.json$#', $path, $part) !== 1 || ! type_is_allowed($part[1])) {
            $errors[] = $path . ' does not belong to a type that can be written.';
            continue;
        }

        [, $type, $name] = $part;
        $target          = ctype_digit($name) ? (int) $name : 0;

        if ($type === 'blueprint_record' && ($change['state'] !== 'modified' || ! $target)) {
            $errors[] = $path . ' cannot be created or deleted from a branch.';
            continue;
        }

        if ($change['state'] === 'deleted') {
            if ($target) {
                $plan['delete'][$target] = $type;
            }
            continue;
        }

        $record = $change['regular'] ? json_decode((string) file_get_contents($content), true) : null;
        if (! is_array($record) || ! $record || array_is_list($record)) {
            $errors[] = $path . ' is not a valid JSON object.';
        } elseif (($record['type'] ?? $type) !== $type) {
            $errors[] = $path . ' has another type than its folder.';
        } elseif ((int) ($record['id'] ?? $target) !== $target) {
            $errors[] = $path . ' has an id that does not match its file name.';
        } elseif ($target && $change['state'] === 'added' && $data['kind'] !== 'backup') {
            $errors[] = $path . ' is new, so its name must not be a number. Tribe assigns the id.';
        } elseif ($type === 'blueprint_record' && ! blueprint_is_valid($record, $target)) {
            $errors[] = $path . ' needs a blueprint field with valid JSON, and its active field cannot change.';
        } elseif ($target) {
            $plan['update'][$target] = ['type' => $type] + $record;
        } else {
            $plan['create'][$path] = ['type' => $type] + $record;
        }
    }

    if ($errors) {
        fail(implode(' ', array_slice($errors, 0, 10)) . (count($errors) > 10 ? ' ' . (count($errors) - 10) . ' more files have problems.' : '') . ' Nothing was changed.');
    }

    return $plan;
}

function plan_counts(array $plan): array
{
    return ['create' => count($plan['create']), 'update' => count($plan['update']), 'delete' => count($plan['delete']), 'upload' => count($plan['upload']), 'kept' => count($plan['kept'])];
}

function stage_state(array $ids, array $uploads): string
{
    $id = staging();
    foreach (readable_records($ids) as $record) {
        put_file(STAGING_DIR . '/' . $id . '/' . record_path($record), encode_record($record));
    }
    foreach ($uploads as $path) {
        if (is_file(UPLOADS_DIR . '/' . $path)) {
            put_file(STAGING_DIR . '/' . $id . '/uploads/' . $path, null, UPLOADS_DIR . '/' . $path);
        }
    }
    return $id;
}

function save_record(array $record, int $id): int
{
    $core    = new Core;
    $current = $id ? ($core->getObject($id) ?: []) : [];
    $secrets = array_diff_key($current, Privacy::redact($current, 'read'));
    $record  = Privacy::redact($record, 'read');
    unset($record['id'], $record['deleted_type'], $record['slug_update']);

    if ($id) {
        $record = ['id' => $id] + $secrets + $record;
        return (int) ($current ? $core->pushObject($record, true) : $core->pushObjects([$record], true)[0]);
    }

    if ($record['type'] === 'user') {
        $record['user_id'] = $core->getUniqueUserID();
    }
    return (int) $core->pushObject($record, true);
}

function save_upload(string $path, string $source): void
{
    $target = UPLOADS_DIR . '/' . $path;
    put_file($target, null, $source);

    if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), RESIZED_TYPES, true) && preg_match('#^\d{4}/\d{2}-[A-Za-z]+/\d{2}-[A-Za-z]+/[^/]+$#', $path) === 1) {
        (function () use ($target) {
            foreach ($this->image_versions ?? [] as $version => $size) {
                $copy = dirname($target) . '/' . $version . '/' . basename($target);
                if (is_dir(dirname($copy)) || @mkdir(dirname($copy), 0775)) {
                    $this->resizeImage($target, $copy, $size['max_width'], $size['max_height']);
                }
            }
        })->call(new Uploads);
    }
}

function attempt(string $path, array &$failed, Closure $work): mixed
{
    try {
        $result = $work();
        if ($result !== 0) {
            return $result;
        }
        $failed[] = $path . ': another record of this type already uses this title.';
    } catch (\Throwable $e) {
        error_log('[Data] ' . $path . ': ' . $e->getMessage());
        $failed[] = $path . ': ' . $e->getMessage();
    }
    return null;
}

function push_data(string $branch, string $tip): array
{
    $plan = plan_push($branch);
    if ($plan['tip'] !== $tip) {
        fail('The branch received new commits. Review it again.', 409);
    }
    if (! $plan['create'] && ! $plan['update'] && ! $plan['delete'] && ! $plan['upload']) {
        fail('This branch has no changes to push.');
    }

    $core      = new Core;
    $typesense = new Typesense;
    $touched   = [...array_keys($plan['update']), ...array_keys($plan['delete'])];
    $uploads   = array_map('strval', array_keys($plan['upload']));
    $backup    = control('git', ['action' => 'data_create', 'id' => stage_state($touched, $uploads), 'name' => branch_name('backup'), 'message' => 'State before the push of ' . $branch, 'entry' => [
        'kind'    => 'backup',
        'query'   => $branch,
        'records' => count($touched),
        'files'   => count($uploads),
    ]])['branch'];

    $failed  = [];
    $saved   = [];
    $removed = [];
    $events  = [];

    foreach ($plan['upload'] as $path => $source) {
        attempt('uploads/' . $path, $failed, fn() => save_upload((string) $path, $source));
    }

    foreach ($plan['create'] as $path => $record) {
        $id = attempt($path, $failed, fn() => save_record($record, 0));
        if ($id) {
            $saved[]   = $id;
            $removed[] = $path;
            $events[]  = ['type' => $record['type'], 'event' => 'on_create', 'id' => $id];
        }
    }

    foreach ($plan['update'] as $id => $record) {
        if (attempt(record_path(['id' => $id] + $record), $failed, fn() => save_record($record, $id))) {
            $saved[]  = $id;
            $events[] = ['type' => $record['type'], 'event' => 'on_update', 'id' => $id];
        }
    }

    foreach ($plan['delete'] as $id => $type) {
        attempt(record_path(['id' => $id, 'type' => $type]), $failed, function () use ($core, $typesense, $id, $type, &$events) {
            if (($core->getObject($id)['type'] ?? null) === $type) {
                $core->deleteObject($id);
                $typesense->delete($type, $id);
                $events[] = ['type' => $type, 'event' => 'on_delete', 'id' => $id];
            }
        });
    }

    foreach ($saved as $id) {
        try {
            $typesense->upsert($core->getObject($id));
        } catch (\Throwable $e) {
            error_log('[Typesense] upsert error: ' . $e->getMessage());
        }
    }

    control('git', [
        'action'  => 'data_finish',
        'branch'  => $branch,
        'tip'     => $tip,
        'id'      => stage_state([...$touched, ...$saved], $uploads),
        'removed' => $removed,
        'backup'  => $backup,
    ]);

    return ['backup' => $backup, 'failed' => $failed, 'events' => $events];
}

umask(0002);
ini_set('display_errors', '0');
header('Cache-Control: no-store');

$is_agent = is_agent_request();
$method   = $is_agent ? strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') : begin_request('Sign in to Junction to manage data branches.');

if (! is_file(TRIBE_DIR . '/vendor/autoload.php')) {
    fail('tribe/core is not installed.', 503);
}
require_once TRIBE_DIR . '/_init.php';

ignore_user_abort(true);
set_time_limit(0);

try {
    if ($is_agent) {
        if ($method === 'GET') {
            respond(['status' => 'success'] + read_data(['ids' => preg_split('/[\s,]+/', (string) ($_GET['ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)] + $_GET));
        }
        if ($method !== 'POST') {
            fail('Send a GET or POST request.', 405);
        }
        respond(['status' => 'success'] + export_data(json_body()), 201);
    }

    if ($method === 'GET') {
        respond(control('git', ['action' => 'data_list']));
    }
    if ($method !== 'POST') {
        fail('Unsupported method.', 405);
    }

    $body   = json_body();
    $action = body_string($body, 'action');
    $branch = body_string($body, 'branch');

    if ($action === 'delete') {
        respond(control('git', ['action' => 'data_delete', 'branch' => $branch]));
    }
    if ($action === 'preview') {
        $plan = plan_push($branch);
        respond(['status' => 'success', 'tip' => $plan['tip']] + plan_counts($plan));
    }
    if ($action !== 'push') {
        fail('Unknown action.', 400);
    }

    $lock = fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        fail('A version upgrade, a sync or another push is running. Try again when it is done.', 409);
    }
    respond(['status' => 'success'] + push_data($branch, body_string($body, 'tip')));
} catch (\Throwable $e) {
    error_log('[Data] ' . $e->getMessage());
    fail('The request failed. ' . $e->getMessage(), 500);
}
