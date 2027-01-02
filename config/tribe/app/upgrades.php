<?php

require __DIR__ . '/_loomd.php';

const JUNCTION_DIST        = '/var/www/junction/dist';
const JUNCTION_REPO_URL    = 'https://github.com/tribe-framework/junction';
const JUNCTION_ASSET       = 'dist.zip';
const COMPOSER_BIN         = '/usr/bin/composer';
const FRAMEWORK_REPO_URL   = 'https://github.com/tribe-framework/tribe';
const CORE_REPO_URL        = 'https://github.com/tribe-framework/tribe-core';
const CORE_PACKAGE         = 'tribe/core';
const JUNCTION_BUILD_DIR   = VERSIONS_DIR . '/junction-build';
const JUNCTION_CUSTOM_DIST = VERSIONS_DIR . '/junction-custom';
const LOOM_JUNCTION_DIST   = '/var/www/loom-junction';
const BUILDER_TIMEOUT      = 15;

const JUNCTION_KEEP_ON_UPGRADE = ['uploads', '.env', 'vendor', 'composer.lock', 'assets/css/custom.css', 'assets/js/custom.js'];
const JUNCTION_KEEP_ON_RESTORE = ['uploads', '.env', 'assets/css/custom.css', 'assets/js/custom.js'];
const JUNCTION_BACKUP_SKIP     = ['uploads'];

const FRAMEWORK_PROTECTED = ['.git', '.env', '.loomd', 'docker-compose.yml', 'logs', 'applications', 'uploads', 'config/mysql/my.cnf'];
const FRAMEWORK_GENERATED = ['config/tribe/app/vendor', 'config/tribe/app/composer.lock', 'config/tribe/app/custom', 'config/tribe/app/uploads', 'config/junction/dist'];
const FRAMEWORK_KEEP      = [...FRAMEWORK_PROTECTED, ...FRAMEWORK_GENERATED];

require __DIR__ . '/_plugins.php';

final class UpgradeError extends RuntimeException
{
    public string $log = '';

    public function __construct(string $message, string $log = '')
    {
        parent::__construct($message);
        $this->log = $log;
    }
}

function protected_roots(): array
{
    $roots = [];
    $paths = [TRIBE_DIR . '/uploads', JUNCTION_DIST . '/uploads'];
    foreach (FRAMEWORK_PROTECTED as $relative) {
        $paths[] = PROJECT_DIR . '/' . $relative;
    }
    foreach ($paths as $path) {
        $real = realpath($path);
        if ($real !== false) {
            $roots[] = $real;
        }
        $roots[] = $path;
    }
    return array_unique($roots);
}

function is_protected(string $path): bool
{
    $candidates = [$path];
    $real       = realpath($path);
    if ($real !== false) {
        $candidates[] = $real;
    }

    foreach ($candidates as $candidate) {
        foreach (protected_roots() as $root) {
            if ($candidate === $root || str_starts_with($candidate, $root . '/')) {
                return true;
            }
        }
    }

    return false;
}

function assert_not_protected(string $path): void
{
    if (is_protected($path)) {
        throw new UpgradeError('Refused to modify a protected path: ' . $path);
    }
}

function delete_tree(string $path): void
{
    if (! file_exists($path) && ! is_link($path)) {
        return;
    }

    assert_not_protected($path);

    if (is_link($path) || ! is_dir($path)) {
        if (! unlink($path)) {
            throw new UpgradeError('Could not delete ' . $path);
        }
        return;
    }

    foreach (scandir($path) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        delete_tree($path . '/' . $entry);
    }

    if (! rmdir($path)) {
        throw new UpgradeError('Could not delete ' . $path);
    }
}

function copy_entry(string $source, string $target): void
{
    assert_not_protected($target);

    if (is_link($source)) {
        if (! symlink(readlink($source), $target)) {
            throw new UpgradeError('Could not link ' . $target);
        }
        return;
    }

    $temporary = $target . '.upgrade-' . bin2hex(random_bytes(4));
    error_clear_last();
    if (! @copy($source, $temporary)) {
        $reason = is_readable($source)
            ? (error_get_last()['message'] ?? 'unknown error')
            : 'the file is not readable by ' . (function_exists('posix_geteuid') ? 'uid ' . posix_geteuid() : 'php-fpm') . ' (mode ' . substr(sprintf('%o', @fileperms($source)), -4) . ', owner uid ' . @fileowner($source) . ')';
        @unlink($temporary);
        throw new UpgradeError('Could not copy ' . $source . ' to ' . $target . ': ' . $reason);
    }

    @chmod($temporary, fileperms($source) & 0777);

    if (! rename($temporary, $target)) {
        @unlink($temporary);
        throw new UpgradeError('Could not write ' . $target);
    }
}

function make_dir(string $path): void
{
    assert_not_protected($path);
    if (! is_dir($path) && ! mkdir($path, 0775, true) && ! is_dir($path)) {
        throw new UpgradeError('Could not create ' . $path);
    }
}

function copy_tree(string $source, string $target, array $skip = [], string $relative = ''): void
{
    make_dir($target);

    foreach (scandir($source) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $rel = ltrim($relative . '/' . $entry, '/');
        if (in_array($rel, $skip, true)) {
            continue;
        }

        $from = $source . '/' . $entry;
        $to   = $target . '/' . $entry;

        if (is_dir($from) && ! is_link($from)) {
            copy_tree($from, $to, $skip, $rel);
        } else {
            copy_entry($from, $to);
        }
    }
}

