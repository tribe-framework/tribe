<?php

const PLUGINS_DIR       = VERSIONS_DIR . '/plugins';
const PLUGINS_INSTALLED = PLUGINS_DIR . '/installed.json';
const PLUGINS_APPLIED   = PLUGINS_DIR . '/applied.json';
const PLUGINS_SOURCES   = PLUGINS_DIR . '/sources';
const PLUGINS_ORIGINALS = PLUGINS_DIR . '/originals';
const PLUGIN_MANIFEST   = 'plugin.json';
const PLUGIN_NAME       = '/^[a-z][a-z0-9-]{1,63}$/';
const PLUGIN_COMPOSER   = 'config/tribe/app/composer.json';
const PLUGIN_TYPES      = ['open', 'loom', 'thread'];

const PLUGIN_DOCKER_NAMES = '/^((docker-)?compose([._-].*)?\.ya?ml|.*dockerfile.*|docker-bake.*|\.dockerignore|\.env(\..*)?)$/';
const PLUGIN_DOCKER_PATHS = ['loomd', 'vhost', 'portmap', 'config/setup.sh', 'config/optional.sh', 'config/restic', 'config/ubuntu', 'config/tribe/app/_plugins.php', 'config/tribe/app/_catalog.php', 'config/tribe/app/upgrades.php'];
const PLUGIN_GENERATED    = [
    'tribe'    => ['.git', '.loomd', 'logs', 'applications', 'uploads', ...FRAMEWORK_GENERATED],
    'junction' => ['.git', '.env', 'node_modules', 'dist', 'dist.zip', 'package-lock.json'],
];

require __DIR__ . '/_catalog.php';

function plugin_git(array $arguments, string $cwd): array
{
    return run_command([
        'git',
        '-c', 'protocol.allow=never',
        '-c', 'protocol.https.allow=always',
        '-c', 'credential.helper=',
        '-c', 'core.hooksPath=/dev/null',
        '-c', 'http.lowSpeedLimit=1000',
        '-c', 'http.lowSpeedTime=30',
        ...$arguments,
    ], $cwd);
}

function installed_plugins(): array
{
    return array_map(fn(array $plugin) => $plugin + ['type' => 'open', 'source' => 'git'], read_json(PLUGINS_INSTALLED) ?? []);
}

function applied_plugins(): array
{
    return (read_json(PLUGINS_APPLIED) ?? []) + ['plugins' => [], 'files' => [], 'dirs' => []];
}

function major_of(?string $tag): ?int
{
    return ($tag !== null && preg_match('/^(?:v(?=\d+(?:\.|$))|(?=\d+\.))(\d+)/', $tag, $match)) ? (int) $match[1] : null;
}

function tribe_major(): ?int
{
    return major_of(framework_installed()['tag'] ?? null);
}

function junction_build_major(): ?int
{
    try {
        return major_of(latest_tag(JUNCTION_REPO_URL)['tag']);
    } catch (\Throwable) {
        return major_of(junction_installed()['tag'] ?? null);
    }
}

function junction_major(): ?int
{
    return major_of(junction_installed()['tag'] ?? null) ?? junction_build_major();
}

function plugin_allows(array $plugin, ?int $tribe, ?int $junction): bool
{
    return in_array($tribe, $plugin['tribe'], true) && in_array($junction, $plugin['junction'], true);
}

function active_plugins(): array
{
    $plugins = installed_plugins();
    if (! $plugins) {
        return [];
    }
    [$tribe, $junction] = [tribe_major(), junction_major()];
    return array_filter($plugins, fn(array $plugin) => plugin_allows($plugin, $tribe, $junction));
}

function junction_plugins(): array
{
    $plugins = array_filter(installed_plugins(), fn(array $plugin) => (bool) $plugin['files']['junction']);
    if (! $plugins) {
        return [];
    }
    [$tribe, $junction] = [tribe_major(), junction_build_major()];
    return array_filter($plugins, fn(array $plugin) => plugin_allows($plugin, $tribe, $junction));
}

