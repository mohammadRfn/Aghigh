<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /auth/email/verify/{id}/{hash}: when `identity.verify_redirect` is on AND the caller is a browser navigation
 * (Accept contains text/html), answer with a redirect to {frontend_url}/verify-email?status=success|invalid instead of
 * the JSON body. JSON clients (Accept: application/json, curl, tests) and every other status (429, 5xx) are unchanged.
 * Runs before `signed`, so a bad or expired signature also lands on the frontend page.
 */
final class RedirectVerifyToFrontend
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('identity.verify_redirect') || ! str_contains((string) $request->headers->get('Accept', ''), 'text/html')) {
            return $next($request);
        }

        try {
            $response = $next($request);
        } catch (InvalidSignatureException) {
            return $this->redirect('invalid');
        }

        return match ($response->getStatusCode()) {
            200 => $this->redirect('success'),
            403 => $this->redirect('invalid'),
            default => $response,
        };
    }

    private function redirect(string $status): Response
    {
        $base = rtrim((string) config('identity.frontend_url'), '/');

        return redirect()->away($base.'/verify-email?status='.$status)->header('Cache-Control', 'no-store');
    }
}
