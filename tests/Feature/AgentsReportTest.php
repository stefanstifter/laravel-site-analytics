<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class AgentsReportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/analytics/agents';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('site-analytics.routes.middleware', ['web']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new User);
    }

    public function test_it_counts_requests_by_resource_agent_category_and_status(): void
    {
        AgentRequest::factory()->count(2)->create(['visitor' => 'a']);
        AgentRequest::factory()->create(['visitor' => 'b', 'kind' => 'llms', 'uri' => '/llms.txt', 'status' => 404, 'format' => 'html']);
        AgentRequest::factory()->create(['visitor' => 'c', 'kind' => 'markdown', 'uri' => '/about', 'format' => 'markdown', 'via' => 'accept']);
        AgentRequest::factory()->create(['visitor' => 'c', 'kind' => 'markdown', 'uri' => '/pricing', 'format' => 'html', 'via' => 'accept']);
        AgentRequest::factory()->create(['visitor' => 'd', 'kind' => 'page', 'uri' => '/pricing', 'format' => 'html', 'agent' => 'GPTBot', 'category' => 'ai_training', 'operator' => 'OpenAI']);
        AgentRequest::factory()->create(['visitor' => 'e', 'kind' => 'mcp_card', 'uri' => '/.well-known/mcp/server-card.json', 'status' => 404, 'format' => 'html', 'agent' => 'python-httpx/0.27.0', 'category' => 'other_bot', 'operator' => null]);
        AgentRequest::factory()->unidentified()->create(['visitor' => 'f', 'kind' => 'robots', 'uri' => '/robots.txt', 'format' => 'text']);
        AgentRequest::factory()->create(['created_at' => now()->subDays(40)]);

        $data = $this->get(self::URL)->assertOk()->viewData('summary');

        $this->assertSame(['requests' => 8, 'clients' => 6, 'markdown_served' => 3, 'markdown_not_served' => 1, 'llms' => 3, 'missing' => 2], $data);

        $response = $this->get(self::URL);
        $this->assertSame(
            ['llms' => '2 × 200 · 1 × 404', 'markdown' => '2 × 200', 'mcp_card' => '1 × 404', 'page' => '1 × 200', 'robots' => '1 × 200'],
            $response->viewData('resources')->pluck('statuses', 'key')->sortKeys()->all(),
        );
        $this->assertSame(
            ['-' => 1, 'Claude Code' => 5, 'GPTBot' => 1, 'python-httpx/0.27.0' => 1],
            $response->viewData('agents')->pluck('requests', 'key')->sortKeys()->all(),
        );
        $this->assertSame(
            ['coding_agent' => 5, 'ai_training' => 1, 'other_bot' => 1, 'unknown' => 1],
            $response->viewData('categories')->pluck('requests', 'category')->all(),
        );
        $this->assertSame(['/.well-known/mcp/server-card.json', '/llms.txt'], $response->viewData('missingFiles')->pluck('label')->all());
        $this->assertSame(['accept' => 2], $response->viewData('markdownVia')->all());
        $this->assertSame(['/pricing'], $response->viewData('pages')->pluck('label')->all());
        $this->assertSame(1, $response->viewData('unidentified')['browser_like']);
        $this->assertSame(['python-httpx/0.27.0'], $response->viewData('unidentified')['bots']->pluck('label')->all());

        $response->assertSee('data-summary-requests="8"', false)
            ->assertSee('data-markdown-not-served="1"', false)
            ->assertSee('Browser-like clients')
            ->assertSee('Unidentified (browser-like)')
            ->assertSee('data-missing="/llms.txt"', false);
        $this->assertMatchesRegularExpression('/data-tab="admin\.analytics\.agents"\s+aria-current="page"/', $response->getContent());
    }

    public function test_stored_paths_never_link_to_another_site(): void
    {
        AgentRequest::factory()->create(['kind' => 'markdown', 'uri' => '//evil.example/login.md', 'status' => 404, 'format' => 'html', 'via' => 'extension']);

        $this->get(self::URL)
            ->assertOk()
            ->assertDontSee('href="//evil.example', false)
            ->assertSee('href="http://localhost/evil.example/login.md"', false);
    }

    public function test_drilling_down_into_an_agent_or_category_filters_the_whole_page(): void
    {
        AgentRequest::factory()->count(2)->create();
        AgentRequest::factory()->create(['agent' => 'GPTBot', 'category' => 'ai_training']);
        AgentRequest::factory()->unidentified()->create();

        $this->get(self::URL.'?agent=GPTBot')->assertOk()->assertSee('data-summary-requests="1"', false)->assertSee('data-crumb-agent>GPTBot', false);
        $this->get(self::URL.'?agent=-')->assertOk()->assertSee('data-summary-requests="1"', false)->assertSee('data-crumb-agent>Browser-like clients', false);
        $this->get(self::URL.'?category=coding_agent')->assertOk()->assertSee('data-summary-requests="2"', false)->assertSee('data-crumb-agent>Coding agents', false);
        $this->get(self::URL.'?agent=Nobody')->assertOk()->assertSee('No requests by this agent in this period.');
        $this->get(self::URL.'?category=nonsense')->assertOk()->assertSee('data-summary-requests="4"', false);
    }

    public function test_without_requests_it_explains_what_is_counted_and_why_files_may_be_missing(): void
    {
        File::put(public_path('robots.txt'), 'User-agent: *');

        try {
            $this->get(self::URL)
                ->assertOk()
                ->assertSee('data-agents-empty', false)
                ->assertSee('No agent or machine requests in this period.')
                ->assertSee('public/robots.txt is served by the web server without Laravel')
                ->assertDontSee('Tracking is not global')
                ->assertDontSee('data-summary-requests', false);
        } finally {
            File::delete(public_path('robots.txt'));
        }
    }

    #[DefineEnvironment('trackWebGroup')]
    public function test_the_empty_state_says_when_missing_files_cannot_be_seen(): void
    {
        $this->get(self::URL)->assertOk()->assertSee('Tracking is not global, so requests for missing files that no route answers are not counted.');
    }

    public function test_a_missing_table_asks_to_migrate_instead_of_failing(): void
    {
        Schema::drop('analytics_agent_requests');

        $this->get(self::URL)->assertOk()->assertSee('Run php artisan migrate.');
    }

    public function test_the_gate_guards_the_tab(): void
    {
        Gate::define('viewSiteAnalytics', fn (User $user): bool => false);
        $this->get(self::URL)->assertForbidden();

        $this->app['auth']->forgetGuards();
        Gate::define('viewSiteAnalytics', fn (User $user): bool => true);
        $this->get(self::URL)->assertForbidden();
    }

    #[DefineEnvironment('disableAgents')]
    public function test_the_tab_is_gone_when_agent_tracking_is_off(): void
    {
        $this->get(self::URL)->assertNotFound();
        $this->get('/dashboard/analytics')->assertOk()->assertDontSee('data-tab="admin.analytics.agents"', false);
    }

    protected function trackWebGroup($app): void
    {
        $app['config']->set('site-analytics.agents.track', 'web');
    }

    protected function disableAgents($app): void
    {
        $app['config']->set('site-analytics.agents.enabled', false);
    }
}
