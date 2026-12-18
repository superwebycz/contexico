<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for every response (milestone 10, part F). HTML pages also get a Content-Security-Policy:
 * scripts only from this origin or inline with the per-request nonce; Alpine.js runs in its CSP build, which
 * evaluates attribute expressions without Function(), so 'unsafe-eval' is not allowed. Previews of attachments are
 * blob: URLs.
 * Strict-Transport-Security belongs to the HTTPS proxy, not here (docs/administrace.md).
 */
class SecurityHeaders
{
    public const PERMISSIONS = 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), serial=(), bluetooth=(), magnetometer=(), gyroscope=(), accelerometer=()';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        View::share('cspNonce', $nonce);

        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        if ($headers->get('Referrer-Policy') !== 'no-referrer') {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $headers->set('Permissions-Policy', self::PERMISSIONS);

        if (str_starts_with((string) $headers->get('Content-Type'), 'text/html')) {
            $headers->set('Content-Security-Policy', self::policy($nonce));
        }

        return $response;
    }

    public static function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "frame-src 'self' blob:",
            "connect-src 'self'",
            "font-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }
}
