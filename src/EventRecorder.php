<?php

namespace StefanStifter\SiteAnalytics;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use StefanStifter\SiteAnalytics\Detection\UserAgent;
use StefanStifter\SiteAnalytics\Models\AnalyticsEvent;
use StefanStifter\SiteAnalytics\Models\Click;
use StefanStifter\SiteAnalytics\Session\SessionHash;
use StefanStifter\SiteAnalytics\Support\PruneLottery;
use StefanStifter\SiteAnalytics\Visitor\VisitorIdentifier;
use Throwable;

/**
 * Records analytics events for real visitors, skipping crawlers and (by default) logged-in users.
 * Recording never throws into the calling code: a failure is reported and the call returns null.
 */
class EventRecorder
{
    public function __construct(
        private readonly VisitorIdentifier $visitorIdentifier,
        private readonly Container $container,
    ) {}

    /**
     * Record an event for the current request, e.g. SiteAnalytics::event('outbound_click', $product, ['url' => $url]).
     * Outside an HTTP request (console command, queue job) nothing is recorded, here and in search() and click().
     *
     * @param  array<string, mixed>  $properties
     */
    public function event(string $name, ?Model $subject = null, array $properties = []): ?AnalyticsEvent
    {
        $request = $this->currentRequest();

        return $request === null ? null : $this->record($request, $name, $subject, $properties);
    }

    /**
     * Record a search for the current request. See recordSearch().
     *
     * @param  array<string, string>  $filters
     */
    public function search(string $context, string $term, array $filters = [], int $results = 0): ?AnalyticsEvent
    {
        $request = $this->currentRequest();

        return $request === null ? null : $this->recordSearch($request, $context, $term, $filters, $results);
    }

    /**
     * Record a click for the current request, e.g. SiteAnalytics::click('Demo app', 'Sidebar', $url), for links the browser script cannot see, such as redirects.
     */
    public function click(string $label, ?string $group = null, ?string $href = null): ?Click
    {
        $request = $this->currentRequest();

        return $request === null ? null : $this->container->make(ClickRecorder::class)->record($request, $label, $group, $href);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(Request $request, string $name, ?Model $subject = null, array $properties = []): ?AnalyticsEvent
    {
        try {
            return $this->store($request, $name, $subject, $properties);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function store(Request $request, string $name, ?Model $subject, array $properties): ?AnalyticsEvent
    {
        $agent = UserAgent::fromRequest($request);

        if (! $this->shouldTrack($request, $agent)) {
            return null;
        }

        $event = new AnalyticsEvent([
            'name' => $name,
            'visitor' => $this->visitorIdentifier->identify($request),
            'session' => SessionHash::fromRequest($request),
            'device' => $agent->device(),
            'properties' => $properties === [] ? null : $properties,
        ]);

        $event->subject()->associate($subject);
        $event->save();

        PruneLottery::draw(fn (): int => $this->pruneExpiredEvents());

        return $event;
    }

    /**
     * Record a search with its filters and result count. Consecutive keystrokes of one visitor are merged into a single search.
     *
     * @param  string  $context  Which search UI this came from, e.g. "product-listing".
     * @param  array<string, string>  $filters  Active filters, keyed by filter name; empty values are dropped.
     */
    public function recordSearch(Request $request, string $context, string $term, array $filters, int $results): ?AnalyticsEvent
    {
        try {
            return $this->storeSearch($request, $context, $term, $filters, $results);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function storeSearch(Request $request, string $context, string $term, array $filters, int $results): ?AnalyticsEvent
    {
        if (! $this->shouldTrack($request)) {
            return null;
        }

        $properties = [
            'context' => $context,
            'term' => trim($term),
            'filters' => collect($filters)->filter(fn (mixed $value): bool => filled($value))->sortKeys()->all(),
            'results' => $results,
        ];

        $previous = $this->refinableSearch($request, $properties);

        if ($previous !== null) {
            $previous->properties = $properties;
            $previous->updated_at = CarbonImmutable::now();
            $previous->save();

            return $previous;
        }

        return $this->store($request, AnalyticsEvent::SEARCH, null, $properties);
    }

    /**
     * Delete events older than their configured retention.
     */
    public function pruneExpiredEvents(): int
    {
        $deleted = 0;

        foreach (config('site-analytics.retention_days', []) as $name => $days) {
            $deleted += AnalyticsEvent::query()
                ->where('name', $name)
                ->where('created_at', '<', CarbonImmutable::now()->subDays((int) $days))
                ->delete();
        }

        return $deleted;
    }

    /**
     * The visitor's previous search, if this one only continues it: typed further, corrected with backspace, or with filters adjusted in quick succession. Clearing the term starts a new search.
     *
     * @param  array{context: string, term: string, filters: array<string, string>, results: int}  $properties
     */
    private function refinableSearch(Request $request, array $properties): ?AnalyticsEvent
    {
        $previous = AnalyticsEvent::query()
            ->where('name', AnalyticsEvent::SEARCH)
            ->where('visitor', $this->visitorIdentifier->identify($request))
            ->where('updated_at', '>=', CarbonImmutable::now()->subSeconds((int) config('site-analytics.search_refine_seconds', 10)))
            ->latest('updated_at')
            ->latest('id')
            ->first();

        if ($previous === null || ($previous->properties['context'] ?? null) !== $properties['context']) {
            return null;
        }

        $previousTerm = Str::lower((string) ($previous->properties['term'] ?? ''));
        $term = Str::lower($properties['term']);

        if ($term === '' && $previousTerm !== '') {
            return null;
        }

        return str_starts_with($term, $previousTerm) || str_starts_with($previousTerm, $term) ? $previous : null;
    }

    /**
     * The request being handled, or null in a console command or queue job: there is no visitor to record there,
     * only Laravel's placeholder request.
     */
    private function currentRequest(): ?Request
    {
        if ($this->container instanceof Application && $this->container->runningInConsole() && ! $this->container->runningUnitTests()) {
            return null;
        }

        return $this->container->make('request');
    }

    /**
     * Whether anything is recorded for this request: tracking is on, and it is not from a bot, an ignored IP or (by default) a logged-in user.
     */
    public function shouldTrack(Request $request, ?UserAgent $agent = null): bool
    {
        if (! config('site-analytics.enabled')) {
            return false;
        }

        if (config('site-analytics.ignore_authenticated') && $request->user() !== null) {
            return false;
        }

        if (in_array($request->ip(), config('site-analytics.ignored_ips', []), true)) {
            return false;
        }

        return ! ($agent ?? UserAgent::fromRequest($request))->isRobot();
    }
}