function sync_tree(string $source, string $target, array $keep, string $relative = ''): void
{
    make_dir($target);

    foreach (scandir($source) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $rel  = ltrim($relative . '/' . $entry, '/');
        $from = $source . '/' . $entry;
        $to   = $target . '/' . $entry;

        if (is_protected($to)) {
            continue;
        }

        if (in_array($rel, $keep, true) && (file_exists($to) || is_link($to))) {
            continue;
        }

        if (is_dir($from) && ! is_link($from)) {
            if ((file_exists($to) || is_link($to)) && (! is_dir($to) || is_link($to))) {
                delete_tree($to);
            }
            sync_tree($from, $to, $keep, $rel);
        } else {
            if (is_dir($to) && ! is_link($to)) {
                delete_tree($to);
            } elseif (is_link($to)) {
                delete_tree($to);
            }
            copy_entry($from, $to);
        }
    }

    foreach (scandir($target) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $rel = ltrim($relative . '/' . $entry, '/');
        if (in_array($rel, $keep, true) || is_protected($target . '/' . $entry)) {
            continue;
        }

        if (! file_exists($source . '/' . $entry) && ! is_link($source . '/' . $entry)) {
            delete_tree($target . '/' . $entry);
        }
    }
}

function read_json(string $path): ?array
{
    if (! is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function write_json(string $path, array $data): void
{
    $temporary = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($temporary, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false || ! rename($temporary, $path)) {
        @unlink($temporary);
        throw new UpgradeError('Could not write ' . $path);
    }
}

function kind_dir(string $kind): string
{
    return VERSIONS_DIR . '/' . $kind;
}

function previous_dir(string $kind): string
{
    return kind_dir($kind) . '/previous';
}

function previous_meta(string $kind): ?array
{
    return read_json(previous_dir($kind) . '/meta.json');
}

function clear_pending(string $kind): void
{
    if (! is_dir(kind_dir($kind))) {
        return;
    }
    foreach (scandir(kind_dir($kind)) as $entry) {
        if (str_starts_with($entry, '.pending-')) {
            delete_tree(kind_dir($kind) . '/' . $entry);
        }
    }
}

function new_pending_dir(string $kind): string
{
    make_dir(kind_dir($kind));
    $dir = kind_dir($kind) . '/.pending-' . bin2hex(random_bytes(4));
    make_dir($dir);
    return $dir;
}

function promote_pending(string $kind, string $pending): void
{
    delete_tree(previous_dir($kind));
    if (! rename($pending, previous_dir($kind))) {
        throw new UpgradeError('Could not keep the previous version for revert.');
    }
}

function reset_opcache(): void
{
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
}

function core_installed(): ?string
{
    $lock = read_json(TRIBE_DIR . '/composer.lock') ?? [];
    foreach (($lock['packages'] ?? []) as $package) {
        if (($package['name'] ?? '') === CORE_PACKAGE) {
            return $package['version'] ?? null;
        }
    }
    return null;
}

function tag_version(?string $tag): ?string
{
    return ($tag !== null && preg_match('/^v?(\d+(?:\.\d+)*)$/', $tag, $match)) ? $match[1] : null;
}

function latest_tag(string $repoUrl): array
{
    static $found = [];
    return $found[$repoUrl] ??= find_latest_tag($repoUrl);
}

function find_latest_tag(string $repoUrl): array
{
    [$code, $output] = run_command(['git', 'ls-remote', '--tags', '--refs', $repoUrl . '.git'], sys_get_temp_dir());
    if ($code !== 0) {
        throw new UpgradeError('Could not read the tags of ' . $repoUrl . ' from GitHub.', $output);
    }

    $latest = null;
    foreach (preg_split('/\R/', trim($output)) as $line) {
        $tag     = preg_replace('#^.*\trefs/tags/#', '', $line);
        $version = tag_version($tag);
        if ($version !== null && ($latest === null || version_compare($version, $latest['version'], '>'))) {
            $latest = ['tag' => $tag, 'version' => $version];
        }
    }

    if ($latest === null) {
        throw new UpgradeError('No version tags found in ' . $repoUrl . '.', $output);
    }

    $latest['html_url'] = $repoUrl . '/releases/tag/' . rawurlencode($latest['tag']);
    return $latest;
}

function update_available(?array $latest, ?string $installed): bool
{
    if ($latest === null) {
        return false;
    }
    $version = tag_version($installed);
    return $version === null || version_compare($latest['version'], $version, '>');
}

function junction_installed(): ?array
{
    return read_json(kind_dir('junction') . '/installed.json');
}

function http_get(string $url, string $accept, ?string $saveTo = null): string
{
    $context = stream_context_create(['http' => [
        'method'          => 'GET',
        'header'          => "User-Agent: tribe-version-upgrades\r\nAccept: $accept\r\nCache-Control: no-cache\r\n",
        'timeout'         => 120,
        'follow_location' => 1,
        'max_redirects'   => 5,
        'ignore_errors'   => true,
    ]]);

    $stream = @fopen($url, 'rb', false, $context);
    if ($stream === false) {
        throw new UpgradeError('Could not reach ' . $url);
    }

    $status = 0;
    foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
            $status = (int) $match[1];
        }
    }

    if ($status < 200 || $status >= 300) {
        fclose($stream);
        throw new UpgradeError('GitHub responded with ' . $status . ' for ' . $url);
    }

    if ($saveTo === null) {
        $body = stream_get_contents($stream);
        fclose($stream);
        return (string) $body;
    }

    $file = fopen($saveTo, 'wb');
    if ($file === false || stream_copy_to_stream($stream, $file) === false) {
        fclose($stream);
        throw new UpgradeError('Could not download ' . $url);
    }
    fclose($stream);
    fclose($file);
    return $saveTo;
}

