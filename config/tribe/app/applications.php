<?php

require __DIR__ . '/_control.php';

const UPLOAD_SKIP      = ['node_modules', '.git', '__MACOSX', '.DS_Store'];
const UPLOAD_SKIP_ROOT = ['dist', 'tmp'];

function delete_directory(string $dir): void
{
    if (! is_dir($dir) || is_link($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            delete_directory($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}

function is_skipped(array $segments): bool
{
    return (bool) array_intersect($segments, UPLOAD_SKIP) || in_array($segments[0], UPLOAD_SKIP_ROOT, true);
}

function application_files(string $root, string $relative = ''): array
{
    $files = [];
    foreach (scandir($root . '/' . $relative) ?: [] as $entry) {
        $rel  = $relative === '' ? $entry : $relative . '/' . $entry;
        $path = $root . '/' . $rel;
        if ($entry === '.' || $entry === '..' || is_skipped(explode('/', $rel))) {
            continue;
        }
        if (is_dir($path) && ! is_link($path)) {
            array_push($files, ...application_files($root, $rel));
        } elseif (is_file($path) && str_starts_with((string) realpath($path), $root . '/')) {
            $files[] = $rel;
        }
    }
    return $files;
}

function download_application(string $name): never
{
    if (preg_match('/^[a-z][a-z0-9-]{1,63}$/', $name) !== 1 || $name === 'junction') {
        fail('Invalid application.', 400);
    }
    $root = realpath(APPLICATIONS_DIR . '/' . $name);
    if ($root === false || ! is_dir($root)) {
        fail('applications/' . $name . ' does not exist.', 404);
    }
    $files = application_files($root);
    if (! $files) {
        fail('applications/' . $name . ' has no files.');
    }

    set_time_limit(0);
    $file = tempnam(sys_get_temp_dir(), 'application-');
    $zip  = new \ZipArchive();
    $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    foreach ($files as $relative) {
        if (! is_readable($root . '/' . $relative) || ! $zip->addFile($root . '/' . $relative, $name . '/' . $relative)) {
            $zip->unchangeAll();
            @$zip->close();
            @unlink($file);
            fail($relative . ' is not readable. Run docker compose restart setup on the host.');
        }
    }
    if (! @$zip->close()) {
        @unlink($file);
        fail('Could not create the zip file.');
    }

    $stream = fopen($file, 'rb');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '.zip"');
    header('Content-Length: ' . filesize($file));
    unlink($file);
    fpassthru($stream);
    exit;
}

function common_root(\ZipArchive $zip): string
{
    $root = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_ends_with($name, '/') || array_intersect(explode('/', $name), UPLOAD_SKIP)) {
            continue;
        }
        $top = str_contains($name, '/') ? strstr($name, '/', true) . '/' : '';
        if ($top === '' || ($root !== null && $root !== $top)) {
            return '';
        }
        $root = $top;
    }
    return $root ?? '';
}

function archive_root(\ZipArchive $zip): string
{
    $root = null;
    foreach (['package.json', 'index.html'] as $marker) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (basename($name) !== $marker || array_intersect(explode('/', $name), UPLOAD_SKIP)) {
                continue;
            }
            $dir = substr($name, 0, -strlen($marker));
            if ($root === null || substr_count($dir, '/') < substr_count($root, '/')) {
                $root = $dir;
            }
        }
    }
    if ($root === null) {
        fail('The upload has no package.json or index.html, so it is not an Ember or static application.');
    }
    return $root;
}

function extract_application(string $file, bool $custom): string
{
    if (! is_writable(APPLICATIONS_DIR)) {
        fail('The applications folder is not writable. Run docker compose restart setup on the host.');
    }

    $zip = new \ZipArchive();
    if ($zip->open($file) !== true) {
        fail('Could not open the zip file.');
    }

    $root     = $custom ? common_root($zip) : archive_root($zip);
    $incoming = '.incoming-' . bin2hex(random_bytes(6));
    $target   = APPLICATIONS_DIR . '/' . $incoming;
    mkdir($target, 0775);

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (! str_starts_with($name, $root) || str_ends_with($name, '/')) {
            continue;
        }

        $relative = substr($name, strlen($root));
        $segments = explode('/', $relative);
        if (is_skipped($segments)) {
            continue;
        }

        $path   = $target . '/' . $relative;
        $source = array_intersect($segments, ['', '.', '..']) || str_contains($name, '\\') ? false : $zip->getStream($name);
        if ($source === false || (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0775, true)) || file_put_contents($path, $source) === false) {
            delete_directory($target);
            fail('Could not unpack ' . $name . '.');
        }
        fclose($source);
    }

    $zip->close();
    return $incoming;
}

