<?php

use Tribe\Config;
use Tribe\Privacy;

const KEPT_TYPES = ['webapp', 'user', 'file_record', 'apikey_record', 'blueprint_record', 'deleted_record'];

function hold_lock(): void
{
    static $lock;
    $lock = fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        fail('A version upgrade, a sync or another edit is running. Try again when it is done.');
    }
    ignore_user_abort(true);
    set_time_limit(0);
}

function write_plan(array $plan, string $source): array
{
    $result = apply_plan($plan + ['tip' => '', 'create' => [], 'update' => [], 'delete' => [], 'upload' => []], $source);
    return data_result($result);
}

function data_result(array $result): array
{
    return ['change_id' => $result['backup'], 'done' => $result['events'], 'failed' => $result['failed'], 'hooks_failed' => call_hooks($result['events'])];
}

function save_records(mixed $list): array
{
    if (! is_array($list) || ! $list || ! array_is_list($list) || count($list) > MAX_TOOL_ROWS) {
        fail('Send 1 to ' . MAX_TOOL_ROWS . ' records.');
    }
    hold_lock();

    $current = readable_records(array_map(fn($item) => is_array($item) && is_int($item['id'] ?? null) ? $item['id'] : 0, $list));
    $plan    = ['create' => [], 'update' => []];

    foreach ($list as $index => $item) {
        $label  = 'Record ' . ($index + 1);
        $id     = $item['id'] ?? null;
        $fields = $item['fields'] ?? null;
        if (! is_array($fields) || ! $fields || array_is_list($fields)) {
            fail($label . ' needs fields. Nothing was changed.');
        }
        if ($id !== null && ! isset($current[$id])) {
            fail($label . ' has an id that does not exist or cannot be edited. Nothing was changed.');
        }

        $type = $id === null ? body_string($item, 'type') : $current[$id]['type'];
        if (! type_is_allowed($type) || $type === 'blueprint_record' || ($id === null && $type === 'file_record')) {
            fail($label . ' has a type that cannot be written with this tool. Nothing was changed.');
        }
        if ($id !== null && isset($item['type']) && $item['type'] !== $type) {
            fail($label . ' has the type ' . $type . '. The type cannot change. Nothing was changed.');
        }

        $known   = array_column((new Config)->getTypes()[$type]['modules'] ?? [], 'input_slug');
        $known   = [...$known, ...array_keys($current[$id] ?? []), 'title', 'slug', 'content_privacy'];
        $unknown = array_diff(array_map('strval', array_keys($fields)), array_diff($known, ['id', 'type']));
        $secret  = array_filter(array_keys($fields), fn($field) => Privacy::isSecretField((string) $field, $type));
        if ($unknown || $secret) {
            fail($label . ' has fields that cannot be written: ' . implode(', ', [...$unknown, ...$secret]) . '. Nothing was changed.');
        }

        if ($id !== null) {
            $plan['update'][$id] = $fields + $current[$id];
        } elseif (body_string($fields, 'content_privacy') === '') {
            fail($label . ' is new, so it needs content_privacy, such as public, private or draft. Nothing was changed.');
        } else {
            $plan['create'][$label] = ['type' => $type] + $fields;
        }
    }

    return write_plan($plan, 'edit from an app');
}

function delete_records(mixed $ids): array
{
    if (! is_array($ids) || ! $ids || count($ids) > MAX_TOOL_ROWS) {
        fail('Send 1 to ' . MAX_TOOL_ROWS . ' ids.');
    }
    hold_lock();

    if (empty((new Config)->getTypes()['webapp']['soft_delete_records'])) {
        fail('Trash is turned off, so a deletion would be permanent. Ask the user to delete the records in Junction, or to turn on soft_delete_records for the webapp type. Nothing was changed.');
    }

    $records = readable_records($ids);
    $delete  = [];
    foreach ($ids as $id) {
        if (! is_int($id) || ! isset($records[$id]) || $records[$id]['type'] === 'blueprint_record') {
            fail('Record ' . (is_int($id) ? $id : '') . ' does not exist or cannot be deleted. Nothing was changed.');
        }
        $delete[$id] = $records[$id]['type'];
    }
    return write_plan(['delete' => $delete], 'deletion from an app');
}

function active_blueprint(): array
{
    $record    = read_data(['type' => 'blueprint_record', 'limit' => 1])['records'][0] ?? null;
    $blueprint = is_string($record['blueprint'] ?? null) ? json_decode($record['blueprint']) : null;
    if (! is_object($blueprint)) {
        fail('This installation has no active blueprint.');
    }
    return [$record, $blueprint];
}

