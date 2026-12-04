<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use StefanStifter\SiteAnalytics\GeoIp\CountryDatabase;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Models\AnalyticsEvent;
use StefanStifter\SiteAnalytics\Models\Click;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\Concerns\UsesCountryDatabase;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class CommandsTest extends TestCase
{
    use RefreshDatabase;
    use UsesCountryDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCountryDatabase();
    }

    public function test_prune_deletes_only_events_clicks_and_agent_requests_past_their_retention(): void
    {
        config(['site-analytics.retention_days' => ['search' => 30], 'site-analytics.clicks.retention_days' => 90, 'site-analytics.agents.retention_days' => 180, 'site-analytics.page_views.retention_days' => 400]);
        $expiredPageViews = PageView::factory()->count(3)->create(['created_at' => now()->subDays(401)]);
        $recentPageView = PageView::factory()->create(['created_at' => now()->subDays(399)]);
        $expiredAgentRequest = AgentRequest::factory()->create(['created_at' => now()->subDays(181)]);
        $recentAgentRequest = AgentRequest::factory()->create(['created_at' => now()->subDays(179)]);

        $expired = AnalyticsEvent::factory()->create(['name' => 'search', 'created_at' => now()->subDays(31)]);
        $recent = AnalyticsEvent::factory()->create(['name' => 'search', 'created_at' => now()->subDays(29)]);
        $unlisted = AnalyticsEvent::factory()->create(['name' => 'outbound_click', 'created_at' => now()->subYears(2)]);
        $expiredClicks = Click::factory()->count(2)->create(['created_at' => now()->subDays(91)]);
        $recentClick = Click::factory()->create(['created_at' => now()->subDays(89)]);

        $this->artisan('site-analytics:prune')
            ->expectsOutputToContain('Deleted 1 expired event, 2 expired clicks, 1 expired agent request and 3 expired page views.')
            ->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelExists($recent);
        $this->assertModelExists($unlisted);
        $expiredClicks->each(fn (Click $click) => $this->assertModelMissing($click));
        $this->assertModelExists($recentClick);
        $this->assertModelMissing($expiredAgentRequest);
        $this->assertModelExists($recentAgentRequest);
        $expiredPageViews->each(fn (PageView $pageView) => $this->assertModelMissing($pageView));
        $this->assertModelExists($recentPageView);
    }

    public function test_prune_keeps_clicks_agent_requests_and_page_views_without_a_retention(): void
    {
        config(['site-analytics.clicks.retention_days' => null]);
        $click = Click::factory()->create(['created_at' => now()->subYears(5)]);
        $agentRequest = AgentRequest::factory()->create(['created_at' => now()->subYears(5)]);
        $pageView = PageView::factory()->create(['created_at' => now()->subYears(5)]);

        $this->artisan('site-analytics:prune')
            ->expectsOutputToContain('Deleted 0 expired events, 0 expired clicks, 0 expired agent requests and 0 expired page views.')
            ->assertSuccessful();

        $this->assertModelExists($click);
        $this->assertModelExists($agentRequest);
        $this->assertModelExists($pageView);
    }

    public function test_install_offers_to_download_the_country_database(): void
    {
        $published = config_path('site-analytics.php');
        Http::fake(['download.db-ip.com/*' => Http::response($this->gzippedFixtureDatabase())]);

        try {
            $this->artisan('site-analytics:install')
                ->expectsConfirmation('Run the migrations now?', 'no')
                ->expectsConfirmation('Download the country database now? It is about 8 MB, from DB-IP.', 'yes')
                ->expectsOutputToContain('Installed the country database')
                ->assertSuccessful();

            $this->assertTrue(app(CountryDatabase::class)->exists());
        } finally {
            File::delete($published);
        }
    }

    public function test_install_publishes_the_config_and_lists_the_next_steps(): void
    {
        $published = config_path('site-analytics.php');
        File::delete($published);

        try {
            $this->artisan('site-analytics:install')
                ->expectsConfirmation('Run the migrations now?', 'no')
                ->expectsConfirmation('Download the country database now? It is about 8 MB, from DB-IP.', 'no')
                ->expectsOutputToContain('viewSiteAnalytics')
                ->assertSuccessful();

            $this->assertFileEquals(__DIR__.'/../../config/site-analytics.php', $published);
        } finally {
            File::delete($published);
        }
    }
}
