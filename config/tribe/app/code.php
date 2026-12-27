<?php

require __DIR__ . '/_control.php';

const CODE_SKIP      = ['node_modules', '.git', '.DS_Store'];
const CODE_SKIP_ROOT = ['dist', 'tmp'];
const CODE_MAX_SIZE  = 2 * 1024 * 1024;
const CODE_MAX_IMAGE = 8 * 1024 * 1024;
const CODE_MAX_LIST  = 10000;
const CODE_MAX_FOUND = 500;
const CODE_IMAGES    = [
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'avif' => 'image/avif',
    'bmp'  => 'image/bmp',
    'ico'  => 'image/x-icon',
];

function workspace_root(string $workspace): string
{
    if (preg_match('/^[a-z][a-z0-9-]{1,63}$/', $workspace) !== 1 || $workspace === 'junction') {
        fail('Invalid workspace.', 400);
    }
    $root = realpath(APPLICATIONS_DIR . '/' . $workspace);
    if ($root === false || ! is_dir($root)) {
        fail('applications/' . $workspace . ' does not exist.', 404);
    }
    return $root;
}

function workspace_path(string $root, string $relative): string
{
    $segments = explode('/', $relative);
    if ($relative === '' || preg_match('/[\x00-\x1f\\\\]/', $relative) === 1 || array_intersect($segments, ['', '.', '..', ...CODE_SKIP]) || in_array($segments[0], CODE_SKIP_ROOT, true)) {
        fail('Invalid path: ' . $relative, 400);
    }

    $path     = $root . '/' . $relative;
    $existing = $path;
    while (! file_exists($existing) && ! is_link($existing)) {
        $existing = dirname($existing);
    }
    $real = realpath($existing);
    if ($real === false || ($real !== $root && ! str_starts_with($real, $root . '/'))) {
        fail('This path leads outside the application.', 400);
    }
    return $path;
}

function list_files(string $dir, string $relative = '', array &$files = []): array
{
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || in_array($entry, CODE_SKIP, true) || ($relative === '' && in_array($entry, CODE_SKIP_ROOT, true)) || count($files) >= CODE_MAX_LIST) {
            continue;
        }
        $path  = $dir . '/' . $entry;
        $rel   = ltrim($relative . '/' . $entry, '/');
        $isDir = is_dir($path) && ! is_link($path);
        if (is_link($path) && is_dir($path)) {
            continue;
        }
        $files[] = ['path' => $rel, 'type' => $isDir ? 'dir' : 'file'];
        if ($isDir) {
            list_files($path, $rel, $files);
        }
    }
    return $files;
}

function read_code(string $path): array
{
    if (! is_file($path)) {
        fail('The file no longer exists.', 404);
    }
    $type = CODE_IMAGES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    if (filesize($path) > ($type === null ? CODE_MAX_SIZE : CODE_MAX_IMAGE)) {
        return ['editable' => false];
    }
    $content = file_get_contents($path);
    if ($content === false) {
        fail('The file is not readable. Run docker compose restart setup on the host.');
    }
    if (str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
        return ['editable' => false] + ($type === null ? [] : ['image' => 'data:' . $type . ';base64,' . base64_encode($content)]);
    }
    return ['editable' => true, 'content' => $content, 'hash' => sha1($content)];
}

