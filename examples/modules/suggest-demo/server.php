<?php

// Run: CONTEXICO_URL=http://127.0.0.1:8000 CONTEXICO_TOKEN=ctx_... CONTEXICO_WEBHOOK_SECRET=whsec_... \
//      SUGGEST_KEYWORD=faktura SUGGEST_TYPE="Faktura přijatá" php -S 127.0.0.1:9202 server.php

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

    return;
}

function contexico(string $method, string $path, ?array $payload = null): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => 'Authorization: Bearer '.getenv('CONTEXICO_TOKEN')."\r\nAccept: application/json\r\nContent-Type: application/json\r\n",
        'content' => $payload === null ? '' : json_encode($payload),
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);
    $response = file_get_contents(rtrim((string) getenv('CONTEXICO_URL'), '/').'/api/ext/v1'.$path, false, $context);

    return json_decode((string) $response, true) ?? [];
}

$event = json_decode($body, true);
$itemId = (int) ($event['data']['inbox_item_id'] ?? 0);

if (($event['type'] ?? '') !== 'inbox.item_text_ready' || $itemId === 0) {
    http_response_code(204);

    return;
}

$text = (string) (contexico('GET', "/inbox/{$itemId}/text")['data']['text'] ?? '');
$keyword = (string) (getenv('SUGGEST_KEYWORD') ?: 'faktura');
$typeName = (string) (getenv('SUGGEST_TYPE') ?: 'Faktura přijatá');

if (mb_stripos($text, $keyword) !== false) {
    foreach (contexico('GET', '/catalog/document-types')['data'] ?? [] as $type) {
        if (($type['name'] ?? null) === $typeName) {
            $result = contexico('PUT', "/inbox/{$itemId}/suggestion", ['document_type_id' => $type['id'], 'fields' => []]);
            error_log('suggest-demo: item '.$itemId.' => '.$typeName.(isset($result['error']) ? ' failed: '.$result['error']['code'] : ''));
            break;
        }
    }
}

http_response_code(204);
