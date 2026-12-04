<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use StefanStifter\SiteAnalytics\AgentRecorder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records requests by bots and AI agents for the Agents tab once the response has been sent. Reads the request and
 * response, never changes them, and never throws. Registered globally by default, so 404s for paths no route answers count.
 */
final class RecordAgentRequest
{
    public function __construct(private readonly AgentRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $this->recorder->recordAfterResponse($request, $response);

        return $response;
    }
}
