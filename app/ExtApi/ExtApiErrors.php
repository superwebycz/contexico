<?php

namespace App\ExtApi;

use App\Storage\StorageUnavailableException;
use App\Storage\StoredFileMissing;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One error shape for the whole external API: {"error": {"code", "message"}} (+ "fields" for 422).
 * Never internal messages, paths or stack traces.
 */
final class ExtApiErrors
{
    private const CODES = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict', 422 => 'validation_failed', 429 => 'too_many_requests'];

    public static function render(Throwable $e): JsonResponse
    {
        if ($e instanceof ExtApiException) {
            return self::response($e->status, $e->errorCode, $e->getMessage());
        }

        if ($e instanceof StoredFileMissing) {
            return self::response(410, StoredFileMissing::CODE, 'The stored file is missing.');
        }

        if ($e instanceof StorageUnavailableException) {
            return self::response(503, 'storage_unavailable', 'File storage is unavailable.');
        }

        if ($e instanceof ValidationException) {
            return self::response(422, 'validation_failed', 'The given data was invalid.', ['fields' => $e->errors()]);
        }

        if ($e instanceof AuthenticationException) {
            return self::response(401, 'unauthenticated', 'A valid client token is required.');
        }

        if ($e instanceof ModelNotFoundException) {
            return self::response(404, 'not_found', 'Not found.');
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = self::CODES[$status] ?? 'error';
            $response = self::response($status, $code, ucfirst(str_replace('_', ' ', $code)).'.');

            return $response->withHeaders(array_intersect_key($e->getHeaders(), array_flip(['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Allow'])));
        }

        return self::response(500, 'server_error', 'Server error.');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function response(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message, ...$extra]], $status);
    }
}
