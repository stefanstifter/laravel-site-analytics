<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What page views and agent page fetches have in common: which requests are for a page somebody looks at.
 */
final class Page
{
    /**
     * Headers browsers and libraries mark speculative loads with: Chrome and Firefox (Sec-Purpose), Turbo (X-Sec-Purpose),
     * older Chrome (Purpose), Safari (X-Purpose: preview) and older Firefox (X-Moz).
     */
    private const PREFETCH_HEADERS = ['Sec-Purpose', 'X-Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'];

    /**
     * Whether the page is loaded ahead of time, before anybody asked for it: a prefetch, prerender or preview.
     */
    public static function isPrefetch(Request $request): bool
    {
        foreach (self::PREFETCH_HEADERS as $header) {
            if (preg_match('/prefetch|prerender|preview/i', (string) $request->headers->get($header)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the response is a file to save, not a page. Laravel labels streamed downloads without a content type as HTML.
     */
    public static function isDownload(Response $response): bool
    {
        return str_starts_with(strtolower(trim((string) $response->headers->get('Content-Disposition'))), 'attachment');
    }
}