function plugins_hash(array $plugins): string
{
    ksort($plugins, SORT_STRING);
    $lines = '';
    foreach ($plugins as $name => $plugin) {
        $lines .= $name . "\0" . $plugin['commit'] . "\n";
    }
    return hash('sha256', $lines);
}

function junction_has_plugins(array $plugins): bool
{
    $installed = junction_installed();
    if (! $plugins) {
        return ! in_array($installed['source'] ?? null, ['custom', 'shared'], true);
    }
    return str_ends_with($installed['tag'] ?? '', '+custom.' . substr(plugins_hash($plugins), 0, 8));
}

function junction_notice(): string
{
    $plugins = junction_plugins();
    if (junction_has_plugins($plugins)) {
        return '';
    }
    return ' Junction does not change until you ' . (plugins_to_build() ? 'build and ' : '') . 'update it in Versions.';
}

function plugin_url(string $url): string
{
    $url   = trim($url);
    $parts = parse_url($url);
    if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || trim($parts['path'] ?? '', '/') === '' || preg_match('/[\s\x00-\x1f]/', $url)) {
        throw new UpgradeError('Enter the https address of a git repository.');
    }
    if (array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
        throw new UpgradeError('The address of a plugin cannot hold a login, a query or a fragment. Only public repositories are supported.');
    }
    return rtrim($url, '/');
}

function plugin_majors(array $manifest, string $key): array
{
    $majors = is_int($manifest[$key] ?? null) ? [$manifest[$key]] : ($manifest[$key] ?? null);
    if (! is_array($majors) || ! $majors || array_filter($majors, fn($major) => ! is_int($major) || $major < 0)) {
        throw new UpgradeError(PLUGIN_MANIFEST . ' needs "' . $key . '": a major version such as 3, or a list such as [3, 4].');
    }
    return array_values(array_unique($majors));
}

function plugin_manifest(string $repo, string $ref): array
{
    [$code, $text] = plugin_git(['show', $ref . ':' . PLUGIN_MANIFEST], $repo);
    return read_manifest($code === 0 ? json_decode($text, true) : null);
}

function read_manifest(mixed $manifest): array
{
    if (! is_array($manifest)) {
        throw new UpgradeError('The plugin has no valid ' . PLUGIN_MANIFEST . ' in its root folder.');
    }
    if (! is_string($manifest['name'] ?? null) || preg_match(PLUGIN_NAME, $manifest['name']) !== 1) {
        throw new UpgradeError(PLUGIN_MANIFEST . ' needs a "name" of 2 to 64 lowercase letters, digits and hyphens that starts with a letter.');
    }
    if (! in_array($manifest['type'] ?? 'open', PLUGIN_TYPES, true)) {
        throw new UpgradeError(PLUGIN_MANIFEST . ' needs a "type" of ' . implode(', ', PLUGIN_TYPES) . '.');
    }
    return [
        'name'        => $manifest['name'],
        'description' => is_string($manifest['description'] ?? null) ? $manifest['description'] : '',
        'type'        => $manifest['type'] ?? 'open',
        'tribe'       => plugin_majors($manifest, 'tribe'),
        'junction'    => plugin_majors($manifest, 'junction'),
    ];
}

function plugin_mismatch(array $plugin, ?int $tribe, ?int $junction): string
{
    return 'It allows Tribe ' . implode(', ', $plugin['tribe']) . ' and Junction ' . implode(', ', $plugin['junction'])
        . '. This installation needs Tribe ' . ($tribe ?? 'unknown') . ' and Junction ' . ($junction ?? 'unknown') . '.';
}

function path_is_under(string $path, array $roots): bool
{
    foreach ($roots as $root) {
        if ($path === $root || str_starts_with($path, $root . '/')) {
            return true;
        }
    }
    return false;
}

