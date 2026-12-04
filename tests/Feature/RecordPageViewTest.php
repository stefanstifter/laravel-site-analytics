<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use StefanStifter\SiteAnalytics\Http\Middleware\RecordPageView;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\Concerns\UsesCountryDatabase;
use StefanStifter\SiteAnalytics\Tests\TestCase;
use StefanStifter\SiteAnalytics\Visitor\VisitorIdentifier;

class RecordPageViewTest extends TestCase
{
    use RefreshDatabase;
    use UsesCountryDatabase;

    private const PHONE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    private const CRAWLER_USER_AGENT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    protected function defineRoutes($router): void
    {
        Route::middleware(['web', 'site-analytics'])->group(function (): void {
            Route::get('/', fn (): string => 'home');
            Route::get('about', fn (): string => 'about');
            Route::post('about', fn (): string => 'posted');
            Route::get('admin/products', fn (): string => 'admin');
            Route::get('old', fn () => redirect('/'));
            Route::get('missing', fn () => abort(404));
            Route::get('feed.json', fn (): array => ['items' => []]);
            Route::get('sitemap.xml', fn () => response('<urlset/>', 200, ['Content-Type' => 'application/xml']));
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCountryDatabase();
        $this->withHeader('User-Agent', self::PHONE_USER_AGENT);
    }

    public function test_it_records_a_page_view_with_all_fields(): void
    {
        $this->get('/about?utm_source=newsletter&utm_medium=email&utm_campaign=spring&utm_term=ultra&utm_content=header&other=1')->assertOk();

        $pageView = PageView::query()->sole();
        $this->assertSame('/about', $pageView->uri);
        $this->assertSame(hash('sha256', session()->getId()), $pageView->session);
        $this->assertSame(app(VisitorIdentifier::class)->identify(request()), $pageView->visitor);
        $this->assertSame('phone', $pageView->device);
        $this->assertSame('Safari', $pageView->browser);
        $this->assertSame('localhost', $pageView->host);
        $this->assertNull($pageView->source);
        $this->assertNull($pageView->getAttribute('country'));
        $this->assertNull($pageView->country_code);
        $this->assertSame(
            ['newsletter', 'email', 'spring', 'ultra', 'header'],
            [$pageView->utm_source, $pageView->utm_medium, $pageView->utm_campaign, $pageView->utm_term, $pageView->utm_content],
        );
    }

    public function test_it_records_the_country_of_the_visitors_ip_without_storing_the_ip(): void
    {
        $this->installFixtureDatabase();

        $this->withServerVariables(['REMOTE_ADDR' => '89.160.20.112'])->get('/about')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.10'])->get('/about')->assertOk();

        $this->assertSame(['SE', null], PageView::query()->orderBy('id')->pluck('country_code')->all());
        $this->assertStringNotContainsString('89.160.20.112', PageView::query()->first()->toJson());
    }

    public function test_with_auto_update_a_recorded_page_view_downloads_a_missing_database_after_the_response(): void
    {
        $this->travelTo('2026-11-23');
        config()->set('site-analytics.geoip.auto_update', true);
        Http::fake(['download.db-ip.com/*' => Http::response($this->gzippedFixtureDatabase())]);

        $this->get('/feed.json')->assertOk();
        Http::assertNothingSent();

        $this->get('/about')->assertOk();
        $this->assertNull(PageView::query()->sole()->country_code);
        Http::assertSentCount(1);

        $this->withServerVariables(['REMOTE_ADDR' => '89.160.20.112'])->get('/about')->assertOk();
        $this->assertSame('SE', PageView::query()->latest('id')->first()->country_code);
        Http::assertSentCount(1);
    }

    public function test_the_page_view_is_written_only_after_the_response_and_the_response_is_unchanged(): void
    {
        $request = Request::create('/about', 'GET', server: ['HTTP_USER_AGENT' => self::PHONE_USER_AGENT]);
        $original = response('<h1>About</h1>');
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $response = app(RecordPageView::class)->handle($request, fn () => $original);

        $this->assertSame($original, $response);
        $this->assertSame(0, $queries);
        $this->assertSame(0, PageView::query()->count());

        $this->app->terminate();
        $this->app->terminate();

        $this->assertSame(1, PageView::query()->count());
    }

    public function test_a_failing_write_is_reported_but_does_not_break_the_page(): void
    {
        Schema::drop('page_views');
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (QueryException $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $this->get('/about')->assertOk()->assertSee('about');

        $this->assertCount(1, $reported);
    }

    public function test_paths_longer_than_the_column_are_cut(): void
    {
        Route::middleware(['web', 'site-analytics'])->get('pages/{slug}', fn (): string => 'page');

        $this->get('/pages/'.str_repeat('a', 300))->assertOk();

        $this->assertSame('/pages/'.str_repeat('a', 248), PageView::query()->sole()->uri);
    }

    public function test_recording_prunes_expired_page_views_by_lottery_only_when_a_retention_is_set(): void
    {
        config(['site-analytics.prune_lottery' => [1, 1]]);
        $old = PageView::factory()->create(['created_at' => now()->subDays(800)]);

        $this->get('/about')->assertOk();
        $this->assertModelExists($old);

        config(['site-analytics.page_views.retention_days' => 730]);
        $this->get('/about')->assertOk();

        $this->assertModelMissing($old);
        $this->assertSame(2, PageView::query()->count());
    }

    public function test_a_path_posing_as_another_host_is_stored_with_one_leading_slash(): void
    {
        Route::middleware(['web', 'site-analytics'])->get('{any}', fn (): string => 'page')->where('any', '.*');
        $request = new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '//evil.example/login.md',
            'HTTP_HOST' => 'localhost',
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => 80,
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => public_path('index.php'),
            'HTTP_USER_AGENT' => self::PHONE_USER_AGENT,
        ]);
        $kernel = $this->app->make(HttpKernel::class);
        $kernel->terminate($request, $kernel->handle($request));

        $this->assertSame('/evil.example/login.md', PageView::query()->sole()->uri);
    }

    public function test_root_is_recorded_as_slash(): void
    {
        $this->get('/')->assertOk();

        $this->assertSame('/', PageView::query()->sole()->uri);
    }

    public function test_utm_values_are_cut_to_255_characters(): void
    {
        $this->get('/about?utm_campaign='.urlencode(str_repeat('ü', 300)).'&utm_source[]=array')->assertOk();

        $pageView = PageView::query()->sole();
        $this->assertSame(str_repeat('ü', 255), $pageView->utm_campaign);
        $this->assertNull($pageView->utm_source);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function referrers(): array
    {
        return [
            'external site' => ['https://www.google.com/search?q=ultra', 'google.com'],
            'external site with digits and port' => ['https://t3n.de:443/news', 't3n.de'],
            'own request host' => ['http://localhost/products/x', null],
            'app' => ['android-app://com.google.android.gm/', 'android-app://com.google.android.gm/'],
        ];
    }

    #[DataProvider('referrers')]
    public function test_referrer_is_stored_as_source_host(string $referrer, ?string $source): void
    {
        $this->withHeader('Referer', $referrer)->get('/about')->assertOk();

        $this->assertSame($source, PageView::query()->sole()->source);
    }

    public function test_referrers_from_the_app_domain_are_dropped_with_or_without_www_and_in_any_case(): void
    {
        config()->set('app.url', 'https://example.com');

        foreach (['https://www.example.com/', 'https://EXAMPLE.com/products/x', 'https://example.com'] as $referrer) {
            $this->withHeader('Referer', $referrer)->get('http://www.example.com/about')->assertOk();
            $this->withHeader('Referer', $referrer)->get('http://example.com/about')->assertOk();
        }

        $this->assertSame(6, PageView::query()->whereNull('source')->count());
    }

    public function test_it_skips_when_disabled(): void
    {
        config()->set('site-analytics.enabled', false);

        $this->get('/about')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_skips_redirects_errors_and_responses_other_than_html(): void
    {
        $this->get('/old')->assertRedirect('/');
        $this->get('/missing')->assertNotFound();
        $this->get('/feed.json')->assertOk();
        $this->get('/sitemap.xml')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function prefetchHeaders(): array
    {
        return [
            'Chrome prefetch' => ['Sec-Purpose', 'prefetch'],
            'Chrome prerender' => ['Sec-Purpose', 'prefetch;prerender'],
            'Turbo' => ['X-Sec-Purpose', 'prefetch'],
            'older Chrome' => ['Purpose', 'prefetch'],
            'Safari' => ['X-Purpose', 'preview'],
            'older Firefox' => ['X-Moz', 'prefetch'],
        ];
    }

    #[DataProvider('prefetchHeaders')]
    public function test_it_skips_pages_loaded_ahead_of_time(string $header, string $value): void
    {
        $this->withHeader($header, $value)->get('/about')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_skips_downloads_even_when_they_are_labelled_as_html(): void
    {
        Route::middleware(['web', 'site-analytics'])->get('export', fn () => response()->streamDownload(fn () => print ('a,b'), 'export.csv'));

        $response = $this->get('/export')->assertOk();

        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_skips_requests_other_than_get(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/about')
            ->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_skips_ignored_ips(): void
    {
        config()->set('site-analytics.ignored_ips', ['10.0.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->get('/about')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->get('/about')->assertOk();

        $this->assertSame(1, PageView::query()->count());
    }

    public function test_it_skips_excluded_paths(): void
    {
        config()->set('site-analytics.exclude', ['/admin', '/admin/*', 'http://localhost/about']);

        $this->get('/admin/products')->assertOk();
        $this->get('/about')->assertOk();
        $this->get('/')->assertOk();

        $this->assertSame(['/'], PageView::query()->pluck('uri')->all());
    }

    public function test_it_skips_robots(): void
    {
        $this->withHeader('User-Agent', self::CRAWLER_USER_AGENT)->get('/about')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_requests_without_a_user_agent_are_not_visitors(): void
    {
        $this->withHeader('User-Agent', '')->get('/about')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_records_robots_as_robot_device_when_configured(): void
    {
        config()->set('site-analytics.ignore_robots', false);

        $this->withHeader('User-Agent', self::CRAWLER_USER_AGENT)->get('/about')->assertOk();

        $this->assertSame('robot', PageView::query()->sole()->device);
    }

    public function test_it_skips_coding_agents_as_robots(): void
    {
        foreach (['claude-code/2.0.14', 'Cursor/1.7', 'opencode/0.15.3', 'Claude-User (claude-code/2.0.14; +https://support.anthropic.com/)'] as $userAgent) {
            $this->withHeader('User-Agent', $userAgent)->get('/about')->assertOk();
        }

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_robot_page_views_are_recorded_with_the_agents_name_when_configured(): void
    {
        config()->set('site-analytics.ignore_robots', false);

        $this->withHeader('User-Agent', 'claude-code/2.0.14')->get('/about')->assertOk();
        $this->withHeader('User-Agent', 'python-httpx/0.27.0 (+https://example.com/contact)')->get('/about')->assertOk();

        $this->assertSame(
            [['robot', 'Claude Code'], ['robot', 'python-httpx/0.27.0']],
            PageView::query()->orderBy('id')->get()->map(fn (PageView $pageView): array => [$pageView->device, $pageView->browser])->all(),
        );
    }

    public function test_it_skips_logged_in_users(): void
    {
        $this->actingAs(new User)->get('/about')->assertOk();

        $this->assertSame(0, PageView::query()->count());
    }

    public function test_it_records_logged_in_users_when_configured(): void
    {
        config()->set('site-analytics.ignore_authenticated', false);

        $this->actingAs(new User)->get('/about')->assertOk();

        $this->assertSame(1, PageView::query()->count());
    }
}