function download_junction(string $tag, string $saveTo): void
{
    http_get(JUNCTION_REPO_URL . '/raw/refs/tags/' . rawurlencode($tag) . '/' . JUNCTION_ASSET, 'application/zip', $saveTo);
}

function read_custom_dist(string $dir): ?array
{
    clearstatcache();
    $meta = read_json($dir . '/dist.json');
    if ($meta === null || ! is_string($meta['version'] ?? null) || ! is_file($dir . '/dist.zip')) {
        return null;
    }
    return $meta + ['zip' => $dir . '/dist.zip'];
}

function matching_dist(string $dir, array $plugins): ?array
{
    $dist = read_custom_dist($dir);
    return ($dist['plugins_hash'] ?? null) === plugins_hash($plugins) ? $dist : null;
}

function junction_source(): array
{
    $plugins = junction_plugins();
    if ($plugins) {
        $own    = matching_dist(JUNCTION_CUSTOM_DIST, $plugins);
        $shared = matching_dist(LOOM_JUNCTION_DIST . '/threads', $plugins);
        if ($shared !== null && ($own === null || version_compare(tag_version($shared['tag']), tag_version($own['tag']), '>='))) {
            return ['kind' => 'shared', 'dist' => $shared];
        }
        return ['kind' => 'custom', 'dist' => $own];
    }

    $loom = read_custom_dist(LOOM_JUNCTION_DIST);
    if ($loom !== null && ($loom['private'] ?? false) !== true) {
        return ['kind' => 'loom', 'dist' => $loom];
    }

    return ['kind' => 'github', 'dist' => null];
}

function junction_target(array $source): array
{
    if ($source['kind'] === 'github') {
        return latest_tag(JUNCTION_REPO_URL);
    }

    if ($source['dist'] === null) {
        throw new UpgradeError('Build the custom Junction dist first.');
    }

    return ['tag' => $source['dist']['version'], 'zip' => $source['dist']['zip'], 'html_url' => null];
}

function junction_update_available(array $source, ?array $target, ?string $installed): bool
{
    if ($target === null) {
        return false;
    }
    return $source['kind'] === 'github' ? update_available($target, $installed) : $target['tag'] !== $installed;
}

function builder_alive(): bool
{
    clearstatcache();
    $heartbeat = JUNCTION_BUILD_DIR . '/heartbeat';
    return is_file($heartbeat) && time() - filemtime($heartbeat) < BUILDER_TIMEOUT;
}

function build_state(): ?array
{
    return read_json(JUNCTION_BUILD_DIR . '/state.json');
}

function build_busy(): bool
{
    return is_file(JUNCTION_BUILD_DIR . '/request.json') || (build_state()['state'] ?? null) === 'running';
}

function plugins_to_build(): array
{
    return junction_source()['kind'] === 'custom' ? array_keys(junction_plugins()) : [];
}

function junction_builds(): array
{
    $builds = [];
    $own    = junction_plugins();
    if (plugins_to_build()) {
        $builds['own'] = [
            'plugins' => $own,
            'dist'    => JUNCTION_CUSTOM_DIST,
            'private' => in_array('loom', array_column($own, 'type'), true),
        ];
    }
    $threads = published_junction_plugins();
    if ($threads) {
        $builds['threads'] = ['plugins' => $threads, 'dist' => JUNCTION_CUSTOM_DIST . '/threads', 'private' => false];
    }
    return $builds;
}

function build_is_current(array $build, ?string $tag): bool
{
    $dist = matching_dist($build['dist'], $build['plugins']);
    return $dist !== null && $dist['tag'] === $tag;
}

function build_junction(): array
{
    $builds = junction_builds();
    if (! $builds) {
        throw new UpgradeError('Install a plugin with Junction files first.');
    }
    if (! builder_alive()) {
        throw new UpgradeError('The junction_builder container is not running. Run docker compose up -d on the host.');
    }
    if (build_busy()) {
        throw new UpgradeError('A Junction build is already running.');
    }

    $latest = latest_tag(JUNCTION_REPO_URL);
    $due    = array_filter($builds, fn(array $build) => ! build_is_current($build, $latest['tag'])) ?: $builds;
    write_json(JUNCTION_BUILD_DIR . '/request.json', [
        'id'           => bin2hex(random_bytes(6)),
        'tag'          => $latest['tag'],
        'builds'       => array_map(fn(string $target, array $build) => [
            'target'       => $target,
            'plugins'      => array_keys($build['plugins']),
            'plugins_hash' => plugins_hash($build['plugins']),
            'private'      => $build['private'],
        ], array_keys($due), $due),
        'requested_at' => time(),
    ]);

    return ['message' => 'Building a custom Junction from ' . $latest['tag'] . '. Update Junction once the build is done.'];
}