function search_code(string $root, string $query): array
{
    if ($query === '' || strlen($query) > 200 || preg_match('//u', $query) !== 1) {
        fail('Invalid search.', 400);
    }
    $pattern = '/' . preg_quote($query, '/') . '/iu';
    $results = [];
    $found   = 0;
    foreach (list_files($root) as $file) {
        $path = $root . '/' . $file['path'];
        if ($file['type'] === 'dir' || is_link($path)) {
            continue;
        }
        $matches = [];
        $content = filesize($path) > CODE_MAX_SIZE ? '' : (string) @file_get_contents($path);
        if (! str_contains($content, "\0") && preg_match($pattern, $content) === 1) {
            foreach (preg_split('/\r\n|\r|\n/', $content) as $index => $line) {
                if (preg_match($pattern, $line, $hit, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                preg_match('/.{0,30}$/u', substr($line, 0, $hit[0][1]), $before);
                preg_match('/^.{0,120}/u', substr($line, $hit[0][1]), $after);
                $matches[] = ['line' => $index + 1, 'text' => trim($before[0] . $after[0])];
                if (++$found >= CODE_MAX_FOUND) {
                    break;
                }
            }
        }
        if ($matches || preg_match($pattern, $file['path']) === 1) {
            $results[] = ['path' => $file['path'], 'matches' => $matches];
        }
        if ($found >= CODE_MAX_FOUND || count($results) >= CODE_MAX_FOUND) {
            return ['results' => $results, 'truncated' => true];
        }
    }
    return ['results' => $results, 'truncated' => false];
}

function not_writable(string $relative): never
{
    fail('Could not write ' . $relative . '. Run docker compose restart setup on the host to repair the permissions.');
}

function write_code(string $path, string $relative, string $content): void
{
    if (is_file($path) && is_writable($path)) {
        if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
            not_writable($relative);
        }
        return;
    }

    $mode      = is_file($path) ? fileperms($path) & 0777 : 0664;
    $temporary = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($temporary, $content) !== strlen($content) || ! @chmod($temporary, $mode | 0060) || ! @rename($temporary, $path)) {
        @unlink($temporary);
        not_writable($relative);
    }
}

function delete_code(string $path, string $relative): void
{
    if (is_dir($path) && ! is_link($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                delete_code($path . '/' . $entry, $relative . '/' . $entry);
            }
        }
        $deleted = @rmdir($path);
    } else {
        $deleted = @unlink($path);
    }
    if (! $deleted) {
        not_writable($relative);
    }
}

function make_parent(string $path, string $relative): void
{
    if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0775, true)) {
        not_writable($relative);
    }
}

umask(0002);
$method = begin_request('Sign in to Junction to edit code.');

if ($method === 'GET') {
    $root = workspace_root((string) ($_GET['workspace'] ?? ''));
    if (isset($_GET['path'])) {
        respond(['status' => 'success'] + read_code(workspace_path($root, (string) $_GET['path'])));
    }
    if (isset($_GET['search'])) {
        respond(['status' => 'success'] + search_code($root, (string) $_GET['search']));
    }
    respond(['status' => 'success', 'files' => list_files($root)]);
}

if ($method !== 'POST') {
    fail('Unsupported method.', 405);
}

$body     = json_body();
$root     = workspace_root(body_string($body, 'workspace'));
$relative = body_string($body, 'path');
$path     = workspace_path($root, $relative);
$action   = body_string($body, 'action');
$result   = [];

if ($action === 'save') {
    $content = $body['content'] ?? null;
    if (! is_string($content)) {
        fail('The content is missing.', 400);
    }
    if (is_dir($path)) {
        fail($relative . ' is a folder.');
    }
    $current = is_file($path) ? sha1((string) file_get_contents($path)) : null;
    if (($body['force'] ?? false) !== true && $current !== ($body['hash'] ?? null)) {
        respond(['status' => 'error', 'changed' => true, 'error_message' => $relative . ' changed on the server after you opened it.'], 409);
    }
    make_parent($path, $relative);
    write_code($path, $relative, $content);
    $result = ['hash' => sha1($content)];
} elseif ($action === 'create') {
    if (file_exists($path) || is_link($path)) {
        fail($relative . ' already exists.');
    }
    make_parent($path, $relative);
    if (body_string($body, 'type') === 'dir') {
        @mkdir($path, 0775) || not_writable($relative);
    } else {
        write_code($path, $relative, '');
    }
} elseif ($action === 'rename') {
    $toRelative = body_string($body, 'to');
    $to         = workspace_path($root, $toRelative);
    if (! file_exists($path)) {
        fail($relative . ' no longer exists.', 404);
    }
    if (file_exists($to) || is_link($to)) {
        fail($toRelative . ' already exists.');
    }
    if (str_starts_with($toRelative, $relative . '/')) {
        fail('A folder cannot move into itself.');
    }
    make_parent($to, $toRelative);
    @rename($path, $to) || not_writable($toRelative);
} elseif ($action === 'delete') {
    delete_code($path, $relative);
} else {
    fail('Unknown action.', 400);
}

respond(['status' => 'success', 'files' => list_files($root)] + $result);