function assert_plugin_path(string $side, string $path): void
{
    $lower = strtolower($path);
    $label = $side . '/' . $path;
    if (in_array('.git', explode('/', $lower), true) || path_is_under($lower, PLUGIN_GENERATED[$side])) {
        throw new UpgradeError('A plugin cannot hold ' . $label . ', because that path is generated or belongs to this installation.');
    }
    if ($side === 'junction') {
        return;
    }
    if (preg_match(PLUGIN_DOCKER_NAMES, basename($lower)) === 1 || path_is_under($lower, PLUGIN_DOCKER_PATHS)) {
        throw new UpgradeError('A plugin cannot hold ' . $label . ', because that file controls Docker.');
    }
    if (str_contains($path, '/') && ! str_starts_with($path, 'config/')) {
        throw new UpgradeError('A plugin cannot hold ' . $label . '. Only files in the root folder and in config are allowed.');
    }
}

function plugin_files(string $repo, string $commit): array
{
    [$code, $output] = plugin_git(['ls-tree', '-r', '-z', '--full-tree', $commit], $repo);
    if ($code !== 0) {
        throw new UpgradeError('Could not list the files of the plugin.', $output);
    }

    $files = ['tribe' => [], 'junction' => []];
    foreach (array_filter(explode("\0", $output)) as $line) {
        [$details, $file] = explode("\t", $line, 2);
        [$side, $path]    = explode('/', $file, 2) + [1 => ''];
        if (! isset($files[$side]) || $path === '') {
            continue;
        }
        if (! in_array(substr($details, 0, 6), ['100644', '100755'], true)) {
            throw new UpgradeError('A plugin cannot hold ' . $file . ', because links and submodules are not supported.');
        }
        assert_plugin_path($side, $path);
        $files[$side][] = $path;
    }

    if (! $files['tribe'] && ! $files['junction']) {
        throw new UpgradeError('The plugin has no files in its tribe or junction folder.');
    }
    return $files;
}

function plugin_parents(string $path): array
{
    $parents = [];
    while (($path = dirname($path)) !== '.') {
        $parents[] = $path;
    }
    return $parents;
}

function assert_no_plugin_conflict(array $plugin): void
{
    foreach (installed_plugins() as $name => $other) {
        if ($name === $plugin['name']) {
            continue;
        }
        $shared = [];
        foreach ($plugin['files'] as $side => $files) {
            $taken   = array_flip(array_map(strtolower(...), $other['files'][$side]));
            $folders = [];
            foreach (array_keys($taken) as $path) {
                $folders += array_flip(plugin_parents((string) $path));
            }
            foreach ($files as $file) {
                $lower = strtolower($file);
                if (isset($taken[$lower]) || isset($folders[$lower]) || array_intersect_key(array_flip(plugin_parents($lower)), $taken)) {
                    $shared[] = $side . '/' . $file;
                }
            }
        }
        if ($shared) {
            $more = count($shared) > 10 ? ' and ' . (count($shared) - 10) . ' more' : '';
            throw new UpgradeError('The plugin ' . $name . ' already overrides ' . implode(', ', array_slice($shared, 0, 10)) . $more . '. Remove ' . $name . ' first. Nothing was changed.');
        }
    }
}

function known_majors(): array
{
    $tribe    = tribe_major();
    $junction = junction_major();
    if ($tribe === null) {
        throw new UpgradeError('The installed version of Tribe is unknown, so plugins cannot be checked against it. Update Tribe from Versions first.');
    }
    if ($junction === null) {
        throw new UpgradeError('The version of Junction is unknown, so plugins cannot be checked against it. Update Junction from Versions first.');
    }
    return [$tribe, $junction];
}

function assert_plugin_type(array $plugin): void
{
    $mode = mode();
    if ($plugin['type'] === 'loom' && $mode !== 'loom') {
        throw new UpgradeError('The plugin ' . $plugin['name'] . ' works only in a Loom.');
    }
    if ($plugin['type'] === 'thread' && $mode !== 'thread') {
        throw new UpgradeError('The plugin ' . $plugin['name'] . ' works only in the Threads of a Loom.');
    }
}

