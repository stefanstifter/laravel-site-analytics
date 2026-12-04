<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use ArrayObject;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Models\AnalyticsEvent;
use StefanStifter\SiteAnalytics\Models\Click;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\TestCase;
use Throwable;

class ReportCacheTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/analytics';

    private const TABLES = ['page_views', 'analytics_events', 'analytics_clicks', 'analytics_agent_requests'];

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

        PageView::factory()->count(3)->create(['uri' => '/', 'source' => 'chatgpt.com', 'utm_source' => 'newsletter', 'country_code' => 'AT']);
        PageView::factory()->create(['device' => 'robot', 'browser' => 'GPTBot']);
        AnalyticsEvent::factory()->count(2)->create(['name' => AnalyticsEvent::SEARCH, 'properties' => ['context' => 'listing', 'term' => 'alps', 'filters' => ['region' => 'europe'], 'results' => 0]]);
        Click::factory()->count(2)->create(['group_name' => 'Hero', 'label' => 'Docs', 'href' => 'https://docs.example/x', 'target_host' => 'docs.example', 'uri' => '/']);
        Click::factory()->create(['group_name' => 'Footer', 'label' => 'Imprint', 'href' => '/imprint', 'target_host' => null, 'uri' => '/']);
        AgentRequest::factory()->count(2)->create(['agent' => 'GPTBot', 'category' => 'ai_training']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pages(): array
    {
        return [
            'overview' => [''],
            'searches' => ['/searches'],
            'clicks' => ['/clicks'],
            'one group' => ['/clicks?group=Hero'],
            'one link' => ['/clicks?link='.'https%3A%2F%2Fdocs.example%2Fx'],
            'agents' => ['/agents'],
            'one agent' => ['/agents?agent=GPTBot'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_report_opened_again_shows_the_same_page_without_querying_its_tables(string $path): void
    {
        $first = $this->get(self::URL.$path)->assertOk()->assertDontSee('data-report-built-at', false);
        $this->travel(2)->minutes();
        $queries = $this->countReportQueries();

        $second = $this->get(self::URL.$path)->assertOk()->assertSee('data-report-built-at="2026-12-04T10:00:00+00:00"', false)->assertSee('Numbers from 10:00.');

        $this->assertLessThanOrEqual(1, $queries());
        $this->assertSame(
            preg_replace('~\s+~', ' ', $first->getContent()),
            preg_replace('~\s+~', ' ', preg_replace('~<p class="sa-built-at".*?</p>~s', '', $second->getContent())),
        );
    }

    public function test_the_numbers_are_built_anew_after_the_cache_time(): void
    {
        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false);
        PageView::factory()->create();

        $this->travel(4)->minutes();
        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false);

        $this->travel(2)->minutes();
        $this->get(self::URL)->assertSee('data-summary-page-views="4"', false)->assertDontSee('data-report-built-at', false);
    }

    public function test_refresh_builds_the_numbers_anew_and_the_period_links_do_not_keep_refreshing(): void
    {
        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false);
        PageView::factory()->create();

        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false)->assertSee('?fresh=1"', false);

        $this->get(self::URL.'?fresh=1')
            ->assertSee('data-summary-page-views="4"', false)
            ->assertDontSee('data-report-built-at', false)
            ->assertSee('?period=7"', false)
            ->assertDontSee('fresh=1&amp;period', false);

        $this->get(self::URL)->assertSee('data-summary-page-views="4"', false);
    }

    public function test_each_period_and_filter_has_its_own_numbers(): void
    {
        $this->get(self::URL.'/clicks?group=Hero')->assertSee('data-summary-clicks="2"', false);
        $this->get(self::URL.'/clicks?group=Footer')->assertSee('data-summary-clicks="1"', false);
        $this->get(self::URL.'/clicks')->assertSee('data-summary-clicks="3"', false);

        PageView::factory()->create(['created_at' => now()->subDays(20)]);
        $this->get(self::URL.'?period=7')->assertSee('data-summary-page-views="3"', false);
        $this->get(self::URL.'?period=30')->assertSee('data-summary-page-views="4"', false);
    }

    public function test_a_report_that_builds_quickly_is_not_kept(): void
    {
        config(['site-analytics.reports.cache_slower_than' => 60_000]);

        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false);
        PageView::factory()->create();

        $this->get(self::URL)->assertSee('data-summary-page-views="4"', false)->assertDontSee('data-report-built-at', false);
    }

    public function test_zero_seconds_switch_the_cache_off(): void
    {
        config(['site-analytics.reports.cache_seconds' => 0]);

        $this->get(self::URL)->assertSee('data-summary-page-views="3"', false);
        PageView::factory()->create();

        $this->get(self::URL)->assertSee('data-summary-page-views="4"', false);
    }

    public function test_with_the_database_cache_a_quick_report_costs_one_cache_read_and_needs_no_lock_table(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database', 'site-analytics.reports.cache_slower_than' => 60_000]);
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): void {
            $reported++;
        });
        $cacheQueries = [];
        DB::listen(function ($query) use (&$cacheQueries): void {
            if (str_contains($query->sql, '"cache')) {
                $cacheQueries[] = strtok($query->sql, ' ');
            }
        });

        $this->get(self::URL)->assertOk()->assertSee('data-summary-page-views="3"', false);

        $this->assertSame(['select'], $cacheQueries);
        $this->assertSame(0, $reported);
    }

    public function test_with_the_database_cache_a_slow_report_is_kept_without_a_lock_table(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database']);

        $this->get(self::URL)->assertOk();
        PageView::factory()->create();

        $this->get(self::URL)->assertOk()->assertSee('data-summary-page-views="3"', false)->assertSee('data-report-built-at', false);
    }

    public function test_a_cache_entry_holding_anything_but_report_data_is_ignored(): void
    {
        $this->get(self::URL)->assertOk();
        $key = array_key_first($this->cachedReports());
        Cache::put($key, ['at' => now()->getTimestamp(), 'data' => serialize(['period' => 30, 'summary' => new ArrayObject(['page_views' => 99])])], 300);

        $this->get(self::URL)->assertOk()->assertSee('data-summary-page-views="3"', false)->assertDontSee('data-report-built-at', false);
    }

    public function test_a_failing_cache_is_reported_and_the_report_still_shown(): void
    {
        $this->app->instance(Repository::class, new class(Cache::store()->getStore()) extends \Illuminate\Cache\Repository
        {
            public function get($key, $default = null): mixed
            {
                throw new RuntimeException('The cache is down.');
            }
        });
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): void {
            $reported++;
        });

        $this->get(self::URL)->assertOk()->assertSee('data-summary-page-views="3"', false);

        $this->assertSame(1, $reported);
    }

    public function test_a_report_that_cannot_be_built_fails_once_and_is_not_taken_for_a_cache_failure(): void
    {
        Schema::drop('page_views');
        $queries = $this->countReportQueries();

        try {
            $this->withoutExceptionHandling()->get(self::URL);
            $this->fail('The report should not have been built.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('page_views', $exception->getMessage());
        }

        $this->assertSame(0, $queries());
        $this->assertSame([], $this->cachedReports());
    }

    /**
     * @return callable(): int The queries on the report tables since the call.
     */
    private function countReportQueries(): callable
    {
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += (int) (preg_match('/'.implode('|', self::TABLES).'/', $query->sql) === 1);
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
        $store = Cache::store()->getStore();
        $entries = (fn (): array => $this->storage)->call($store);

        return array_filter($entries, fn (string $key): bool => str_starts_with($key, 'site-analytics:report:'), ARRAY_FILTER_USE_KEY);
    }
}