function build_log(int $offset): array
{
    $log   = (string) @file_get_contents(JUNCTION_BUILD_DIR . '/build.log');
    $reset = $offset > strlen($log);
    $from  = $reset ? 0 : $offset;

    return [
        'status'  => 'success',
        'pending' => is_file(JUNCTION_BUILD_DIR . '/request.json'),
        'build'   => build_state(),
        'log'     => substr($log, $from),
        'offset'  => strlen($log),
        'reset'   => $reset,
    ];
}

function project_is_loom(): bool
{
    $compose = PROJECT_DIR . '/docker-compose.yml';
    return is_file($compose)
    && preg_match('#^\s*-\s*(\./)?config/docker-compose\.loom\.yml\s*$#m', (string) file_get_contents($compose)) === 1;
}

function build_summary(?array $build, ?string $tag): array
{
    $dist = $build === null ? null : read_custom_dist($build['dist']);
    unset($dist['zip']);
    return [
        'plugins'           => array_keys($build['plugins'] ?? []),
        'dist'              => $dist,
        'rebuild_available' => $build !== null && ! build_is_current($build, $tag ?? $dist['tag'] ?? null),
    ];
}

function custom_status(): ?array
{
    $builds = junction_builds();
    if (! $builds) {
        return null;
    }

    $latest = latest_status(JUNCTION_REPO_URL, null);
    $tag    = $latest['latest']['tag'] ?? null;

    return build_summary($builds['own'] ?? null, $tag) + [
        'threads'           => isset($builds['threads']) ? build_summary($builds['threads'], $tag) : null,
        'latest'            => $latest['latest'],
        'latest_error'      => $latest['latest_error'],
        'is_loom'           => project_is_loom(),
        'builder'           => builder_alive(),
        'pending'           => is_file(JUNCTION_BUILD_DIR . '/request.json'),
        'build'             => build_state(),
    ];
}

function junction_status(): array
{
    $source = junction_source();
    $target = null;
    $error  = null;
    try {
        $target = junction_target($source);
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
    unset($target['zip']);

    $installed = junction_installed();

    return [
        'available'        => is_dir(JUNCTION_DIST) && is_writable(JUNCTION_DIST) && is_file(JUNCTION_DIST . '/index.php'),
        'previous'         => previous_meta('junction'),
        'source'           => $source['kind'],
        'installed'        => $installed['tag'] ?? null,
        'installed_source' => $installed['source'] ?? null,
        'latest'           => $target,
        'latest_error'     => $error,
        'update_available' => junction_update_available($source, $target, $installed['tag'] ?? null),
    ];
}

function installed_versions(): array
{
    return [
        'status'    => 'success',
        'junction'  => junction_installed()['tag'] ?? null,
        'framework' => framework_installed()['tag'] ?? null,
        'tribe'     => core_installed(),
    ];
}

function find_dist_root(string $base): ?string
{
    $queue = [$base];
    while ($queue) {
        $dir = array_shift($queue);
        if (is_file($dir . '/index.php') && is_dir($dir . '/assets')) {
            return $dir;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '__MACOSX') {
                continue;
            }
            if (is_dir($dir . '/' . $entry) && ! is_link($dir . '/' . $entry)) {
                $queue[] = $dir . '/' . $entry;
            }
        }
    }
    return null;
}

function require_ready(): void
{
    if (! is_dir(VERSIONS_DIR) || ! is_writable(VERSIONS_DIR)) {
        throw new UpgradeError('The backups folder ' . VERSIONS_DIR . ' is missing or not writable. Update docker-compose.yml and restart the stack.');
    }
}

function require_junction_mounted(): void
{
    if (! is_dir(JUNCTION_DIST) || ! is_writable(JUNCTION_DIST) || ! is_file(JUNCTION_DIST . '/index.php')) {
        throw new UpgradeError('Junction dist is not mounted or not writable at ' . JUNCTION_DIST . '.');
    }
}

function backup_junction(string $dir): void
{
    try {
        copy_tree(JUNCTION_DIST, $dir . '/files', JUNCTION_BACKUP_SKIP);
        write_json($dir . '/meta.json', [
            'created_at' => time(),
            'version'    => junction_installed()['tag'] ?? null,
            'source'     => junction_installed()['source'] ?? null,
        ]);
    } catch (\Throwable $e) {
        delete_tree($dir);
        throw new UpgradeError('Backup failed, nothing was changed: ' . $e->getMessage());
    }
}

function restore_junction_files(string $backupDir): void
{
    sync_tree($backupDir . '/files', JUNCTION_DIST, JUNCTION_KEEP_ON_RESTORE);
}

function set_junction_installed(?string $tag, ?string $source): void
{
    make_dir(kind_dir('junction'));
    write_json(kind_dir('junction') . '/installed.json', ['tag' => $tag, 'source' => $source, 'installed_at' => time()]);
}