function assert_plugin_fits(array $plugin): void
{
    [$tribe, $junction] = known_majors();
    assert_plugin_type($plugin);
    if (! plugin_allows($plugin, $tribe, $junction)) {
        throw new UpgradeError('The plugin ' . $plugin['name'] . ' does not match this installation. ' . plugin_mismatch($plugin, $tribe, $junction));
    }
    $build = $plugin['files']['junction'] ? junction_build_major() : $junction;
    if (! plugin_allows($plugin, $tribe, $build)) {
        throw new UpgradeError('Junction is built from its latest release, which is Junction ' . ($build ?? 'unknown') . '. ' . plugin_mismatch($plugin, $tribe, $build));
    }
    assert_no_plugin_conflict($plugin);
}

function fetch_plugin(string $url, string $work): array
{
    [$tribe, $junction] = known_majors();

    $repo         = $work . '/repository';
    [$code, $log] = plugin_git(['clone', '--quiet', '--bare', '--', $url, $repo], $work);
    if ($code !== 0) {
        throw new UpgradeError('Could not clone ' . $url . '. Check that the address is right and the repository is public.', $log);
    }

    [, $output] = plugin_git(['tag', '--list'], $repo);
    $tags       = array_filter(preg_split('/\R/', trim($output)), fn(string $tag) => tag_version($tag) !== null);
    usort($tags, fn(string $a, string $b) => version_compare(tag_version($b), tag_version($a)));

    $plugin = null;
    $error  = null;
    foreach ($tags ?: [null] as $tag) {
        $ref = $tag === null ? 'HEAD' : 'refs/tags/' . $tag;
        try {
            $manifest = plugin_manifest($repo, $ref);
            if (! plugin_allows($manifest, $tribe, $junction)) {
                throw new UpgradeError('The plugin ' . $manifest['name'] . ' has no matching release. ' . plugin_mismatch($manifest, $tribe, $junction));
            }
            $plugin = $manifest + ['tag' => $tag, 'ref' => $ref];
            break;
        } catch (UpgradeError $e) {
            $error ??= $e;
        }
    }
    if ($plugin === null) {
        throw $error;
    }

    [$code, $commit] = plugin_git(['rev-parse', '--verify', $plugin['ref'] . '^{commit}'], $repo);
    if ($code !== 0) {
        throw new UpgradeError('Could not read ' . $plugin['ref'] . ' of the plugin.', $commit);
    }
    unset($plugin['ref']);
    $plugin['commit'] = trim($commit);
    $plugin['source'] = 'git';
    $plugin['url']    = $url;
    $plugin['files']  = plugin_files($repo, $plugin['commit']);
    assert_plugin_fits($plugin);

    make_dir($work . '/files');
    $sides        = array_keys(array_filter($plugin['files']));
    [$code, $log] = plugin_git(['--work-tree=' . $work . '/files', 'checkout', '--force', $plugin['commit'], '--', ...$sides], $repo);
    if ($code !== 0) {
        throw new UpgradeError('Could not check out the files of the plugin.', $log);
    }

    return $plugin;
}

function write_plugin_file(string $source, string $target): void
{
    $temporary = $target . '.plugin-' . bin2hex(random_bytes(4));
    if (! @copy($source, $temporary) || ! @chmod($temporary, fileperms($source) & 0777) || ! @rename($temporary, $target)) {
        @unlink($temporary);
        throw new UpgradeError('Could not write ' . $target . '.');
    }
}

function plugin_target(string $path): string
{
    foreach (plugin_parents($path) as $parent) {
        $folder = PROJECT_DIR . '/' . $parent;
        if (is_link($folder) || (file_exists($folder) && ! is_dir($folder))) {
            throw new UpgradeError('Could not apply ' . $path . ', because ' . $parent . ' is not a folder.');
        }
    }
    $target = PROJECT_DIR . '/' . $path;
    if (is_link($target) || is_dir($target)) {
        throw new UpgradeError('Could not apply ' . $path . ', because it is a folder or a link in this installation.');
    }
    return $target;
}

