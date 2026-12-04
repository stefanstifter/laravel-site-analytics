<?php

namespace Stifter\SiteAnalytics\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stifter\SiteAnalytics\Models\AgentRequest;
use Stifter\SiteAnalytics\Models\AnalyticsEvent;
use Stifter\SiteAnalytics\Models\Click;
use Stifter\SiteAnalytics\Models\PageView;
use Stifter\SiteAnalytics\Tests\TestCase;
use Throwable;

class WarmReportsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/analytics';

    private const PAGES = ['', '/searches', '/clicks', '/agents'];

    private int $reported = 0;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('site-analytics.routes.middleware', ['web']);
        $app['config']->set('site-analytics.reports', ['cache_seconds' => 300, 'cache_slower_than' => 0]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 10:00:00');
        $this->actingAs(new User);
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception): void {
            $this->reported++;
        });

        PageView::factory()->count(3)->create(['uri' => '/']);
        AnalyticsEvent::factory()->create(['name' => AnalyticsEvent::SEARCH, 'properties' => ['context' => 'listing', 'term' => 'alps', 'filters' => [], 'results' => 1]]);
        Click::factory()->count(2)->create(['uri' => '/']);
        AgentRequest::factory()->count(2)->create();
    }

    public function test_it_builds_every_report_for_every_period_so_opening_one_runs_no_report_query(): void
    {
        $this->artisan('site-analytics:warm-reports')->assertSuccessful();
        PageView::factory()->create();
        $queries = $this->countReportQueries();

        foreach (self::PAGES as $page) {
            foreach ([7, 30, 365] as $period) {
                $this->get(self::URL.$page.'?period='.$period)->assertOk()->assertSee('data-report-built-at="2026-12-04T10:00:00+00:00"', false);
            }
        }

        // Only the Clicks page asks, once per load, whether any click exists at all.
        $this->assertSame(3, $queries());
        $this->assertSame(0, $this->reported);
    }

    public function test_the_built_reports_outlive_the_cache_time_until_the_next_scheduled_run_has_replaced_them(): void
    {
        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->travel(301)->seconds();
        $this->get(self::URL)->assertSee('data-report-built-at', false);

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();
        $this->get(self::URL)->assertSee('data-report-built-at="2026-12-04T10:05:01+00:00"', false);

        $this->travel(421)->seconds();
        $this->get(self::URL)->assertDontSee('data-report-built-at', false);
    }

    public function test_reports_that_build_quickly_are_not_cached(): void
    {
        config(['site-analytics.reports.cache_slower_than' => 60_000]);

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->assertSame([], $this->cachedReports());
    }

    public function test_it_does_nothing_while_another_run_holds_the_lock(): void
    {
        $lock = Cache::lock('site-analytics:warm-reports', 60);
        $this->assertTrue($lock->get());
        $queries = $this->countReportQueries();

        $this->artisan('site-analytics:warm-reports')->expectsOutputToContain('Another run')->assertSuccessful();

        $this->assertSame(0, $queries());
        $this->assertSame([], $this->cachedReports());

        $lock->release();
        $this->artisan('site-analytics:warm-reports')->assertSuccessful();
        $this->artisan('site-analytics:warm-reports')->assertSuccessful();
        $this->assertCount(12, $this->cachedReports());
    }

    public function test_it_runs_with_the_database_cache_even_without_its_lock_table(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database']);

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->assertSame(12, DB::table('cache')->where('key', 'like', '%site-analytics:report:%')->count());
        $this->get(self::URL)->assertOk()->assertSee('data-report-built-at', false);
    }

    public function test_it_does_nothing_when_the_report_cache_is_switched_off(): void
    {
        config(['site-analytics.reports.cache_seconds' => 0]);
        $queries = $this->countReportQueries();

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->assertSame(0, $queries());
    }

    public function test_reports_whose_tables_are_missing_or_that_are_switched_off_are_skipped_quietly(): void
    {
        Schema::drop('analytics_agent_requests');
        config(['site-analytics.clicks.enabled' => false]);

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->assertCount(6, $this->cachedReports());
        $this->assertSame(0, $this->reported);
    }

    public function test_without_any_table_it_succeeds_and_reports_nothing(): void
    {
        foreach (['page_views', 'analytics_events', 'analytics_clicks', 'analytics_agent_requests'] as $table) {
            Schema::drop($table);
        }

        $this->artisan('site-analytics:warm-reports')->assertSuccessful();

        $this->assertSame([], $this->cachedReports());
        $this->assertSame(0, $this->reported);
    }

    public function test_a_report_that_fails_is_reported_and_the_others_are_still_built(): void
    {
        Schema::table('analytics_agent_requests', fn ($table) => $table->dropColumn('format'));
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (QueryException $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $this->artisan('site-analytics:warm-reports')->assertFailed();

        $this->assertCount(3, $reported);
        $this->assertCount(9, $this->cachedReports());
        $this->assertFalse(Cache::lock('site-analytics:warm-reports', 1)->get() === false);
    }

    public function test_it_builds_the_reports_in_the_languages_asked_for(): void
    {
        $this->artisan('site-analytics:warm-reports', ['--locale' => ['de']])->assertSuccessful();
        $this->assertSame('en', $this->app->getLocale());

        $this->get(self::URL)->assertDontSee('data-report-built-at', false);

        $this->app->setLocale('de');
        Cache::flush();
        $this->artisan('site-analytics:warm-reports', ['--locale' => ['de', 'en']])->assertSuccessful();
        $this->app->setLocale('de');
        $this->get(self::URL)->assertSee('data-report-built-at', false)->assertSee('Zahlen von 10:00.');
    }

    /**
     * @return callable(): int The queries on the report tables since the call.
     */
    private function countReportQueries(): callable
    {
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += (int) (preg_match('/page_views|analytics_events|analytics_clicks|analytics_agent_requests/', $query->sql) === 1 && ! str_contains($query->sql, 'sqlite_master'));
        });

        return function () use (&$queries): int {
            return $queries;
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cachedReports(): array
    {
        $entries = (fn (): array => $this->storage)->call(Cache::store()->getStore());

        return array_filter($entries, fn (string $key): bool => str_starts_with($key, 'site-analytics:report:'), ARRAY_FILTER_USE_KEY);
    }
}