function upgrade_junction(): array
{
    require_junction_mounted();

    $installed = junction_installed()['tag'] ?? null;
    $source    = junction_source();
    $latest    = junction_target($source);
    if (! junction_update_available($source, $latest, $installed)) {
        throw new UpgradeError('Junction is already at ' . $installed . '.');
    }

    $work = VERSIONS_DIR . '/.work-' . bin2hex(random_bytes(4));
    make_dir($work);

    try {
        $zipPath = $work . '/' . JUNCTION_ASSET;
        if (isset($latest['zip'])) {
            if (! @copy($latest['zip'], $zipPath)) {
                throw new UpgradeError('Could not read the custom ' . JUNCTION_ASSET . ' at ' . $latest['zip'] . '.');
            }
        } else {
            download_junction($latest['tag'], $zipPath);
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true || ! $zip->extractTo($work . '/extracted')) {
            throw new UpgradeError('Could not unpack ' . JUNCTION_ASSET . '.');
        }
        $zip->close();

        $root = find_dist_root($work . '/extracted');
        if ($root === null) {
            throw new UpgradeError(JUNCTION_ASSET . ' does not contain a Junction dist with index.php and assets.');
        }

        $pending = new_pending_dir('junction');
        backup_junction($pending);

        $log = '';
        try {
            $composerChanged = @md5_file($root . '/composer.json') !== @md5_file(JUNCTION_DIST . '/composer.json');
            sync_tree($root, JUNCTION_DIST, JUNCTION_KEEP_ON_UPGRADE);

            if ($composerChanged && is_file(JUNCTION_DIST . '/composer.json')) {
                [$code, $log] = run_command([PHP_CLI, COMPOSER_BIN, 'update', '--no-interaction', '--optimize-autoloader'], JUNCTION_DIST);
                if ($code !== 0) {
                    throw new UpgradeError('composer update failed for Junction.', $log);
                }
            }

            set_junction_installed($latest['tag'], $source['kind']);
        } catch (\Throwable $e) {
            restore_junction_files($pending);
            delete_tree($pending);
            $message = $e->getMessage() . ' Junction was restored to the previous version.';
            throw new UpgradeError($message, $e instanceof UpgradeError ? $e->log : '');
        }

        promote_pending('junction', $pending);
    } finally {
        delete_tree($work);
    }

    reset_opcache();

    return [
        'message'         => 'Junction updated from ' . ($installed ?? 'unknown') . ' to ' . $latest['tag'] . '.',
        'log'             => $log,
        'reload_junction' => true,
    ];
}

function revert_junction(): array
{
    require_junction_mounted();

    $previous = previous_dir('junction');
    $meta     = previous_meta('junction');
    if ($meta === null) {
        throw new UpgradeError('There is no previous Junction version to revert to.');
    }

    $pending = new_pending_dir('junction');
    backup_junction($pending);

    try {
        restore_junction_files($previous);
        set_junction_installed($meta['version'] ?? null, $meta['source'] ?? null);
    } catch (\Throwable $e) {
        restore_junction_files($pending);
        delete_tree($pending);
        throw new UpgradeError('Revert failed: ' . $e->getMessage() . ' Junction was left as it was.');
    }

    delete_tree($pending);
    delete_tree($previous);
    reset_opcache();

    return [
        'message'         => 'Junction reverted to ' . ($meta['version'] ?? 'the version from ' . gmdate('Y-m-d H:i', $meta['created_at']) . ' UTC') . '.',
        'reload_junction' => true,
    ];
}

function backup_tribe(string $dir): void
{
    try {
        make_dir($dir);
        if (is_dir(TRIBE_DIR . '/vendor')) {
            copy_tree(TRIBE_DIR . '/vendor', $dir . '/vendor');
        }
        if (is_file(TRIBE_DIR . '/composer.lock')) {
            copy_entry(TRIBE_DIR . '/composer.lock', $dir . '/composer.lock');
        }
        write_json($dir . '/meta.json', [
            'created_at' => time(),
            'version'    => core_installed(),
            'has_vendor' => is_dir($dir . '/vendor'),
            'has_lock'   => is_file($dir . '/composer.lock'),
        ]);
    } catch (\Throwable $e) {
        delete_tree($dir);
        throw new UpgradeError('Backup failed, nothing was changed: ' . $e->getMessage());
    }
}

function restore_tribe_files(string $backupDir): void
{
    $meta  = read_json($backupDir . '/meta.json') ?? [];
    $token = bin2hex(random_bytes(4));

    if (! empty($meta['has_vendor'])) {
        $incoming = TRIBE_DIR . '/.vendor-incoming-' . $token;
        $outgoing = TRIBE_DIR . '/.vendor-outgoing-' . $token;

        copy_tree($backupDir . '/vendor', $incoming);

        if (is_dir(TRIBE_DIR . '/vendor') && ! rename(TRIBE_DIR . '/vendor', $outgoing)) {
            delete_tree($incoming);
            throw new UpgradeError('Could not move the current vendor folder aside.');
        }

        if (! rename($incoming, TRIBE_DIR . '/vendor')) {
            if (is_dir($outgoing)) {
                rename($outgoing, TRIBE_DIR . '/vendor');
            }
            throw new UpgradeError('Could not put the restored vendor folder in place.');
        }

        delete_tree($outgoing);
    }

    if (! empty($meta['has_lock'])) {
        copy_entry($backupDir . '/composer.lock', TRIBE_DIR . '/composer.lock');
    } elseif (is_file(TRIBE_DIR . '/composer.lock')) {
        unlink(TRIBE_DIR . '/composer.lock');
    }

    reset_opcache();
}

