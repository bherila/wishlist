<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Brevo inbound webhook's only credential. Brevo signs nothing and its webhooks are
 * account-wide, so the request must carry MAIL_INBOUND_BREVO_TOKEN, as
 * `Authorization: Bearer <token>` (preferred: a header Brevo is configured to send stays
 * out of URLs and access logs) or as `?token=<token>`, compared in constant time.
 *
 * Runs before the body is validated or walked: 404 while no token is configured (the
 * endpoint does not exist), 401 for a missing or wrong token, 413 for a body over
 * MAIL_INBOUND_BREVO_MAX_REQUEST_BYTES. Brevo discards a webhook on any of these.
 * Laravel decodes a JSON body once when it captures the request, within the web server's
 * and PHP's own size limits; the global string normalization that would walk it again
 * is skipped for this path (bootstrap/app.php).
 */
final class VerifyBrevoInboundToken
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('inbound-mail.brevo.token');
        if (! is_string($expected) || trim($expected) === '') {
            abort(404);
        }

        $provided = $request->bearerToken() ?? $request->query('token');
        if (! is_string($provided) || $provided === '' || ! hash_equals(trim($expected), $provided)) {
            abort(401);
        }

        $limit = max(1024, (int) config('inbound-mail.brevo.max_request_bytes', 12 * 1024 * 1024));
        $declared = $request->headers->get('Content-Length');
        if ((is_numeric($declared) && (int) $declared > $limit) || strlen((string) $request->getContent()) > $limit) {
            abort(413);
        }

        return $next($request);
    }
}
