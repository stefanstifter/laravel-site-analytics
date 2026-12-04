<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts the session only for browsers that already have one, so logged-in users are known,
 * while a click by a visitor without a session neither creates one nor sets a cookie.
 */
final class UseExistingSession
{
    public function __construct(private readonly StartSession $startSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookies->get((string) config('session.cookie'));

        return is_string($cookie) && $cookie !== ''
            ? $this->startSession->handle($request, $next)
            : $next($request);
    }
}
