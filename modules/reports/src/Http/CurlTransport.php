<?php

namespace Reports\Http;

/**
 * The only way the module sends requests: GET to the Contexico address and nowhere else — any other origin, also
 * a redirect, is refused before any connection. Connect timeout 5 s, whole response at most the given seconds.
 */
final class CurlTransport implements Transport
{
    public const CONNECT_TIMEOUT = 5;

    /**
     * @var list<string>
     */
    private array $origins;

    /**
     * @param  list<string>  $allowedBaseUrls
     */
    public function __construct(array $allowedBaseUrls, private readonly int $timeoutSeconds)
    {
        $this->origins = array_values(array_filter(array_map(self::origin(...), $allowedBaseUrls)));
    }

    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower((string) $parts['host']).':'.$port;
    }

    public function get(string $url, array $headers): HttpResponse
    {
        if (! in_array(self::origin($url), $this->origins, true)) {
            throw new TransportException('blocked_target');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $received = [];
        $handle = curl_init($url);
        curl_setopt($handle, CURLOPT_HTTPGET, true);
        curl_setopt($handle, CURLOPT_HTTPHEADER, $lines);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        curl_setopt($handle, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($curl, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        });

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($errno !== 0 || ! is_string($body)) {
            throw new TransportException($errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connect_failed');
        }

        return new HttpResponse($status, $received, $body);
    }
}
