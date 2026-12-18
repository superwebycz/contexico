<?php

use AiSuggest\Config\Config;
use AiSuggest\Queue\JobStore;
use AiSuggest\Settings\DocumentAssistant;
use AiSuggest\Settings\FilterAssistant;
use AiSuggest\Settings\LinkingWords;
use AiSuggest\Settings\SettingsEndpoint;
use AiSuggest\Webhook\Receiver;

require dirname(__DIR__).'/vendor/autoload.php';

$started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
$config = Config::fromEnvironment(dirname(__DIR__).'/.env');
$body = (string) file_get_contents('php://input', length: Receiver::LARGEST_BODY + 1);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);

try {
    $settings = new SettingsEndpoint($config);
    $store = JobStore::inDirectory($config->dataDirectory());
    $words = new LinkingWords($config, $store);
    $assistant = new FilterAssistant($config, $store);
    $documents = new DocumentAssistant($config, $store);
    $receiver = new Receiver($store, $config->string('CONTEXICO_WEBHOOK_SECRET'), fn (string $route, array $payload) => $settings->handle($route, $payload), fn (array $payload, int $now) => $words->handle($payload, $now, $started), fn (array $payload, int $now) => $assistant->handle($payload, $now, $started), fn (array $payload, int $now) => $documents->handle($payload, $now, $started));
    $response = $receiver->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'), $headers, $body, time());
} catch (Throwable) {
    $response = ['status' => 503, 'headers' => ['Content-Type' => 'application/json', 'Retry-After' => '30'], 'body' => '{"error":"unavailable"}'];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name.': '.$value);
}
echo $response['body'];
