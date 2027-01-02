<?php

const PLUGINS_REGISTRY        = 'https://tribe.tribe-framework.org/custom/plugins.php';
const PLUGINS_KEY             = PLUGINS_DIR . '/key';
const PLUGINS_PUBLISHED       = PLUGINS_DIR . '/published';
const PLUGINS_PUBLISHED_INDEX = PLUGINS_DIR . '/published.json';
const PLUGINS_LOCAL           = PROJECT_DIR . '/applications/custom/.plugins';
const PLUGINS_LOOMD           = PROJECT_DIR . '/.loomd/loomd.sock';
const PLUGIN_KEY_FORMAT       = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';
const PLUGIN_VERSION          = '/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/';

function require_loom(): void
{
    if (mode() !== 'loom') {
        throw new UpgradeError('This works only in a Loom.');
    }
}

function plugins_key(): string
{
    return mode() === 'loom' ? trim((string) @file_get_contents(PLUGINS_KEY)) : '';
}

function save_plugins_key(string $key): array
{
    require_loom();
    $key = strtolower(trim($key));
    if ($key === '') {
        delete_tree(PLUGINS_KEY);
        return ['message' => 'Removed the plugin key. Installed plugins keep working.'];
    }
    if (preg_match(PLUGIN_KEY_FORMAT, $key) !== 1) {
        throw new UpgradeError('This is not a plugin key. Copy the whole key again.');
    }

    make_dir(PLUGINS_DIR);
    $temporary = PLUGINS_KEY . '.tmp-' . bin2hex(random_bytes(4));
    if (! touch($temporary) || ! chmod($temporary, 0600) || file_put_contents($temporary, $key) === false || ! rename($temporary, PLUGINS_KEY)) {
        @unlink($temporary);
        throw new UpgradeError('Could not save the plugin key.');
    }
    $private = count(array_filter(source_plugins('registry'), fn(array $plugin) => $plugin['type'] !== 'open'));
    return ['message' => 'Saved the plugin key. It opens ' . $private . ' private ' . ($private === 1 ? 'plugin' : 'plugins') . '.'];
}

function plugin_paths(string $dir, string $relative = ''): array
{
    $paths = [];
    foreach (is_dir($dir) ? scandir($dir) : [] as $entry) {
        if (in_array($entry, ['.', '..', '.DS_Store'], true)) {
            continue;
        }
        $path = ltrim($relative . '/' . $entry, '/');
        if (is_link($dir . '/' . $entry)) {
            throw new UpgradeError('A plugin cannot hold ' . $path . ', because links are not supported.');
        }
        array_push($paths, ...(is_dir($dir . '/' . $entry) ? plugin_paths($dir . '/' . $entry, $path) : [$path]));
    }
    return $paths;
}

function pack_plugin(string $dir, mixed $manifest): array
{
    $files = [];
    foreach (['tribe', 'junction'] as $side) {
        foreach (plugin_paths($dir . '/' . $side) as $path) {
            $file    = $dir . '/' . $side . '/' . $path;
            $files[] = [
                'path'       => $side . '/' . $path,
                'executable' => (fileperms($file) & 0100) !== 0,
                'content'    => base64_encode((string) file_get_contents($file)),
            ];
        }
    }
    return ['plugin' => $manifest, 'files' => $files];
}

function packed_manifest(mixed $manifest): array
{
    $plugin = read_manifest($manifest);
    if (! is_string($manifest['version'] ?? null) || preg_match(PLUGIN_VERSION, $manifest['version']) !== 1) {
        throw new UpgradeError(PLUGIN_MANIFEST . ' needs a "version" such as 1.0.0.');
    }
    return $plugin + ['version' => $manifest['version']];
}

function package_hash(array $package): string
{
    $lines = [];
    foreach ($package['files'] as $file) {
        $lines[] = $file['path'] . "\0" . ($file['executable'] ? '1' : '0') . "\0" . hash('sha256', base64_decode($file['content'])) . "\n";
    }
    sort($lines, SORT_STRING);
    return hash('sha256', implode('', $lines));
}

