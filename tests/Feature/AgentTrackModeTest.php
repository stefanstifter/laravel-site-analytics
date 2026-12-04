<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use StefanStifter\SiteAnalytics\Http\Middleware\RecordAgentRequest;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class AgentTrackModeTest extends TestCase
{
    use RefreshDatabase;

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->get('llms.txt', fn () => response('# Example', 200, ['Content-Type' => 'text/markdown']));
        Route::get('robots.txt', fn () => response('User-agent: *', 200, ['Content-Type' => 'text/plain']));
        Route::middleware('site-analytics.agents')->get('sitemap.xml', fn () => response('<urlset/>', 200, ['Content-Type' => 'application/xml']));
    }

    public function test_global_tracking_sees_every_route_and_paths_no_route_answers(): void
    {
        $this->assertTrue($this->app->make(Kernel::class)->hasMiddleware(RecordAgentRequest::class));

        $this->get('/llms.txt')->assertOk();
        $this->get('/robots.txt')->assertOk();
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/llms-full.txt')->assertNotFound();

        $this->assertSame(['/llms.txt', '/robots.txt', '/sitemap.xml', '/llms-full.txt'], AgentRequest::query()->orderBy('id')->pluck('uri')->all());
    }

    #[DefineEnvironment('trackWebGroup')]
    public function test_group_tracking_sees_only_routes_in_the_group_and_the_alias(): void
    {
        $this->assertFalse($this->app->make(Kernel::class)->hasMiddleware(RecordAgentRequest::class));

        $this->get('/llms.txt')->assertOk();
        $this->get('/robots.txt')->assertOk();
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/llms-full.txt')->assertNotFound();

        $this->assertSame(['/llms.txt', '/sitemap.xml'], AgentRequest::query()->orderBy('id')->pluck('uri')->all());
    }

    #[DefineEnvironment('trackNothing')]
    public function test_without_tracking_only_routes_with_the_alias_are_recorded(): void
    {
        $this->get('/llms.txt')->assertOk();
        $this->get('/sitemap.xml')->assertOk();

        $this->assertSame(['/sitemap.xml'], AgentRequest::query()->pluck('uri')->all());
    }

    #[DefineEnvironment('disableAgents')]
    public function test_switched_off_nothing_is_registered_or_recorded(): void
    {
        $this->assertFalse($this->app->make(Kernel::class)->hasMiddleware(RecordAgentRequest::class));

        $this->get('/llms.txt')->assertOk();
        $this->get('/sitemap.xml')->assertOk();

        $this->assertSame(0, AgentRequest::query()->count());
    }

    protected function trackWebGroup($app): void
    {
        $app['config']->set('site-analytics.agents.track', 'web');
    }

    protected function trackNothing($app): void
    {
        $app['config']->set('site-analytics.agents.track', null);
    }

    protected function disableAgents($app): void
    {
        $app['config']->set('site-analytics.agents.enabled', false);
    }
}
