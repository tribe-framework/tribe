<?php

const APP_DIR = '/var/www/html';

if (! is_file(APP_DIR . '/vendor/autoload.php')) {
    fwrite(STDERR, "Waiting for Composer to install tribe/core.\n");
    exit(1);
}

require APP_DIR . '/_init.php';

if (! class_exists(\Tribe\SearchIndexer::class)) {
    fwrite(STDERR, "The installed tribe/core has no search indexer. Update tribe/core from Junction, then this container starts indexing.\n");
    sleep(55);
    exit(1);
}

try {
    (new \Tribe\SearchIndexer)->run();
} catch (\Throwable $e) {
    fwrite(STDERR, '[Search] ' . $e->getMessage() . "\n");
    exit(1);
}