function unpack_plugin(array $package, string $source, string $target): array
{
    $plugin = packed_manifest($package['plugin'] ?? null);
    $files  = ['tribe' => [], 'junction' => []];
    $list   = is_array($package['files'] ?? null) ? $package['files'] : [];
    foreach ($list as $file) {
        $name = $file['path'] ?? null;
        if (! is_string($name) || ! is_bool($file['executable'] ?? null) || ! is_string($file['content'] ?? null) || base64_decode($file['content'], true) === false) {
            throw new UpgradeError('The plugin ' . $plugin['name'] . ' arrived damaged. Try again.');
        }
        [$side, $path] = explode('/', $name, 2) + [1 => ''];
        if (! isset($files[$side]) || preg_match('/[\x00-\x1f\\\\]/', $path) === 1 || array_intersect(explode('/', $path), ['', '.', '..'])) {
            throw new UpgradeError('A plugin cannot hold ' . $name . '.');
        }
        assert_plugin_path($side, $path);
        $files[$side][] = $path;
    }
    if (! $files['tribe'] && ! $files['junction']) {
        throw new UpgradeError('The plugin has no files in its tribe or junction folder.');
    }

    foreach ($list as $file) {
        $path = $target . '/' . $file['path'];
        make_dir(dirname($path));
        if (file_put_contents($path, base64_decode($file['content'])) === false || ! chmod($path, $file['executable'] ? 0755 : 0644)) {
            throw new UpgradeError('Could not write ' . $path . '.');
        }
    }

    return $plugin + ['tag' => $plugin['version'], 'commit' => package_hash($package), 'source' => $source, 'url' => '', 'files' => $files];
}

function registry(array $query = []): array
{
    $key     = plugins_key();
    $context = stream_context_create(['http' => [
        'header'          => "User-Agent: tribe-plugins\r\nAccept: application/json\r\n" . ($key === '' ? '' : "Authorization: Bearer $key\r\n"),
        'timeout'         => 20,
        'follow_location' => 0,
        'ignore_errors'   => true,
    ]]);
    $url  = (env_value('PLUGINS_REGISTRY_URL') ?: PLUGINS_REGISTRY) . ($query ? '?' . http_build_query($query) : '');
    $body = @file_get_contents($url, false, $context);
    $data = $body === false ? null : json_decode($body, true);
    if (($data['status'] ?? null) !== 'success') {
        throw new UpgradeError(is_string($data['error_message'] ?? null) ? $data['error_message'] : 'Could not reach the plugin repository.');
    }
    return $data;
}

function loom_plugins(array $request): array
{
    $data = loomd(ACCESS_SOCKET, $request);
    if ($data === null) {
        throw new UpgradeError('loomd is not running on this server, so the plugins of the Loom are not available.');
    }
    if (($data['error_message'] ?? '') === 'Unknown action.') {
        throw new UpgradeError('loomd is older than this page. Run sudo node loomd install in the Loom folder.');
    }
    if (($data['status'] ?? '') !== 'success') {
        throw new UpgradeError($data['error_message'] ?? 'The request failed.');
    }
    return $data;
}

function local_package(string $name): array
{
    $dir = PLUGINS_LOCAL . '/' . $name;
    return pack_plugin($dir, read_json($dir . '/' . PLUGIN_MANIFEST));
}

function local_plugins(): array
{
    $plugins = [];
    foreach (is_dir(PLUGINS_LOCAL) ? scandir(PLUGINS_LOCAL) : [] as $name) {
        if (preg_match(PLUGIN_NAME, $name) === 1 && is_file(PLUGINS_LOCAL . '/' . $name . '/' . PLUGIN_MANIFEST)) {
            $package   = local_package($name);
            $plugins[] = ($package['plugin'] ?? []) + ['commit' => package_hash($package)];
        }
    }
    return $plugins;
}

function plugin_sources(): array
{
    return match (mode()) {
        'loom'   => ['local', 'registry'],
        'thread' => ['loom', 'registry'],
        default  => ['registry'],
    };
}

