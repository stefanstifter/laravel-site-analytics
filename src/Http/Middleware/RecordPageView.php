<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Http\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Stifter\SiteAnalytics\Detection\UserAgent;
use Stifter\SiteAnalytics\GeoIp\CountryDatabase;
use Stifter\SiteAnalytics\GeoIp\CountryDatabaseUpdater;
use Stifter\SiteAnalytics\Models\PageView;
use Stifter\SiteAnalytics\Session\SessionHash;
use Stifter\SiteAnalytics\Support\Host;
use Stifter\SiteAnalytics\Support\PruneLottery;
use Stifter\SiteAnalytics\Visitor\VisitorIdentifier;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records a page view for GET requests answered with a successful HTML page. The response is returned untouched;
 * the row is written once it has been sent, and a failing write is reported, never thrown.
 */
final class RecordPageView
{
    private const UTM_PARAMETERS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    private const MAX_LENGTH = 255;

    public function __construct(
        private readonly VisitorIdentifier $visitorIdentifier,
        private readonly CountryDatabase $countries,
        private readonly CountryDatabaseUpdater $countryUpdater,
        private readonly Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (config('site-analytics.enabled') && $request->isMethod('GET') && $this->isPage($request, $response)) {
            $recorded = false;

            $this->app->terminating(function () use ($request, &$recorded): void {
                if ($recorded) {
                    return;
                }

                $recorded = true;
                $this->recordAfterResponse($request);
            });
        }

        return $response;
    }

    /**
     * Decide and write once the response has been sent, so tracking adds no queries to the page and cannot break it.
     */
    private function recordAfterResponse(Request $request): void
    {
        try {
            $agent = UserAgent::fromRequest($request);

            if (! $this->shouldRecord($request, $agent)) {
                return;
            }

            $this->record($request, $agent);
            PruneLottery::draw(fn (): int => PageView::pruneExpired());
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        $this->countryUpdater->updateIfDue();
    }

    /**
     * Redirects, errors, downloads, feeds, JSON and browser prefetches are not page views.
     */
    private function isPage(Request $request, Response $response): bool
    {
        $contentType = (string) $response->headers->get('Content-Type');

        return $response->isSuccessful()
            && ($contentType === '' || str_contains(strtolower($contentType), 'text/html'))
            && ! str_contains(strtolower($request->headers->get('Sec-Purpose', $request->headers->get('Purpose', ''))), 'prefetch');
    }

    private function shouldRecord(Request $request, UserAgent $agent): bool
    {
        return ! in_array($request->ip(), config('site-analytics.ignored_ips', []), true)
            && ! $this->isExcluded($request)
            && ! (config('site-analytics.ignore_robots') && $agent->isRobot())
            && ! (config('site-analytics.ignore_authenticated') && $request->user() !== null);
    }

    private function isExcluded(Request $request): bool
    {
        foreach (config('site-analytics.exclude', []) as $pattern) {
            $pattern = $pattern === '/' ? $pattern : trim($pattern, '/');

            if ($request->fullUrlIs($pattern) || $request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function record(Request $request, UserAgent $agent): void
    {
        PageView::query()->create([
            'uri' => mb_substr(str_replace($request->root(), '', $request->url()) ?: '/', 0, self::MAX_LENGTH),
            'session' => SessionHash::fromRequest($request),
            'visitor' => $this->visitorIdentifier->identify($request),
            'source' => $this->source($request),
            'country_code' => $this->countries->country($request->ip()),
            'browser' => mb_substr($agent->agent()->name ?? $agent->browser(), 0, self::MAX_LENGTH),
            'device' => $agent->device(),
            'host' => $request->getHost(),
            ...$this->utmParameters($request),
        ]);
    }

    /**
     * The referring site's host without "www.", or null when the visitor came from this site. Referrers that are not web URLs, such as android-app://…, are kept as sent.
     */
    private function source(Request $request): ?string
    {
        $referrer = (string) $request->headers->get('referer');

        if ($referrer === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $referrer) !== 1) {
            return mb_substr($referrer, 0, self::MAX_LENGTH);
        }

        $source = Host::normalize(parse_url($referrer, PHP_URL_HOST));

        return $source === null || Host::isOwn($source, $request) ? null : $source;
    }

    /**
     * @return array<string, string|null>
     */
    private function utmParameters(Request $request): array
    {
        return collect(self::UTM_PARAMETERS)
            ->mapWithKeys(function (string $parameter) use ($request): array {
                $value = $request->query($parameter);

                return [$parameter => is_string($value) && $value !== '' ? mb_substr($value, 0, self::MAX_LENGTH) : null];
            })
            ->all();
    }
}
