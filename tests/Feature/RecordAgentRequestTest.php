<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use StefanStifter\SiteAnalytics\AgentRecorder;
use StefanStifter\SiteAnalytics\Detection\UserAgent;
use StefanStifter\SiteAnalytics\Http\Middleware\RecordAgentRequest;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\TestCase;
use StefanStifter\SiteAnalytics\Visitor\VisitorIdentifier;

class RecordAgentRequestTest extends TestCase
{
    use RefreshDatabase;

    private const CLAUDE_CODE = 'Claude-User (claude-code/2.0.14; +https://support.anthropic.com/)';

    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    protected function defineRoutes($router): void
    {
        Route::middleware(['web', 'site-analytics'])->group(function (): void {
            Route::get('robots.txt', fn () => response("User-agent: *\nAllow: /\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']));
            Route::get('llms.txt', fn () => response('# Example', 200, ['Content-Type' => 'text/markdown; charset=UTF-8']));
            Route::get('de/llms.txt', fn () => response('# Beispiel', 200, ['Content-Type' => 'text/markdown; charset=UTF-8']));
            Route::get('sitemap.xml', fn () => response('<urlset/>', 200, ['Content-Type' => 'application/xml']));
            Route::get('about', fn (Request $request) => str_contains((string) $request->header('Accept'), 'text/markdown')
                ? response('# About', 200, ['Content-Type' => 'text/markdown; charset=UTF-8', 'Vary' => 'Accept'])
                : response('<h1>About</h1>'));
            Route::get('about.md', fn () => response('# About', 200, ['Content-Type' => 'text/markdown; charset=UTF-8']));
            Route::get('pricing', fn () => response('<h1>Pricing</h1>'));
            Route::post('pricing', fn () => response('posted', 200, ['Content-Type' => 'text/markdown']));
            Route::get('admin/llms.txt', fn () => response('# Admin', 200, ['Content-Type' => 'text/markdown']));
            Route::get('feed.json', fn () => ['items' => []]);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('User-Agent', self::CLAUDE_CODE);
    }

    public function test_it_records_machine_readable_files_with_status_format_and_agent(): void
    {
        $this->get('/robots.txt')->assertOk();
        $this->get('/llms.txt')->assertOk();
        $this->get('/de/llms.txt')->assertOk();
        $this->get('/sitemap.xml')->assertOk();

        $this->assertSame([
            ['robots', '/robots.txt', 200, 'text'],
            ['llms', '/llms.txt', 200, 'markdown'],
            ['llms', '/de/llms.txt', 200, 'markdown'],
            ['sitemap', '/sitemap.xml', 200, 'xml'],
        ], $this->rows(['kind', 'uri', 'status', 'format']));

        $row = AgentRequest::query()->first();
        $this->assertSame(['Claude Code', 'coding_agent', 'Anthropic', 'localhost'], [$row->agent, $row->category, $row->operator, $row->host]);
        $this->assertSame(app(VisitorIdentifier::class)->identify(request()), $row->visitor);
        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_records_missing_files_that_no_route_answers(): void
    {
        $this->get('/llms-full.txt')->assertNotFound();
        $this->get('/.well-known/mcp/server-card.json')->assertNotFound();
        $this->get('/.well-known/agent-card.json')->assertNotFound();
        $this->get('/.well-known/api-catalog')->assertNotFound();
        $this->get('/.well-known/agent-skills/index.json')->assertNotFound();
        $this->get('/wp-login.php')->assertNotFound();

        $this->assertSame([
            ['llms_full', '/llms-full.txt', 404],
            ['mcp_card', '/.well-known/mcp/server-card.json', 404],
            ['agent_card', '/.well-known/agent-card.json', 404],
            ['api_catalog', '/.well-known/api-catalog', 404],
            ['skills', '/.well-known/agent-skills/index.json', 404],
        ], $this->rows(['kind', 'uri', 'status']));
    }

    public function test_it_records_markdown_asked_for_with_accept_or_a_md_path(): void
    {
        $this->withHeader('Accept', 'text/markdown, text/html, */*')->get('/about')->assertOk();
        $this->get('/about.md')->assertOk();
        $this->get('/pricing.md')->assertNotFound();
        $this->withHeader('Accept', 'text/markdown;q=0.9, text/html')->get('/pricing')->assertOk();

        $this->assertSame([
            ['markdown', '/about', 200, 'markdown', 'accept'],
            ['markdown', '/about.md', 200, 'markdown', 'extension'],
            ['markdown', '/pricing.md', 404, 'html', 'extension'],
            ['markdown', '/pricing', 200, 'html', 'accept'],
        ], $this->rows(['kind', 'uri', 'status', 'format', 'via']));
    }

    public function test_a_bare_wildcard_or_markdown_with_zero_quality_is_no_markdown_request(): void
    {
        $this->withHeader('User-Agent', self::BROWSER)->withHeader('Accept', '*/*')->get('/pricing')->assertOk();
        $this->withHeader('User-Agent', self::BROWSER)->withHeader('Accept', 'text/html, text/markdown;q=0')->get('/pricing')->assertOk();

        $this->assertSame(0, AgentRequest::query()->count());
    }

    public function test_html_pages_fetched_by_ai_agents_are_recorded_but_not_those_of_browsers_or_search_engines(): void
    {
        $this->get('/pricing')->assertOk();
        $this->withHeader('User-Agent', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)')->get('/pricing')->assertOk();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->get('/pricing')->assertOk();
        $this->withHeader('User-Agent', self::BROWSER)->get('/pricing')->assertOk();
        $this->get('/feed.json')->assertOk();

        $this->assertSame([
            ['page', '/pricing', 'html', 'Claude Code', 'coding_agent'],
            ['page', '/pricing', 'html', 'GPTBot', 'ai_training'],
        ], $this->rows(['kind', 'uri', 'format', 'agent', 'category']));
        $this->assertSame(1, PageView::query()->count());
    }

    public function test_downloads_are_no_html_pages(): void
    {
        Route::get('export', fn () => response()->streamDownload(fn () => print ('a,b'), 'export.csv'));

        $this->get('/export')->assertOk();

        $this->assertSame(0, AgentRequest::query()->count());
    }

    public function test_html_page_views_can_cover_other_categories_or_be_switched_off(): void
    {
        config()->set('site-analytics.agents.html_page_views', ['search_engine']);
        $this->get('/pricing')->assertOk();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->get('/pricing')->assertOk();

        config()->set('site-analytics.agents.html_page_views', false);
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->get('/pricing')->assertOk();

        $this->assertSame([['page', 'Googlebot']], $this->rows(['kind', 'agent']));
    }

    public function test_browser_like_clients_and_unknown_bots_are_recorded_without_their_user_agent(): void
    {
        $this->withHeader('User-Agent', self::BROWSER)->get('/llms.txt')->assertOk();
        $this->withHeader('User-Agent', 'python-httpx/0.27.0 (+https://example.com; me@example.com)')->get('/llms.txt')->assertOk();

        $this->assertSame([
            [null, 'unknown', null],
            ['python-httpx/0.27.0', 'other_bot', null],
        ], $this->rows(['agent', 'category', 'operator']));
        $this->assertStringNotContainsString('example.com', AgentRequest::query()->get()->toJson());
        $this->assertStringNotContainsString('127.0.0.1', AgentRequest::query()->get()->toJson());
    }

    public function test_the_signature_agent_host_is_stored_as_claimed(): void
    {
        $this->withHeader('Signature-Agent', '"https://chatgpt.com"')->get('/llms.txt')->assertOk();
        $this->withHeader('Signature-Agent', 'agent.bot.goog')->get('/llms.txt')->assertOk();

        $this->assertSame(['chatgpt.com', 'agent.bot.goog'], AgentRequest::query()->orderBy('id')->pluck('signature_agent')->all());
    }

    public function test_a_path_posing_as_another_host_is_stored_with_one_leading_slash(): void
    {
        $request = new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '//evil.example/login.md',
            'HTTP_HOST' => 'localhost',
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => 80,
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => public_path('index.php'),
            'HTTP_USER_AGENT' => self::CLAUDE_CODE,
        ]);
        $kernel = $this->app->make(HttpKernel::class);
        $kernel->terminate($request, $kernel->handle($request));

        $this->assertSame('/evil.example/login.md', AgentRequest::query()->sole()->uri);
    }

    public function test_agent_names_and_operators_from_the_config_are_cut_to_their_columns(): void
    {
        config(['site-analytics.agents.user_agents' => [
            ['pattern' => '/acme-fetcher/i', 'name' => str_repeat('n', 120), 'operator' => str_repeat('o', 70), 'category' => 'coding_agent'],
        ]]);

        $this->withHeader('User-Agent', 'acme-fetcher/1.0')->get('/llms.txt')->assertOk();

        $agentRequest = AgentRequest::query()->sole();
        $this->assertSame(str_repeat('n', 100), $agentRequest->agent);
        $this->assertSame(str_repeat('o', 50), $agentRequest->operator);
    }

    public function test_a_request_whose_write_never_ran_does_not_stop_later_ones_from_being_written(): void
    {
        $request = Request::create('/llms.txt', server: ['HTTP_USER_AGENT' => self::CLAUDE_CODE]);
        app(AgentRecorder::class)->recordAfterResponse($request, response('# Site', 200, ['Content-Type' => 'text/plain']));
        (fn () => $this->terminatingCallbacks = [])->call($this->app);

        $this->withHeader('User-Agent', self::CLAUDE_CODE)->get('/llms.txt')->assertOk();

        $this->assertSame(2, AgentRequest::query()->count());
    }

    public function test_it_records_head_but_not_post_requests(): void
    {
        $this->call('HEAD', '/llms.txt')->assertOk();
        $this->withoutMiddleware(ValidateCsrfToken::class)->post('/pricing')->assertOk();

        $this->assertSame([['llms', '/llms.txt']], $this->rows(['kind', 'uri']));
    }

    public function test_it_respects_enabled_exclude_ignored_ips_and_logged_in_users_but_not_ignore_robots(): void
    {
        config()->set('site-analytics.exclude', ['admin/*']);
        config()->set('site-analytics.ignored_ips', ['10.0.0.1']);

        $this->get('/admin/llms.txt')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->get('/llms.txt')->assertOk();
        $this->serverVariables = [];
        $this->actingAs(new User)->get('/llms.txt')->assertOk();
        $this->app['auth']->forgetGuards();

        config()->set('site-analytics.agents.enabled', false);
        $this->get('/llms.txt')->assertOk();
        config()->set('site-analytics.agents.enabled', true);
        config()->set('site-analytics.enabled', false);
        $this->get('/llms.txt')->assertOk();
        config()->set('site-analytics.enabled', true);

        $this->assertSame(0, AgentRequest::query()->count());

        $this->assertTrue((bool) config('site-analytics.ignore_robots'));
        $this->get('/llms.txt')->assertOk();
        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_markdown_can_be_switched_off_and_paths_added_or_removed(): void
    {
        config()->set('site-analytics.agents.markdown', false);
        config()->set('site-analytics.agents.paths', ['robots.txt' => false, 'feed.json' => 'feed']);

        $this->get('/robots.txt')->assertOk();
        $this->get('/about.md')->assertOk();
        $this->get('/feed.json')->assertOk();

        $this->assertSame([['feed', '/feed.json', 'json']], $this->rows(['kind', 'uri', 'format']));
    }

    public function test_the_row_is_written_only_after_the_response_and_the_response_is_unchanged(): void
    {
        $request = Request::create('/llms.txt', 'GET', server: ['HTTP_USER_AGENT' => self::CLAUDE_CODE]);
        $original = response('# Example', 200, ['Content-Type' => 'text/markdown']);
        $before = (string) $original;

        $response = app(RecordAgentRequest::class)->handle($request, fn () => $original);

        $this->assertSame($original, $response);
        $this->assertSame($before, (string) $response);
        $this->assertSame(0, AgentRequest::query()->count());

        $this->app->terminate();

        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_while_the_request_runs_nothing_is_classified_and_the_user_is_resolved_only_for_recorded_requests(): void
    {
        $resolved = 0;
        $request = function (string $path) use (&$resolved): Request {
            $request = Request::create($path, 'GET', server: ['HTTP_USER_AGENT' => self::BROWSER]);
            $request->setLaravelSession(tap(new Store('test', new ArraySessionHandler(10)))->start());
            $request->setUserResolver(function () use (&$resolved) {
                $resolved++;

                return null;
            });

            return $request;
        };

        $page = $request('/pricing');
        app(RecordAgentRequest::class)->handle($page, fn () => response('<h1>Pricing</h1>', 200, ['Content-Type' => 'text/html']));
        $this->assertFalse($page->attributes->has(UserAgent::class));
        $this->app->terminate();
        $this->assertSame(0, $resolved);
        $this->assertSame(0, AgentRequest::query()->count());

        app(RecordAgentRequest::class)->handle($request('/llms.txt'), fn () => response('# Example', 200, ['Content-Type' => 'text/markdown']));
        $this->assertSame(0, $resolved);
        $this->app->terminate();
        $this->assertSame(1, $resolved);
        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_a_missing_table_is_silent_and_does_not_break_the_response(): void
    {
        Schema::drop('analytics_agent_requests');
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $this->get('/llms.txt')->assertOk()->assertSee('# Example');
        $this->get('/llms.txt')->assertOk();

        $this->assertSame([], $reported);
    }

    public function test_a_failing_write_is_reported_but_does_not_break_the_response(): void
    {
        AgentRequest::creating(fn () => throw new RuntimeException('Database is gone'));
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): void {
            $reported[] = $exception->getMessage();
        });

        $this->get('/llms.txt')->assertOk()->assertSee('# Example');

        $this->assertSame(['Database is gone'], $reported);
    }

    public function test_a_database_that_is_down_is_reported_once_and_then_writes_pause(): void
    {
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $exception) use (&$reported): void {
            $reported++;
        });
        config(['database.connections.down' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']]);
        $working = config('database.default');
        config(['database.default' => 'down']);

        try {
            $this->get('/llms.txt')->assertOk()->assertSee('# Example');
            $this->get('/llms.txt')->assertOk();
            $this->app->forgetInstance(AgentRecorder::class);
            $this->get('/llms.txt')->assertOk();
        } finally {
            config(['database.default' => $working]);
        }

        $this->assertSame(1, $reported);

        $this->get('/llms.txt')->assertOk();
        $this->assertSame(0, AgentRequest::query()->count());

        $this->travel(301)->seconds();
        $this->get('/llms.txt')->assertOk();
        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_one_failed_write_with_the_table_in_place_does_not_pause_the_next(): void
    {
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $exception) use (&$reported): void {
            $reported++;
        });
        $busy = true;
        AgentRequest::creating(function () use (&$busy): void {
            if ($busy) {
                $busy = false;

                throw new RuntimeException('database is locked');
            }
        });

        $this->get('/llms.txt')->assertOk();
        $this->get('/llms.txt')->assertOk();

        $this->assertSame(1, $reported);
        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_the_pause_after_a_missing_table_holds_for_other_workers_too(): void
    {
        Schema::drop('analytics_agent_requests');
        $this->get('/llms.txt')->assertOk();

        $this->app->forgetInstance(AgentRecorder::class);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->get('/llms.txt')->assertOk();

        $this->assertSame(0, $queries);
    }

    public function test_a_request_is_recorded_once_even_with_the_route_alias_as_well(): void
    {
        Route::middleware('site-analytics.agents')->get('twice/llms.txt', fn () => response('# Twice', 200, ['Content-Type' => 'text/markdown']));

        $this->get('/twice/llms.txt')->assertOk();

        $this->assertSame(1, AgentRequest::query()->count());
    }

    public function test_one_ip_address_can_only_add_so_many_rows_per_minute(): void
    {
        config(['site-analytics.agents.max_per_minute' => 3]);
        $this->travelTo('2026-12-04 10:00:20');

        foreach (range(1, 5) as $i) {
            $this->get("/missing-{$i}.md")->assertNotFound();
        }
        $this->assertSame(3, AgentRequest::query()->count());

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/llms.txt')->assertOk();
        $this->assertSame(4, AgentRequest::query()->count());

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/llms.txt')->assertOk();
        $this->assertSame(5, AgentRequest::query()->count());
    }

    public function test_with_the_database_cache_the_limit_costs_one_cache_write_per_request(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database', 'site-analytics.agents.max_per_minute' => 3]);
        $this->travelTo('2026-12-04 10:00:20');
        $this->get('/llms.txt')->assertOk();

        $counting = [];
        DB::listen(function ($query) use (&$counting): void {
            if (str_contains($query->sql, '"cache"') && ! str_contains(implode(' ', $query->bindings), 'visitor-salt') && ! str_contains(implode(' ', $query->bindings), 'paused')) {
                $counting[] = strtok($query->sql, ' ');
            }
        });
        $this->get('/llms.txt')->assertOk();

        $this->assertSame(['select', 'select', 'update'], $counting);

        $this->get('/llms.txt')->assertOk();
        $this->get('/llms.txt')->assertOk();
        $this->assertSame(3, AgentRequest::query()->count());
        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%agent-requests%')->count());
    }

    public function test_the_limit_keeps_one_cache_entry_per_ip_address_however_long_it_sends_requests(): void
    {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database', 'site-analytics.agents.max_per_minute' => 2]);
        $this->travelTo('2026-12-04 10:00:20');

        foreach (range(1, 5) as $minute) {
            foreach (range(1, 3) as $i) {
                $this->get('/llms.txt')->assertOk();
            }

            $this->assertSame($minute * 2, AgentRequest::query()->count());
            $this->travel(61)->seconds();
        }

        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%agent-requests%')->count());
    }

    public function test_the_limit_per_ip_address_can_be_lifted(): void
    {
        config(['site-analytics.agents.max_per_minute' => null]);

        foreach (range(1, 130) as $i) {
            $this->get('/llms.txt')->assertOk();
        }

        $this->assertSame(130, AgentRequest::query()->count());
    }

    public function test_retention_prunes_old_rows_only_when_configured(): void
    {
        AgentRequest::factory()->create(['created_at' => now()->subDays(400)]);
        AgentRequest::factory()->create(['created_at' => now()->subDays(10)]);

        $this->assertSame(0, app(AgentRecorder::class)->pruneExpired());

        config()->set('site-analytics.agents.retention_days', 180);

        $this->assertSame(1, app(AgentRecorder::class)->pruneExpired());
        $this->assertSame(1, AgentRequest::query()->count());
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, array<int, mixed>>
     */
    private function rows(array $columns): array
    {
        return AgentRequest::query()->orderBy('id')->get($columns)->map(fn (AgentRequest $row): array => array_values($row->only($columns)))->all();
    }
}