function unapply_plugins(): void
{
    $applied = applied_plugins();
    foreach ($applied['files'] as $path => $file) {
        $target = PROJECT_DIR . '/' . $path;
        if ($file['original']) {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            write_plugin_file(PLUGINS_ORIGINALS . '/' . $path, $target);
        } elseif (is_file($target) && ! unlink($target)) {
            throw new UpgradeError('Could not delete ' . $target . '.');
        }
    }
    foreach (array_reverse($applied['dirs']) as $dir) {
        @rmdir(PROJECT_DIR . '/' . $dir);
    }
    if (is_file(PLUGINS_APPLIED)) {
        unlink(PLUGINS_APPLIED);
    }
    delete_tree(PLUGINS_ORIGINALS);
    reset_opcache();
}

function apply_plugins(): void
{
    $plugins = is_file(TRIBE_DIR . '/_plugins.php') ? active_plugins() : [];
    $sources = [];
    foreach ($plugins as $name => $plugin) {
        foreach ($plugin['files']['tribe'] as $path) {
            $sources[$path] = PLUGINS_SOURCES . '/' . $name . '/tribe/' . $path;
        }
    }

    $applied = ['plugins' => array_map(fn(array $plugin) => $plugin['commit'], $plugins), 'files' => [], 'dirs' => []];
    delete_tree(PLUGINS_ORIGINALS);
    foreach ($sources as $path => $source) {
        $target   = plugin_target($path);
        $original = is_file($target);
        if ($original) {
            make_dir(dirname(PLUGINS_ORIGINALS . '/' . $path));
            write_plugin_file($target, PLUGINS_ORIGINALS . '/' . $path);
        }
        foreach (plugin_parents($path) as $parent) {
            if (! is_dir(PROJECT_DIR . '/' . $parent)) {
                $applied['dirs'][] = $parent;
            }
        }
        $applied['files'][$path] = ['original' => $original, 'hash' => hash_file('sha256', $source)];
    }
    $applied['dirs'] = array_values(array_unique($applied['dirs']));
    sort($applied['dirs'], SORT_STRING);
    write_json(PLUGINS_APPLIED, $applied);

    try {
        foreach ($sources as $path => $source) {
            $target = PROJECT_DIR . '/' . $path;
            if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0775, true)) {
                throw new UpgradeError('Could not create ' . dirname($target) . '.');
            }
            write_plugin_file($source, $target);
        }
    } catch (\Throwable $e) {
        unapply_plugins();
        throw $e;
    }
    reset_opcache();
}

function update_plugin_packages(array $before, array $after, bool $force): string
{
    $old = $before['files'][PLUGIN_COMPOSER]['hash'] ?? null;
    $new = $after['files'][PLUGIN_COMPOSER]['hash'] ?? null;
    if (($old === null && $new === null) || ($old === $new && ! $force)) {
        return '';
    }

    $backup = PLUGINS_DIR . '/.packages-' . bin2hex(random_bytes(4));
    backup_tribe($backup);
    try {
        [$code, $log] = run_command([PHP_CLI, COMPOSER_BIN, 'update', '--no-interaction', '--optimize-autoloader'], TRIBE_DIR);
        if ($code !== 0 || ! vendor_is_healthy()) {
            restore_tribe_files($backup);
            throw new UpgradeError('composer update failed for the plugins.', $log);
        }
    } finally {
        delete_tree($backup);
    }
    return $log;
}

function plugins_need_recreate(array $before, array $after): bool
{
    foreach ($before['files'] + $after['files'] as $path => $file) {
        if (($before['files'][$path]['hash'] ?? null) !== ($after['files'][$path]['hash'] ?? null)
            && preg_match('#^config/(?!tribe/app/|ember/|metadata/)#', $path) === 1) {
            return true;
        }
    }
    return false;
}

function plugins_notice(array $before, array $after): string
{
    $notice = '';
    $off    = array_keys(array_diff_key($before['plugins'], $after['plugins']));
    $off    = array_intersect($off, array_keys(installed_plugins()));
    if ($off) {
        $notice .= ' Switched off, because the major version changed: ' . implode(', ', $off) . '.';
    }
    if (plugins_need_recreate($before, $after)) {
        $notice .= ' Run docker compose up -d --force-recreate on the host to apply the configuration files of the plugins.';
    }
    return $notice;
}