function source_plugins(string $source): array
{
    $list = match ($source) {
        'local'    => local_plugins(),
        'loom'     => loom_plugins(['action' => 'plugins'])['plugins'] ?? [],
        'registry' => registry()['plugins'] ?? [],
    };

    $plugins = [];
    foreach ($list as $entry) {
        try {
            $plugin                   = packed_manifest($entry);
            $plugins[$plugin['name']] = $plugin + ['commit' => (string) ($entry['commit'] ?? ''), 'source' => $source];
        } catch (UpgradeError) {
            continue;
        }
    }
    return $plugins;
}

function source_package(string $source, string $name): array
{
    if (! in_array($source, plugin_sources(), true) || preg_match(PLUGIN_NAME, $name) !== 1) {
        throw new UpgradeError('This plugin is not available.');
    }
    $package = match ($source) {
        'local'    => local_package($name),
        'loom'     => loom_plugins(['action' => 'plugin', 'name' => $name]),
        'registry' => registry(['plugin' => $name]),
    };
    if (($package['plugin']['name'] ?? null) !== $name) {
        throw new UpgradeError('The name in ' . PLUGIN_MANIFEST . ' must be ' . $name . '.');
    }
    return $package;
}

function obtain_plugin(array $from, string $work): array
{
    if ($from['source'] === 'git') {
        return fetch_plugin(plugin_url($from['url']), $work);
    }
    $plugin = unpack_plugin(source_package($from['source'], $from['name']), $from['source'], $work . '/files');
    assert_plugin_fits($plugin);
    return $plugin;
}

function manifest_of(array $plugin): array
{
    return array_intersect_key($plugin, array_flip(['name', 'description', 'type', 'tribe', 'junction'])) + ['version' => $plugin['tag'] ?? substr($plugin['commit'], 0, 7)];
}