function upgrade_tribe(): array
{
    $installed = core_installed();
    $latest    = latest_tag(CORE_REPO_URL);
    if (! update_available($latest, $installed)) {
        throw new UpgradeError('Tribe core is already at ' . $installed . '.');
    }

    $pending = new_pending_dir('tribe');
    backup_tribe($pending);

    $command = [PHP_CLI, COMPOSER_BIN, 'update'];
    if (is_file(TRIBE_DIR . '/composer.lock')) {
        array_push($command, CORE_PACKAGE, '--with-dependencies');
    }
    array_push($command, '--with', CORE_PACKAGE . ':' . $latest['version'], '--no-interaction', '--optimize-autoloader');

    [$code, $log] = run_command($command, TRIBE_DIR);

    $error = null;
    if ($code !== 0) {
        $error = 'composer update failed.';
    } elseif (! vendor_is_healthy()) {
        $error = 'The updated packages did not load.';
    } elseif (tag_version(core_installed()) !== $latest['version']) {
        $error = 'Composer did not install ' . $latest['tag'] . '. Check the ' . CORE_PACKAGE . ' constraint in composer.json.';
    }

    if ($error !== null) {
        restore_tribe_files($pending);
        delete_tree($pending);
        throw new UpgradeError($error . ' Tribe core was restored to the previous version.', $log);
    }

    promote_pending('tribe', $pending);
    reset_opcache();

    return [
        'message' => 'Tribe core updated from ' . ($installed ?? 'unknown') . ' to ' . $latest['tag'] . '.',
        'log'     => $log,
    ];
}

function revert_tribe(): array
{
    $previous = previous_dir('tribe');
    $meta     = previous_meta('tribe');
    if ($meta === null) {
        throw new UpgradeError('There is no previous Tribe core version to revert to.');
    }

    $pending = new_pending_dir('tribe');
    backup_tribe($pending);

    try {
        restore_tribe_files($previous);
        if (! vendor_is_healthy()) {
            throw new UpgradeError('The restored packages did not load.');
        }
    } catch (\Throwable $e) {
        restore_tribe_files($pending);
        delete_tree($pending);
        throw new UpgradeError('Revert failed: ' . $e->getMessage() . ' Tribe was left as it was.');
    }

    delete_tree($pending);
    delete_tree($previous);

    $version = is_string($meta['version'] ?? null) ? $meta['version'] : null;

    return ['message' => 'Tribe core reverted to ' . ($version ?? 'the version from ' . gmdate('Y-m-d H:i', $meta['created_at']) . ' UTC') . '.'];
}

function framework_installed(): ?array
{
    return read_json(kind_dir('framework') . '/installed.json');
}

function set_framework_installed(?string $tag): void
{
    make_dir(kind_dir('framework'));
    write_json(kind_dir('framework') . '/installed.json', ['tag' => $tag, 'installed_at' => time()]);
}

function framework_available(): bool
{
    return is_dir(PROJECT_DIR) && is_writable(PROJECT_DIR) && is_file(PROJECT_DIR . '/config/tribe/app/upgrades.php');
}

function require_framework_mounted(): void
{
    if (! framework_available()) {
        throw new UpgradeError('The project folder is not mounted or not writable at ' . PROJECT_DIR . '.');
    }
}

function extract_zip(string $zipPath, string $target): void
{
    $zip = new \ZipArchive();
    if ($zip->open($zipPath) !== true || ! $zip->extractTo($target)) {
        throw new UpgradeError('Could not unpack ' . basename($zipPath) . '.');
    }

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_ends_with($name, '/') || ! $zip->getExternalAttributesIndex($i, $os, $attributes) || $os !== \ZipArchive::OPSYS_UNIX) {
            continue;
        }
        $mode = ($attributes >> 16) & 0777;
        if ($mode !== 0) {
            @chmod($target . '/' . $name, $mode);
        }
    }

    $zip->close();
}

function find_framework_root(string $base): ?string
{
    $queue = [$base];
    while ($queue) {
        $dir = array_shift($queue);
        if (is_file($dir . '/config/tribe/app/upgrades.php') && is_file($dir . '/config/setup.sh')) {
            return $dir;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '__MACOSX') {
                continue;
            }
            if (is_dir($dir . '/' . $entry) && ! is_link($dir . '/' . $entry)) {
                $queue[] = $dir . '/' . $entry;
            }
        }
    }
    return null;
}

function framework_changes(string $source, string $target, string $relative = ''): array
{
    $changes = [];

    foreach (scandir($source) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $rel = ltrim($relative . '/' . $entry, '/');
        if (in_array($rel, FRAMEWORK_KEEP, true)) {
            continue;
        }

        $from = $source . '/' . $entry;
        $to   = $target . '/' . $entry;

        if (is_dir($from) && ! is_link($from)) {
            if (is_dir($to) && ! is_link($to)) {
                array_push($changes, ...framework_changes($from, $to, $rel));
            } else {
                $changes[] = '+ ' . $rel . '/';
            }
        } elseif (! is_file($to) || is_link($to)) {
            $changes[] = '+ ' . $rel;
        } elseif (md5_file($from) !== md5_file($to) || (fileperms($from) & 0111) !== (fileperms($to) & 0111)) {
            $changes[] = '~ ' . $rel;
        }
    }

    if (is_dir($target)) {
        foreach (scandir($target) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $rel = ltrim($relative . '/' . $entry, '/');
            if (! in_array($rel, FRAMEWORK_KEEP, true) && ! file_exists($source . '/' . $entry) && ! is_link($source . '/' . $entry)) {
                $changes[] = '- ' . $rel;
            }
        }
    }

    return $changes;
}

