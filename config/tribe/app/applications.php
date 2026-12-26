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

function archive_root(\ZipArchive $zip): string
{
    $root = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (basename($name) !== 'package.json' || array_intersect(explode('/', $name), UPLOAD_SKIP)) {
            continue;
        }
        $dir = substr($name, 0, -strlen('package.json'));
        if ($root === null || substr_count($dir, '/') < substr_count($root, '/')) {
            $root = $dir;
        }
    }
    if ($root === null) {
        fail('The upload has no package.json, so it is not an Ember application.');
    }
    return $root;
}

function extract_application(string $file): string
{
    if (! is_writable(APPLICATIONS_DIR)) {
        fail('The applications folder is not writable. Run docker compose restart setup on the host.');
    }

    $zip = new \ZipArchive();
    if ($zip->open($file) !== true) {
        fail('Could not open the zip file.');
    }

    $root     = archive_root($zip);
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
        if (array_intersect($segments, UPLOAD_SKIP) || in_array($segments[0], UPLOAD_SKIP_ROOT, true)) {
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
    respond(with_urls(control('applications', [
        'action'   => 'adopt',
        'incoming' => extract_application($_FILES['file']['tmp_name']),
        'name'     => body_string($_POST, 'name'),
        'target'   => body_string($_POST, 'target'),
        'replace'  => body_string($_POST, 'replace'),
    ])));
}

$body   = json_body();
$action = body_string($body, 'action');
$slot   = ['action' => $action, 'name' => body_string($body, 'name'), 'target' => body_string($body, 'target')];

$request = match ($action) {
    'create', 'assign'                            => $slot + ['replace' => body_string($body, 'replace')],
    'serve', 'stop', 'deploy', 'cancel', 'remove' => $slot,
    'php'                                         => $slot + ['enabled' => ($body['enabled'] ?? null) === true],
    default                                       => fail('Unknown action.', 400),
};

respond(with_urls(control('applications', $request)));
