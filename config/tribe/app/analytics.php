<?php

require __DIR__ . '/_control.php';
require __DIR__ . '/_agent.php';
require __DIR__ . '/_analytics.php';

header('Cache-Control: no-store');
ini_set('display_errors', '0');

if (! is_agent_request()) {
    begin_request('Sign in to Junction to read analytics.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    fail('Send a POST request.', 405);
}

respond(['status' => 'success'] + read_analytics(json_body()));
