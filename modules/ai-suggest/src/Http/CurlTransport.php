<?php

namespace AiSuggest\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The only way the module sends requests. Every request must go to one of the allowed origins (the model's
 * AI_BASE_URL and the Contexico API); anything else — including a redirect elsewhere — is refused before any
 * connection. Connect timeout 5 s, whole response at most the configured number of seconds; no redirects.
 */
final class CurlTransport implements ClientInterface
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

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (! in_array(self::origin((string) $request->getUri()), $this->origins, true)) {
            throw new TransportException('blocked_target', $request, 'Requests may only go to the configured model and Contexico addresses.');
        }

        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name.': '.implode(', ', $values);
        }
        $responseHeaders = [];
        $method = $request->getMethod() === '' ? 'GET' : $request->getMethod();
        $handle = curl_init((string) $request->getUri());
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        curl_setopt($handle, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($curl, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[trim($name)][] = trim($value);
            }

            return strlen($line);
        });
        $body = (string) $request->getBody();
        if ($method !== 'GET' && $body !== '') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($errno !== 0 || ! is_string($result)) {
            throw new TransportException($errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connect_failed', $request);
        }

        return new Response($status, $responseHeaders, $result);
    }
}
