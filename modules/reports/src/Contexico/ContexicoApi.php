<?php

namespace Reports\Contexico;

use Reports\Http\Transport;
use Reports\Http\TransportException;

/**
 * The module's only use of Contexico (scopes catalog:read and stats:read): the document types, the three summary
 * statistics and the module's own settings (CLI "run"). Only the worker and the CLI ask — never "serve" while it
 * answers the core. Every request waits for the Pacer (one a second); 429 waits as long as Retry-After says and asks
 * again, so a job never fails on the limit. An answer that is not JSON (a proxy's page) or has no list in data is an
 * error, never an empty result.
 */
final class ContexicoApi
{
    public const DEFAULT_RETRY_AFTER = 60;

    public const MAX_RETRY_AFTER = 600;

    private int $requests = 0;

    /**
     * @param  (\Closure(bool, string|null): void)|null  $contact  told after every answer (or failure) of Contexico
     */
    public function __construct(private readonly Transport $transport, private readonly string $baseUrl, private readonly string $token, private readonly Pacer $pacer, private readonly ?\Closure $contact = null) {}

    /**
     * Active document types with the fields of their current version.
     *
     * @return array<mixed>
     */
    public function documentTypes(): array
    {
        return $this->list($this->get('/catalog/document-types')['data'] ?? null);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     */
    public function documents(array $query): array
    {
        return $this->list($this->get('/stats/documents', $query)['data'] ?? null);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     */
    public function decisions(array $query): array
    {
        return $this->list($this->get('/stats/decisions', $query)['data'] ?? null);
    }

    /**
     * One page of the documents by the date of a field.
     *
     * @param  array<string, string|int>  $query
     * @return array{data: array<mixed>, next_cursor: string|null, without_date: array<string, int>|null}
     */
    public function datedDocuments(array $query): array
    {
        $answer = $this->get('/stats/dated-documents', $query);
        $next = $answer['next_cursor'] ?? null;
        $meta = is_array($answer['meta'] ?? null) ? $answer['meta'] : [];
        $without = is_array($meta['without_date'] ?? null) ? array_map('intval', array_filter($meta['without_date'], 'is_int')) : null;

        return ['data' => $this->list($answer['data'] ?? null), 'next_cursor' => is_string($next) && $next !== '' ? $next : null, 'without_date' => $without];
    }

    /**
     * The settings the administrator saved for this module (GET /settings), for "bin/reports run".
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $data = $this->get('/settings')['data'] ?? null;
        $values = is_array($data) ? ($data['values'] ?? null) : null;

        return is_array($values) ? $values : [];
    }

    /**
     * Requests sent so far (each repetition after 429 counts).
     */
    public function requests(): int
    {
        return $this->requests;
    }

    /**
     * @return array<mixed>
     *
     * @throws ContexicoException
     */
    private function list(mixed $data): array
    {
        if (! is_array($data) || ! array_is_list($data)) {
            $this->contact(false, 'invalid_answer');

            throw new ContexicoException(200, 'invalid_answer');
        }

        return $data;
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     *
     * @throws ContexicoException
     * @throws Interrupted
     */
    private function get(string $path, array $query = []): array
    {
        $url = rtrim($this->baseUrl, '/').'/api/ext/v1'.$path.($query === [] ? '' : '?'.http_build_query($query));
        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'];

        while (true) {
            $this->pacer->beforeRequest();
            $this->requests++;
            try {
                $response = $this->transport->get($url, $headers);
            } catch (TransportException $e) {
                $this->contact(false, $e->kind);

                throw new ContexicoException(0, $e->kind);
            }
            if ($response->status === 429) {
                $this->contact(true, null);
                $this->pacer->pause(self::retryAfter($response->header('Retry-After')));

                continue;
            }
            $decoded = json_decode($response->body, true);
            if ($response->status >= 300) {
                $error = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
                $code = is_string($error['code'] ?? null) ? $error['code'] : 'contexico_'.$response->status;
                $this->contact($response->status < 500 && $response->status !== 401, $code);

                throw new ContexicoException($response->status, $code, is_array($error['fields'] ?? null) ? array_map('strval', array_keys($error['fields'])) : []);
            }
            if (! is_array($decoded)) {
                $this->contact(false, 'invalid_answer');

                throw new ContexicoException($response->status, 'invalid_answer');
            }
            $this->contact(true, null);

            return $decoded;
        }
    }

    /**
     * Seconds of a Retry-After header (a number or an HTTP date), at least 1, at most MAX_RETRY_AFTER.
     */
    public static function retryAfter(?string $value, ?int $now = null): int
    {
        $value = trim((string) $value);
        if (preg_match('/^\d{1,9}$/', $value) === 1) {
            $seconds = (int) $value;
        } else {
            $at = $value === '' ? false : strtotime($value);
            $seconds = $at === false ? self::DEFAULT_RETRY_AFTER : $at - ($now ?? time());
        }

        return max(1, min(self::MAX_RETRY_AFTER, $seconds));
    }

    private function contact(bool $ok, ?string $error): void
    {
        if ($this->contact !== null) {
            ($this->contact)($ok, $error);
        }
    }
}