function backup_framework(string $dir, bool $withVendor): void
{
    try {
        copy_tree(PROJECT_DIR, $dir . '/files', FRAMEWORK_KEEP);
        if ($withVendor) {
            backup_tribe($dir . '/tribe');
        }
        write_json($dir . '/meta.json', [
            'created_at' => time(),
            'version'    => framework_installed()['tag'] ?? null,
        ]);
    } catch (\Throwable $e) {
        delete_tree($dir);
        throw new UpgradeError('Backup failed, nothing was changed: ' . $e->getMessage());
    }
}

function restore_framework_files(string $backupDir): void
{
    sync_tree($backupDir . '/files', PROJECT_DIR, FRAMEWORK_KEEP);
    if (is_dir($backupDir . '/tribe')) {
        restore_tribe_files($backupDir . '/tribe');
    }
}

function upgrade_framework(): array
{
    require_framework_mounted();

    $installed = framework_installed()['tag'] ?? null;
    $latest    = latest_tag(FRAMEWORK_REPO_URL);
    if (! update_available($latest, $installed)) {
        throw new UpgradeError('Tribe is already at ' . $installed . '.');
    }

    $work = VERSIONS_DIR . '/.work-' . bin2hex(random_bytes(4));
    make_dir($work);

    try {
        $zipPath = $work . '/framework.zip';
        http_get(FRAMEWORK_REPO_URL . '/archive/refs/tags/' . rawurlencode($latest['tag']) . '.zip', 'application/zip', $zipPath);
        extract_zip($zipPath, $work . '/extracted');

        $root = find_framework_root($work . '/extracted');
        if ($root === null) {
            throw new UpgradeError('The downloaded archive does not contain a Tribe project.');
        }

        $changes         = framework_changes($root, PROJECT_DIR);
        $composerChanged = @md5_file($root . '/config/tribe/app/composer.json') !== @md5_file(TRIBE_DIR . '/composer.json');

        $pending = new_pending_dir('framework');
        backup_framework($pending, $composerChanged);

        $log = '';
        try {
            sync_tree($root, PROJECT_DIR, FRAMEWORK_KEEP);

            if ($composerChanged) {
                [$code, $log] = run_command([PHP_CLI, COMPOSER_BIN, 'update', '--no-interaction', '--optimize-autoloader'], TRIBE_DIR);
                if ($code !== 0 || ! vendor_is_healthy()) {
                    throw new UpgradeError('composer update failed for Tribe.', $log);
                }
            }

            set_framework_installed($latest['tag']);
        } catch (\Throwable $e) {
            restore_framework_files($pending);
            delete_tree($pending);
            $message = $e->getMessage() . ' Tribe was restored to the previous version.';
            throw new UpgradeError($message, $e instanceof UpgradeError ? $e->log : '');
        }

        promote_pending('framework', $pending);
    } finally {
        delete_tree($work);
    }

    reset_opcache();

    $restart = false;
    foreach ($changes as $change) {
        if (! str_starts_with(substr($change, 2), 'config/tribe/app/')) {
            $restart = true;
            break;
        }
    }

    return [
        'message'          => 'Tribe updated from ' . ($installed ?? 'unknown') . ' to ' . $latest['tag'] . '.',
        'log'              => trim(implode("\n", $changes) . "\n\n" . $log),
        'restart_required' => $restart,
    ];
}

function revert_framework(): array
{
    require_framework_mounted();

    $previous = previous_dir('framework');
    $meta     = previous_meta('framework');
    if ($meta === null) {
        throw new UpgradeError('There is no previous Tribe version to revert to.');
    }

    $pending = new_pending_dir('framework');
    backup_framework($pending, is_dir($previous . '/tribe'));

    try {
        restore_framework_files($previous);
        set_framework_installed($meta['version'] ?? null);
    } catch (\Throwable $e) {
        restore_framework_files($pending);
        delete_tree($pending);
        throw new UpgradeError('Revert failed: ' . $e->getMessage() . ' Tribe was left as it was.');
    }

    delete_tree($pending);
    delete_tree($previous);
    reset_opcache();

    return [
        'message'          => 'Tribe reverted to ' . ($meta['version'] ?? 'the version from ' . gmdate('Y-m-d H:i', $meta['created_at']) . ' UTC') . '. Run docker compose up -d on the host to apply the configuration changes.',
        'restart_required' => true,
    ];
}

function upgrade_all(): array
{
    $result = [];
    $steps  = [
        [framework_status(...), fn() => without_plugins(upgrade_framework(...))],
        [tribe_status(...), upgrade_tribe(...)],
        [junction_status(...), fn() => refresh_plugins(upgrade_junction())],
    ];

    foreach ($steps as [$status, $upgrade]) {
        $current = $status();
        if (! $current['available'] || ! $current['update_available']) {
            continue;
        }

        try {
            $step = $upgrade();
        } catch (\Throwable $e) {
            if (! $result) {
                throw $e;
            }
            $step = ['error_message' => $e->getMessage(), 'log' => $e instanceof UpgradeError ? $e->log : ''];
        }

        $message = trim(($result['message'] ?? '') . ' ' . ($step['message'] ?? ''));
        $log     = trim(($result['log'] ?? '') . "\n\n" . ($step['log'] ?? ''));
        $result  = ['message' => $message, 'log' => $log] + $step + $result;

        if (isset($step['error_message'])) {
            break;
        }
    }

    if (! $result) {
        throw new UpgradeError('No updates are available.');
    }

    return $result;
}

