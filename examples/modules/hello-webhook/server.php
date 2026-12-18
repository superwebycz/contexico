<?php

// Run: CONTEXICO_WEBHOOK_SECRET=whsec_... php -S 127.0.0.1:9201 server.php

$secret = (string) getenv('CONTEXICO_WEBHOOK_SECRET');
$body = (string) file_get_contents('php://input');
$header = (string) ($_SERVER['HTTP_X_CONTEXICO_SIGNATURE'] ?? '');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/hook') {
    http_response_code(404);

    return;
}

if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1
    || abs(time() - (int) $m[1]) > 300
    || ! hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2])) {
    http_response_code(401);
    error_log('hello-webhook: invalid signature');

    return;
}

$event = json_decode($body, true);
error_log(sprintf('hello-webhook: %s %s %s', $event['id'] ?? '?', $event['type'] ?? '?', json_encode($event['data'] ?? [])));
http_response_code(204);
