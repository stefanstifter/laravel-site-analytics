<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use StefanStifter\SiteAnalytics\ClickRecorder;
use StefanStifter\SiteAnalytics\EventRecorder;
use StefanStifter\SiteAnalytics\Models\AnalyticsEvent;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class EventRecorderTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    private const CRAWLER_USER_AGENT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    public function test_it_records_an_event_with_hashed_session_and_device(): void
    {
        $request = $this->request(self::BROWSER_USER_AGENT);

        $event = app(EventRecorder::class)->record($request, AnalyticsEvent::OUTBOUND_CLICK, properties: ['url' => 'https://example.com']);

        $this->assertNotNull($event);
        $this->assertSame(hash('sha256', $request->session()->getId()), $event->session);
        $this->assertSame('phone', $event->device);
        $this->assertSame(['url' => 'https://example.com'], $event->fresh()->properties);
    }

    public function test_it_skips_crawlers(): void
    {
        $this->assertNull(app(EventRecorder::class)->record($this->request(self::CRAWLER_USER_AGENT), AnalyticsEvent::OUTBOUND_CLICK));
    }

    public function test_it_skips_everything_when_disabled(): void
    {
        config()->set('site-analytics.enabled', false);

        $this->assertNull(app(EventRecorder::class)->record($this->request(self::BROWSER_USER_AGENT), AnalyticsEvent::OUTBOUND_CLICK));
    }

    public function test_it_skips_logged_in_users_unless_configured(): void
    {
        $request = $this->request(self::BROWSER_USER_AGENT);
        $request->setUserResolver(fn (): User => new User);

        $this->assertNull(app(EventRecorder::class)->record($request, AnalyticsEvent::OUTBOUND_CLICK));

        config()->set('site-analytics.ignore_authenticated', false);

        $this->assertNotNull(app(EventRecorder::class)->record($request, AnalyticsEvent::OUTBOUND_CLICK));
    }

    public function test_it_skips_ignored_ips_like_page_views_do(): void
    {
        config()->set('site-analytics.ignored_ips', ['127.0.0.1']);

        $this->assertNull(app(EventRecorder::class)->record($this->request(self::BROWSER_USER_AGENT), AnalyticsEvent::OUTBOUND_CLICK));
    }

    public function test_keystrokes_within_the_refine_window_merge_into_one_search(): void
    {
        $recorder = app(EventRecorder::class);
        $request = $this->request(self::BROWSER_USER_AGENT);

        foreach (['tra', 'trans', 'transit', 'trans'] as $term) {
            $recorder->recordSearch($request, 'listing', $term, ['region' => 'alps'], 3);
        }
        $recorder->recordSearch($request, 'listing', 'ultra', [], 0);
        $recorder->recordSearch($request, 'shop', 'ultra', [], 2);

        $this->travel(11)->seconds();
        $recorder->recordSearch($request, 'shop', 'ultra trail', [], 1);

        $this->assertSame(
            [['listing', 'trans'], ['listing', 'ultra'], ['shop', 'ultra'], ['shop', 'ultra trail']],
            AnalyticsEvent::query()->orderBy('id')->get()->map(fn (AnalyticsEvent $event): array => [$event->properties['context'], $event->properties['term']])->all(),
        );
    }

    public function test_finding_the_previous_search_uses_the_visitor_index(): void
    {
        $lookup = null;
        DB::listen(function ($query) use (&$lookup): void {
            if (str_starts_with($query->sql, 'select')) {
                $lookup = $query;
            }
        });

        app(EventRecorder::class)->recordSearch($this->request(self::BROWSER_USER_AGENT), 'listing', 'tra', [], 3);

        $this->assertNotNull($lookup);
        $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$lookup->sql, $lookup->bindings))->pluck('detail')->implode(' ');
        $this->assertStringContainsString('analytics_events_visitor_updated_at_index', $plan);
    }

    public function test_a_failing_write_is_reported_and_never_thrown_into_the_calling_code(): void
    {
        Schema::drop('analytics_events');
        Schema::drop('analytics_clicks');
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (QueryException $exception) use (&$reported): void {
            $reported++;
        });
        $request = $this->request(self::BROWSER_USER_AGENT);

        $this->assertNull(app(EventRecorder::class)->record($request, AnalyticsEvent::OUTBOUND_CLICK));
        $this->assertNull(app(EventRecorder::class)->recordSearch($request, 'listing', 'tra', [], 3));
        $this->assertNull(app(ClickRecorder::class)->record($request, 'Hero CTA'));

        $this->assertSame(3, $reported);
    }

    public function test_filter_values_that_are_not_strings_do_not_break_a_search(): void
    {
        $event = app(EventRecorder::class)->recordSearch($this->request(self::BROWSER_USER_AGENT), 'listing', 'tra', ['year' => 2026, 'month' => null], 3);

        $this->assertSame(['year' => 2026], $event?->properties['filters']);
    }

    public function test_a_prune_lottery_of_zero_out_of_zero_never_prunes_and_never_throws(): void
    {
        config(['site-analytics.prune_lottery' => [0, 0], 'site-analytics.retention_days' => ['search' => 30]]);
        $expired = AnalyticsEvent::factory()->create(['name' => AnalyticsEvent::SEARCH, 'created_at' => now()->subDays(31)]);

        $this->assertNotNull(app(EventRecorder::class)->recordSearch($this->request(self::BROWSER_USER_AGENT), 'listing', 'tra', [], 3));
        $this->app->terminate();

        $this->assertModelExists($expired);
    }

    public function test_expired_events_are_pruned_by_lottery_only_after_the_response(): void
    {
        config(['site-analytics.prune_lottery' => [1, 1], 'site-analytics.retention_days' => ['search' => 30]]);
        $expired = AnalyticsEvent::factory()->create(['name' => AnalyticsEvent::SEARCH, 'created_at' => now()->subDays(31)]);

        app(EventRecorder::class)->recordSearch($this->request(self::BROWSER_USER_AGENT), 'listing', 'tra', [], 3);
        $this->assertModelExists($expired);

        $this->app->terminate();

        $this->assertModelMissing($expired);
        $this->assertSame(1, AnalyticsEvent::query()->count());
    }

    private function request(string $userAgent): Request
    {
        $request = Request::create('/products/x', server: ['HTTP_USER_AGENT' => $userAgent]);
        $request->setLaravelSession(tap(new Store('test', new ArraySessionHandler(10)))->start());

        return $request;
    }
}