function start_stack(): array
{
    if (mode() !== 'thread') {
        return request_job('up', 'stack');
    }
    return loomd(ACCESS_SOCKET, ['action' => 'up']) ?? [];
}

function apply_framework(array $data): array
{
    $job = start_stack()['job'] ?? null;

    $data['message'] .= $job === null
        ? ' Run docker compose up -d on the host to apply the configuration changes.'
        : ' docker compose up -d was started to apply the configuration changes.';

    return $data + ['job' => $job];
}

function is_busy(): bool
{
    $handle = @fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($handle === false) {
        return false;
    }
    $free = flock($handle, LOCK_EX | LOCK_NB);
    if ($free) {
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return ! $free;
}

function latest_status(string $repoUrl, ?string $installed): array
{
    $latest = null;
    $error  = null;
    try {
        $latest = latest_tag($repoUrl);
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }

    return [
        'installed'        => $installed,
        'latest'           => $latest,
        'latest_error'     => $error,
        'update_available' => update_available($latest, $installed),
    ];
}

function tribe_status(): array
{
    return [
        'available' => is_writable(TRIBE_DIR) && (! is_dir(TRIBE_DIR . '/vendor') || is_writable(TRIBE_DIR . '/vendor')),
        'healthy'   => vendor_is_healthy(),
        'previous'  => previous_meta('tribe'),
    ] + latest_status(CORE_REPO_URL, core_installed());
}

function framework_status(): array
{
    return [
        'available' => framework_available(),
        'previous'  => previous_meta('framework'),
    ] + latest_status(FRAMEWORK_REPO_URL, framework_installed()['tag'] ?? null);
}

function status(): array
{
    $ready = is_dir(VERSIONS_DIR) && is_writable(VERSIONS_DIR);

    return [
        'status'      => 'success',
        'ready'       => $ready,
        'busy'        => $ready && is_busy(),
        'upgrade_all' => true,
        'junction'    => junction_status(),
        'custom'      => custom_status(),
        'tribe'       => tribe_status(),
        'framework'   => framework_status(),
    ];
}

$method = begin_request('Sign in to Junction to manage versions.');

if ($method === 'GET') {
    if (isset($_GET['versions'])) {
        respond(installed_versions());
    }
    if (isset($_GET['plugins'])) {
        respond(plugins_status());
    }
    if (isset($_GET['catalog'])) {
        respond(plugin_catalog());
    }
    if (isset($_GET['build'])) {
        respond(build_log(max(0, (int) ($_GET['offset'] ?? 0))));
    }
    respond(status());
}

if ($method !== 'POST') {
    respond(['status' => 'error', 'error_message' => 'Unsupported method.'], 405);
}

ignore_user_abort(true);
set_time_limit(0);

$body   = json_decode((string) file_get_contents('php://input'), true) ?: [];
$action = is_string($body['action'] ?? null) ? $body['action'] : '';

try {
    require_ready();

    $lock = fopen(VERSIONS_DIR . '/.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        respond(['status' => 'error', 'error_message' => 'Another upgrade or revert is already running.'], 409);
    }

    clear_pending('junction');
    clear_pending('tribe');
    clear_pending('framework');
    clear_plugin_work();

    $field = fn(string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';

    $result = match ($action) {
        'upgrade_all'       => upgrade_all(),
        'upgrade_junction'  => refresh_plugins(upgrade_junction()),
        'revert_junction'   => refresh_plugins(revert_junction()),
        'build_junction'    => build_junction(),
        'upgrade_tribe'     => upgrade_tribe(),
        'revert_tribe'      => revert_tribe(),
        'upgrade_framework' => without_plugins(upgrade_framework(...)),
        'revert_framework'  => without_plugins(revert_framework(...)),
        'install_plugin'    => install_plugin($field('url'), $field('source'), $field('name')),
        'update_plugin'     => update_plugin($field('name')),
        'remove_plugin'     => remove_plugin($field('name')),
        'customise_plugin'  => customise_plugin($field('name')),
        'publish_plugin'    => publish_plugin($field('name'), is_array($body['threads'] ?? null) ? $body['threads'] : null),
        'unpublish_plugin'  => unpublish_plugin($field('name')),
        'key_plugin'        => save_plugins_key($field('key')),
        default             => throw new UpgradeError('Unknown action.'),
    };

    flock($lock, LOCK_UN);
    if (str_ends_with($action, '_plugin')) {
        respond($result + plugins_status());
    }
    $data = ['status' => 'success'] + $result + status();
    if ($action !== 'revert_framework' && ($data['restart_required'] ?? false)) {
        $data = apply_framework($data);
    }
    respond($data);
} catch (UpgradeError $e) {
    respond(['status' => 'error', 'error_message' => $e->getMessage(), 'log' => $e->log], 422);
} catch (\Throwable $e) {
    respond(['status' => 'error', 'error_message' => $e->getMessage()], 500);
}