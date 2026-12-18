<?php

use Reports\Config\Config;
use Reports\Settings\SettingsEndpoint;
use Reports\Settings\SystemZone;
use Reports\Store\Store;
use Reports\Webhook\Receiver;
use Reports\Webhook\ReportsEndpoint;

require dirname(__DIR__).'/vendor/autoload.php';

$config = Config::fromEnvironment(dirname(__DIR__).'/.env');
$body = (string) file_get_contents('php://input', length: Receiver::MAX_BODY + 1);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);

try {
    $store = Store::inDirectory($config->dataDirectory(), 1500);
    $zone = SystemZone::fromSystem();
    $reports = new ReportsEndpoint($store, $zone);
    $settings = new SettingsEndpoint($store, $zone);
    $receiver = new Receiver($config->string('CONTEXICO_WEBHOOK_SECRET'), fn (string $route, array $payload, int $now): array => match ($route) {
        '/reports' => $reports->offered($payload),
        '/reports/result' => $reports->result($payload, $now),
        default => $settings->handle($route, $payload, $now),
    });
    $response = $receiver->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'), $headers, $body, time());
} catch (Throwable) {
    $response = ['status' => 503, 'headers' => ['Content-Type' => 'application/json', 'Retry-After' => '5'], 'body' => '{"error":"unavailable"}'];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name.': '.$value);
}
echo $response['body'];