function settle_plugins(array $result, array $before, bool $force): array
{
    try {
        apply_plugins();
        $after = applied_plugins();
        try {
            $log = update_plugin_packages($before, $after, $force);
        } catch (\Throwable $e) {
            unapply_plugins();
            throw $e;
        }
        $result['message'] .= plugins_notice($before, $after);
        $result['log']      = trim(($result['log'] ?? '') . "\n\n" . $log);
    } catch (\Throwable $e) {
        $result['message'] .= ' The plugins were not applied: ' . $e->getMessage() . ' Update them on the Plugins page to try again.';
        $result['log']      = trim(($result['log'] ?? '') . "\n\n" . ($e instanceof UpgradeError ? $e->log : ''));
    }
    return $result;
}

function without_plugins(callable $work): array
{
    if (! installed_plugins()) {
        return $work();
    }

    $before = applied_plugins();
    unapply_plugins();
    try {
        $result = $work();
    } catch (\Throwable $e) {
        apply_plugins();
        throw $e;
    }
    return settle_plugins($result, $before, true);
}

function refresh_plugins(array $result): array
{
    $before = applied_plugins();
    if (array_diff_key($before['plugins'], active_plugins()) || array_diff_key(active_plugins(), $before['plugins'])) {
        unapply_plugins();
        return settle_plugins($result, $before, false);
    }
    return $result;
}

function change_plugin(string $name, ?array $plugin, ?string $files): array
{
    $installed = installed_plugins();
    $before    = applied_plugins();
    $source    = PLUGINS_SOURCES . '/' . $name;
    $old       = PLUGINS_DIR . '/.old-' . bin2hex(random_bytes(4));
    make_dir(PLUGINS_SOURCES);

    unapply_plugins();
    try {
        if (is_dir($source) && ! rename($source, $old)) {
            throw new UpgradeError('Could not replace ' . $source . '.');
        }
        if ($plugin !== null && ! rename($files, $source)) {
            throw new UpgradeError('Could not write ' . $source . '.');
        }
        $next = $installed;
        unset($next[$name]);
        if ($plugin !== null) {
            $next[$name] = $plugin;
        }
        ksort($next, SORT_STRING);
        write_json(PLUGINS_INSTALLED, $next);
        apply_plugins();
        $log = update_plugin_packages($before, applied_plugins(), false);
    } catch (\Throwable $e) {
        unapply_plugins();
        if (is_dir($old)) {
            delete_tree($source);
            rename($old, $source);
        } elseif (! isset($installed[$name])) {
            delete_tree($source);
        }
        write_json(PLUGINS_INSTALLED, $installed);
        apply_plugins();
        throw new UpgradeError($e->getMessage() . ' The plugins were left as they were.', $e instanceof UpgradeError ? $e->log : '');
    }
    delete_tree($old);

    return ['notice' => plugins_notice($before, applied_plugins()), 'log' => $log];
}

function assert_plugins_can_change(): void
{
    require_framework_mounted();
    if (build_busy() && builder_alive()) {
        throw new UpgradeError('A Junction build is running. Wait until it is done.');
    }
}

function plugin_label(array $plugin): string
{
    return $plugin['name'] . ' ' . ($plugin['tag'] ?? substr($plugin['commit'], 0, 7));
}