function customise_plugin(string $name): array
{
    require_loom();
    $plugin = named_plugin($name);
    $target = PLUGINS_LOCAL . '/' . $name;
    if (file_exists($target)) {
        throw new UpgradeError('applications/custom/.plugins/' . $name . ' already exists. Edit it on the Code page.');
    }

    try {
        foreach ($plugin['files'] as $side => $paths) {
            foreach ($paths as $path) {
                write_local_file($target . '/' . $side . '/' . $path, (string) file_get_contents(PLUGINS_SOURCES . '/' . $name . '/' . $side . '/' . $path));
            }
        }
        write_local_file($target . '/' . PLUGIN_MANIFEST, json_encode(manifest_of($plugin), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $result = put_plugin(['source' => 'local', 'name' => $name], $name);
    } catch (\Throwable $e) {
        remove_local_plugin($target);
        throw $e;
    }
    return ['message' => 'Copied ' . $name . ' to applications/custom/.plugins/' . $name . '. Edit it on the Code page, then press Update here.'] + $result;
}

function write_local_file(string $path, string $content): void
{
    $umask = umask(0002);
    $done  = (is_dir(dirname($path)) || @mkdir(dirname($path), 0775, true)) && @file_put_contents($path, $content) === strlen($content);
    umask($umask);
    if (! $done) {
        throw new UpgradeError('Could not write ' . $path . '. Run docker compose restart setup on the host to repair the permissions.');
    }
}

function remove_local_plugin(string $path): void
{
    foreach (is_dir($path) ? array_diff(scandir($path), ['.', '..']) : [] as $entry) {
        is_dir($path . '/' . $entry) ? remove_local_plugin($path . '/' . $entry) : @unlink($path . '/' . $entry);
    }
    @rmdir($path);
}

function published_plugins(): array
{
    return read_json(PLUGINS_PUBLISHED_INDEX) ?? [];
}

function published_junction_plugins(): array
{
    $plugins = mode() === 'loom' ? array_filter(published_plugins(), fn(array $plugin) => (bool) $plugin['files']['junction']) : [];
    if (! $plugins) {
        return [];
    }
    [$tribe, $junction] = [tribe_major(), junction_build_major()];
    return array_filter($plugins, fn(array $plugin) => plugin_allows($plugin, $tribe, $junction));
}

function publishable_package(string $name): array
{
    if (is_file(PLUGINS_LOCAL . '/' . $name . '/' . PLUGIN_MANIFEST)) {
        $package = source_package('local', $name);
        return [$package, package_hash($package)];
    }
    $installed = installed_plugins()[$name] ?? null;
    if ($installed !== null) {
        return [pack_plugin(PLUGINS_SOURCES . '/' . $name, manifest_of($installed)), $installed['commit']];
    }
    $package = source_package('registry', $name);
    return [$package, package_hash($package)];
}

function publish_plugin(string $name, ?array $threads): array
{
    require_loom();
    assert_plugins_can_change();
    if (preg_match(PLUGIN_NAME, $name) !== 1) {
        throw new UpgradeError('This plugin is not available.');
    }
    if ($threads !== null) {
        $threads = array_values(array_unique(array_filter($threads, 'is_string')));
        if (! $threads) {
            throw new UpgradeError('Choose at least one Thread.');
        }
    }

    make_dir(PLUGINS_PUBLISHED);
    $work = PLUGINS_DIR . '/.work-' . bin2hex(random_bytes(4));
    make_dir($work);
    try {
        [$package, $origin] = publishable_package($name);
        $plugin             = unpack_plugin($package, 'loom', $work . '/files');
        $target             = PLUGINS_PUBLISHED . '/' . $name;
        delete_tree($target);
        if (! rename($work . '/files', $target)) {
            throw new UpgradeError('Could not write ' . $target . '.');
        }
        $published        = published_plugins();
        $published[$name] = ['type' => 'thread', 'origin' => $origin, 'threads' => $threads] + $plugin;
        ksort($published, SORT_STRING);
        write_json(PLUGINS_PUBLISHED_INDEX, $published);
    } finally {
        delete_tree($work);
    }

    return ['message' => 'Published ' . plugin_label($plugin) . ' to ' . ($threads === null ? 'every Thread' : implode(', ', $threads)) . '.'
        . ($plugin['files']['junction'] ? ' Build Junction in Versions so that the Threads can use it.' : '')];
}

function unpublish_plugin(string $name): array
{
    require_loom();
    $published = published_plugins();
    if (! isset($published[$name])) {
        throw new UpgradeError('This plugin is not published.');
    }
    unset($published[$name]);
    write_json(PLUGINS_PUBLISHED_INDEX, $published);
    delete_tree(PLUGINS_PUBLISHED . '/' . $name);
    if (! published_junction_plugins()) {
        delete_tree(JUNCTION_CUSTOM_DIST . '/threads');
    }
    return ['message' => 'Stopped publishing ' . $name . '. Threads that installed it keep it.'];
}

function plugin_catalog(): array
{
    $mode      = mode();
    $installed = installed_plugins();
    $catalog   = [];
    $errors    = [];
    $newest    = [];
    foreach (plugin_sources() as $source) {
        try {
            $plugins = source_plugins($source);
        } catch (UpgradeError $e) {
            $errors[] = brand_text($e->getMessage());
            continue;
        }
        $newest += array_map(fn(array $plugin) => $plugin['commit'], $plugins);
        foreach ($plugins as $name => $plugin) {
            $isSame    = ($installed[$name]['source'] ?? null) === $source;
            $catalog[] = $plugin + [
                'installed' => $isSame,
                'update'    => $isSame && $installed[$name]['commit'] !== $plugin['commit'],
                'runs_here' => $plugin['type'] === 'open' || $plugin['type'] === $mode,
            ];
        }
    }

    $published = [];
    $threads   = null;
    if ($mode === 'loom') {
        foreach (published_plugins() as $name => $plugin) {
            $current     = is_dir(PLUGINS_LOCAL . '/' . $name) ? ($newest[$name] ?? null) : ($installed[$name]['commit'] ?? $newest[$name] ?? null);
            $published[] = ['name' => $name, 'version' => $plugin['version'], 'threads' => $plugin['threads'], 'changed' => $current !== null && $current !== $plugin['origin']];
        }
        $status  = loomd(PLUGINS_LOOMD, ['action' => 'status']);
        $threads = isset($status['threads']) ? array_column($status['threads'], 'name') : null;
    }

    return [
        'status'    => 'success',
        'catalog'   => $catalog,
        'errors'    => $errors,
        'has_key'   => plugins_key() !== '',
        'published' => $published,
        'threads'   => $threads,
    ];
}
