<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use StefanStifter\SiteAnalytics\Models\AnalyticsEvent;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class ReportPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('site-analytics.routes.middleware', ['web']);
        $app['view']->addLocation(__DIR__.'/../Fixtures/views');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new User);
    }

    public function test_guests_are_not_let_in(): void
    {
        $this->app['auth']->forgetGuards();

        $this->get('/dashboard/analytics')->assertForbidden();
    }

    public function test_the_app_decides_who_may_view_the_reports_with_the_gate(): void
    {
        Gate::define('viewSiteAnalytics', fn (User $user): bool => false);

        $this->get('/dashboard/analytics')->assertForbidden();
    }

    public function test_the_overview_shows_bots_by_category_or_how_to_count_them(): void
    {
        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSee('data-panel="bots"', false)
            ->assertSee('Set ignore_robots to false')
            ->assertDontSee('data-summary-bot-page-views', false);

        PageView::factory()->create(['device' => 'robot', 'browser' => 'Claude Code']);
        PageView::factory()->create(['device' => 'desktop']);

        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSee('data-summary-bot-page-views="1"', false)
            ->assertSee('data-summary-bot-share="50"', false)
            ->assertSee('data-bot-category="coding_agent" data-page-views="1"', false)
            ->assertSee('Claude Code · Coding agents');
    }

    public function test_the_overview_shows_visitors_from_ai_assistants(): void
    {
        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSee('No visitors arrived from AI assistants in this period.')
            ->assertDontSee('data-summary-ai-visitors', false);

        PageView::factory()->create(['visitor' => 'a', 'source' => 'perplexity.ai']);

        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSee('data-summary-ai-visitors="1"', false)
            ->assertSee('data-ranked-item="Perplexity"', false)
            ->assertSee('data-badge>AI</span>', false);
    }

    public function test_the_overview_renders_as_a_standalone_page_with_its_own_styles(): void
    {
        PageView::factory()->create(['visitor' => 'a', 'uri' => '/pricing', 'source' => 'example.org', 'country_code' => 'AT']);

        $response = $this->get('/dashboard/analytics?period=7');

        $response->assertOk()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('<title>Analytics · Overview', false)
            ->assertSee('data-site-analytics-styles', false)
            ->assertSee('data-selected-period="7"', false)
            ->assertSee('data-ranked-item="/pricing"', false)
            ->assertSee('href="https://example.org"', false)
            ->assertSee('data-ranked-item="AT"', false)
            ->assertSee('<a href="https://db-ip.com"', false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('<flux:', false);

        $this->assertSame(1, substr_count($response->getContent(), 'data-site-analytics-styles'));
    }

    public function test_app_tabs_sit_between_the_reports_and_system_and_keep_the_selected_period(): void
    {
        Route::get('dashboard/analytics/products', fn (): string => 'products')->name('admin.analytics.products');
        config(['site-analytics.extra_navigation' => [
            ['label' => 'Products', 'route' => 'admin.analytics.products'],
            ['label' => 'Gone', 'route' => 'admin.analytics.gone'],
        ]]);

        $response = $this->get('/dashboard/analytics?period=7')->assertOk();

        preg_match_all('/data-tab="([^"]+)"/', $response->getContent(), $tabs);
        $this->assertSame(['admin.analytics.overview', 'admin.analytics.searches', 'admin.analytics.clicks', 'admin.analytics.agents', 'admin.analytics.products', 'admin.analytics.system'], $tabs[1]);
        $response->assertSee('href="http://localhost/dashboard/analytics/products?period=7"', false);
    }

    public function test_the_countries_panel_points_to_the_system_page_while_the_database_is_missing(): void
    {
        config(['site-analytics.geoip.database' => '/nonexistent/countries.mmdb']);

        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSeeInOrder([
                'data-country-database="missing"',
                'No countries are recorded until the country database is installed.',
                '<a href="http://localhost/dashboard/analytics/system" wire:navigate>Open System',
            ], false);
    }

    public function test_the_searches_page_renders(): void
    {
        AnalyticsEvent::factory()->create([
            'name' => AnalyticsEvent::SEARCH,
            'properties' => ['context' => 'listing', 'term' => 'alps', 'filters' => ['region' => 'europe'], 'results' => 0],
        ]);

        $this->get('/dashboard/analytics/searches')
            ->assertOk()
            ->assertSee('data-term="alps"', false)
            ->assertSee('sa-badge', false)
            ->assertSee('data-filter-value="Europe"', false);
    }

    public function test_the_searches_page_counts_in_the_database_and_loads_no_search_into_memory(): void
    {
        $search = fn (int $number): array => [
            'name' => AnalyticsEvent::SEARCH,
            'visitor' => 'visitor-'.($number % 7),
            'properties' => json_encode(['context' => 'listing', 'term' => 'term '.($number % 5), 'filters' => ['region' => $number % 2 === 0 ? 'europe' : 'alps'], 'results' => $number % 3]),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        AnalyticsEvent::query()->insert(array_map($search, range(1, 1200)));

        $loaded = 0;
        AnalyticsEvent::retrieved(function () use (&$loaded): void {
            $loaded++;
        });
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += (int) str_contains($query->sql, 'analytics_events');
        });

        $data = $this->get('/dashboard/analytics/searches')->assertOk()->original->getData();

        $this->assertSame(0, $loaded);
        $this->assertSame(3, $queries);
        $this->assertSame(['searches' => 1200, 'searchers' => 7, 'without_results' => 400, 'without_results_share' => 33], $data['summary']);
        $this->assertSame(['Alps' => 600, 'Europe' => 600], $data['filterUsage']['region']['values']->pluck('searches', 'label')->all());
        $this->assertSame([['label' => 'Region: Alps', 'searches' => 600], ['label' => 'Region: Europe', 'searches' => 600]], $data['combinations']->all());
    }

    public function test_on_postgresql_the_searches_page_compares_the_result_count_as_a_number(): void
    {
        config(['database.connections.unreachable' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']]);
        $working = config('database.default');
        config(['database.default' => 'unreachable']);

        try {
            $this->withoutExceptionHandling()->get('/dashboard/analytics/searches');
            $this->fail('The query should not have reached a database.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('WHEN ("properties"->>\'results\')::numeric = 0 THEN', $exception->getSql());
        } finally {
            config(['database.default' => $working]);
        }
    }

    public function test_the_reports_are_translated_into_german(): void
    {
        $this->app->setLocale('de');
        PageView::factory()->create(['created_at' => '2026-03-14 12:00:00']);
        $this->travelTo('2026-03-20');

        $this->get('/dashboard/analytics?period=7')
            ->assertOk()
            ->assertSee('Übersicht')
            ->assertSee('Letzte 30 Tage')
            ->assertSee('Seitenaufrufe')
            ->assertSee('14. Mär 2026');
    }

    public function test_the_reports_render_inside_the_configured_app_layout(): void
    {
        config(['site-analytics.layout' => 'layouts.app', 'site-analytics.dark_mode' => 'class']);

        $this->get('/dashboard/analytics')
            ->assertOk()
            ->assertSee('<body data-app-layout>', false)
            ->assertSee('<title>Analytics · Overview</title>', false)
            ->assertSee('data-sa-dark-mode="class"', false)
            ->assertDontSee('<!DOCTYPE html>', false);
    }
}