function put_plugin(array $from, ?string $name): array
{
    assert_plugins_can_change();
    $installed = installed_plugins();

    make_dir(PLUGINS_DIR);
    $work = PLUGINS_DIR . '/.work-' . bin2hex(random_bytes(4));
    make_dir($work);
    try {
        $plugin  = obtain_plugin($from, $work);
        $current = $installed[$plugin['name']] ?? null;
        if ($name === null && $current !== null) {
            throw new UpgradeError('The plugin ' . $plugin['name'] . ' is already installed. Update or remove it instead.');
        }
        if ($name !== null && $plugin['name'] !== $name) {
            throw new UpgradeError('The repository now holds the plugin ' . $plugin['name'] . ' instead of ' . $name . '. Remove ' . $name . ' and install it again.');
        }
        if ($current !== null && $current['source'] === $plugin['source'] && $current['commit'] === $plugin['commit'] && (applied_plugins()['plugins'][$name] ?? null) === $plugin['commit']) {
            throw new UpgradeError(plugin_label($plugin) . ' is already the newest matching release.');
        }
        $plugin['installed_at'] = time();
        $change                 = change_plugin($plugin['name'], $plugin, $work . '/files');
    } finally {
        delete_tree($work);
    }

    return [
        'message' => ($current === null ? 'Installed ' : 'Updated ') . plugin_label($plugin) . '.' . junction_notice() . $change['notice'],
        'log'     => $change['log'],
    ];
}

function install_plugin(string $url, string $source, string $name): array
{
    if ($source === '') {
        return put_plugin(['source' => 'git', 'url' => $url], null);
    }
    $current = installed_plugins()[$name]['source'] ?? $source;
    return put_plugin(['source' => $source, 'name' => $name], $current === $source ? null : $name);
}

function named_plugin(string $name): array
{
    return installed_plugins()[$name] ?? throw new UpgradeError('This plugin is not installed.');
}

function update_plugin(string $name): array
{
    $plugin = named_plugin($name);
    if ($plugin['source'] !== 'git' && ! isset(source_plugins($plugin['source'])[$name])) {
        throw new UpgradeError(plugin_label($plugin) . ' is already the newest matching release.');
    }
    return put_plugin($plugin, $name);
}

function run_removal(array $plugin): void
{
    $path = 'config/tribe/app/_remove_' . str_replace('-', '_', $plugin['name']) . '.php';
    if (! isset(applied_plugins()['files'][$path]) || ! in_array($path, $plugin['files']['tribe'], true)) {
        return;
    }
    try {
        (require PROJECT_DIR . '/' . $path)();
    } catch (\Throwable $e) {
        throw new UpgradeError('The plugin ' . $plugin['name'] . ' stays installed. ' . $e->getMessage());
    }
}

function remove_plugin(string $name): array
{
    $plugin = named_plugin($name);
    assert_plugins_can_change();
    run_removal($plugin);
    $change = change_plugin($name, null, null);

    if (! array_filter(installed_plugins(), fn(array $other) => (bool) $other['files']['junction'])) {
        delete_tree(JUNCTION_CUSTOM_DIST . '/dist.json');
        delete_tree(JUNCTION_CUSTOM_DIST . '/dist.zip');
    }

    return ['message' => 'Removed ' . $name . '.' . junction_notice() . $change['notice'], 'log' => $change['log']];
}

function clear_plugin_work(): void
{
    foreach (is_dir(PLUGINS_DIR) ? scandir(PLUGINS_DIR) : [] as $entry) {
        if (preg_match('/^\.(work|old|packages)-/', $entry) === 1) {
            delete_tree(PLUGINS_DIR . '/' . $entry);
        }
    }
}

function plugins_status(): array
{
    $tribe    = tribe_major();
    $junction = junction_major();
    $applied  = applied_plugins()['plugins'];
    $builds   = junction_plugins();
    $plugins  = [];
    foreach (installed_plugins() as $name => $plugin) {
        $allowed   = plugin_allows($plugin, $tribe, $junction);
        $plugins[] = $plugin + [
            'active' => $allowed && ($applied[$name] ?? null) === $plugin['commit'],
            'reason' => $allowed ? null : brand_text(plugin_mismatch($plugin, $tribe, $junction)),
        ];
    }

    return [
        'status'          => 'success',
        'mode'            => mode(),
        'available'       => is_writable(VERSIONS_DIR) && framework_available(),
        'tribe_major'     => $tribe,
        'junction_major'  => $junction,
        'plugins'         => $plugins,
        'junction_builds' => plugins_to_build(),
        'junction_ready'  => junction_has_plugins($builds),
    ];
}