function move_entries(string $from, string $to): bool
{
    foreach (array_diff(scandir($from), ['.', '..'], UPLOAD_SKIP, UPLOAD_SKIP_ROOT) as $entry) {
        if (! @rename($from . '/' . $entry, $to . '/' . $entry)) {
            return false;
        }
    }
    return true;
}

function replace_custom(string $incoming): void
{
    $custom   = APPLICATIONS_DIR . '/custom';
    $source   = APPLICATIONS_DIR . '/' . $incoming;
    $previous = APPLICATIONS_DIR . '/.incoming-' . bin2hex(random_bytes(6));
    if (count(scandir($source)) === 2) {
        delete_directory($source);
        fail('The upload has no files.');
    }

    mkdir($previous, 0775);
    $replaced = move_entries($custom, $previous);
    if ($replaced && ! move_entries($source, $custom)) {
        move_entries($custom, $source);
        $replaced = false;
    }
    if (! $replaced && ! move_entries($previous, $custom)) {
        fail('Could not replace applications/custom. The previous files are in applications/' . basename($previous) . '.');
    }
    if ($replaced && is_file($previous . '/.env') && ! file_exists($custom . '/.env') && ! @rename($previous . '/.env', $custom . '/.env')) {
        fail('Could not keep applications/custom/.env. The previous files are in applications/' . basename($previous) . '.');
    }
    delete_directory($source);
    delete_directory($previous);
    if (! $replaced) {
        fail('Could not replace applications/custom. Run docker compose restart setup on the host to repair the permissions.');
    }
}

function with_urls(array $data): array
{
    $port  = env_value('SERVE_PORT');
    $serve = env_value('SERVE_URL');
    return $data + [
        'serve_url'    => $serve !== '' ? $serve : ($port !== '' ? 'http://localhost:' . $port : null),
        'serve_domain' => $serve !== '',
    ];
}

umask(0002);
$method = begin_request('Sign in to Junction to manage applications.');

if ($method === 'GET') {
    if (isset($_GET['download'])) {
        download_application((string) $_GET['download']);
    }
    if (isset($_GET['log'])) {
        respond(with_urls(control('applications', ['action' => 'log', 'stream' => (string) $_GET['log'], 'offset' => max(0, (int) ($_GET['offset'] ?? 0))])));
    }
    respond(with_urls(control('applications', ['action' => 'status'])));
}

if ($method !== 'POST') {
    fail('Unsupported method.', 405);
}

set_time_limit(0);

if (isset($_FILES['file'])) {
    if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        fail('The upload failed with PHP error ' . $_FILES['file']['error'] . '.');
    }
    control('applications', ['action' => 'status']);
    if (body_string($_POST, 'target') === 'custom') {
        replace_custom(extract_application($_FILES['file']['tmp_name'], true));
        respond(with_urls(control('applications', ['action' => 'status'])));
    }
    respond(with_urls(control('applications', [
        'action'   => 'adopt',
        'incoming' => extract_application($_FILES['file']['tmp_name'], false),
        'name'     => body_string($_POST, 'name'),
        'target'   => body_string($_POST, 'target'),
        'replace'  => body_string($_POST, 'replace'),
    ])));
}

$body   = json_body();
$action = body_string($body, 'action');
$slot   = ['action' => $action, 'name' => body_string($body, 'name'), 'target' => body_string($body, 'target')];

$request = match ($action) {
    'create'                                      => $slot + ['replace' => body_string($body, 'replace'), 'type' => body_string($body, 'type')],
    'assign'                                      => $slot + ['replace' => body_string($body, 'replace')],
    'serve', 'stop', 'deploy', 'cancel', 'remove' => $slot,
    'php'                                         => $slot + ['enabled' => ($body['enabled'] ?? null) === true],
    default                                       => fail('Unknown action.', 400),
};

respond(with_urls(control('applications', $request)));