function read_blueprint(string $type): array
{
    [$record, $blueprint] = active_blueprint();
    if ($type === '') {
        return ['blueprint_id' => $record['id'], 'types' => $blueprint];
    }
    return isset($blueprint->$type) ? ['types' => [$type => $blueprint->$type]] : fail('The blueprint has no type ' . $type . '.');
}

function save_types(mixed $types): array
{
    if (! is_object($types) || ! get_object_vars($types)) {
        fail('Send types with one or more definitions.');
    }
    hold_lock();
    [$record, $blueprint] = active_blueprint();

    foreach (get_object_vars($types) as $slug => $definition) {
        $slug = (string) $slug;
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $slug) !== 1) {
            fail($slug . ' is not a valid type name. Nothing was changed.');
        }
        if ($definition === null) {
            if (in_array($slug, KEPT_TYPES, true) || ! isset($blueprint->$slug)) {
                fail('The type ' . $slug . ' does not exist or cannot be removed. Nothing was changed.');
            }
            unset($blueprint->$slug);
            continue;
        }
        if (! is_object($definition)) {
            fail('The definition of ' . $slug . ' must be an object. Nothing was changed.');
        }
        if ($slug === 'webapp' && ! empty($blueprint->webapp->soft_delete_records) && empty($definition->soft_delete_records)) {
            fail('Trash cannot be turned off with this tool. Nothing was changed.');
        }
        if ($slug !== 'webapp') {
            $modules = $definition->modules ?? null;
            if (! is_array($modules) || ! $modules || array_filter($modules, fn($module) => ! is_object($module) || ! is_string($module->input_slug ?? null) || $module->input_slug === '')) {
                fail('The type ' . $slug . ' needs modules, and every module needs an input_slug. Nothing was changed.');
            }
        }
        $blueprint->$slug = $definition;
    }

    $record['blueprint'] = json_encode($blueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (! blueprint_is_valid($record, (int) $record['id'])) {
        fail('The new blueprint is not valid. Nothing was changed.');
    }
    return write_plan(['update' => [(int) $record['id'] => $record]], 'blueprint edit from an app');
}

function publish_code(array $request): array
{
    hold_lock();
    control('applications', ['action' => 'check', 'names' => []]);
    $result = control('git', $request);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    $started = control('applications', ['action' => 'deploy_all', 'names' => $result['applications']]);
    return [
        'change_id'  => $result['commit'],
        'files'      => $result['files'],
        'builds'     => $started['started'] ? builds() : [],
        'unassigned' => $started['unassigned'],
        'advice'     => $result['advice'],
    ];
}

function edit_files(mixed $changes, string $message): array
{
    foreach (control('git', ['action' => 'code_check', 'changes' => $changes])['files'] as ['path' => $path, 'content' => $content]) {
        $file = tempnam(sys_get_temp_dir(), 'lint-');
        file_put_contents($file, $content);
        [$code, $output] = run_command([PHP_CLI, '-l', $file], sys_get_temp_dir());
        unlink($file);
        if ($code !== 0) {
            fail($path . ' has a PHP error: ' . trim(str_replace($file, $path, $output)) . ' Nothing was changed.');
        }
    }
    return publish_code(['action' => 'code_edit', 'changes' => $changes, 'message' => $message]);
}

function undo_change(string $id): array
{
    if (preg_match('/^[a-f0-9]{40}$/', $id) === 1) {
        return publish_code(['action' => 'code_undo', 'commit' => $id]);
    }
    $kinds = array_column(control('git', ['action' => 'data_list'])['branches'], 'kind', 'name');
    if (($kinds[$id] ?? '') !== 'backup') {
        fail('Unknown change_id. Use list_changes to find it.');
    }
    hold_lock();
    return data_result(push_data($id, plan_push($id)['tip']));
}

function list_changes(): array
{
    $commits = array_slice(control('git', ['action' => 'status'])['history'] ?? [], 0, 20);
    $backups = array_slice(array_values(array_filter(control('git', ['action' => 'data_list'])['branches'], fn($branch) => $branch['kind'] === 'backup')), 0, 20);
    return [
        'code' => array_map(fn($commit) => ['change_id' => $commit['sha'], 'message' => $commit['subject'], 'time' => date('c', $commit['time'])], $commits),
        'data' => array_map(fn($backup) => ['change_id' => $backup['name'], 'source' => $backup['query'], 'records' => $backup['records'], 'time' => date('c', $backup['created_at'])], $backups),
    ];
}
