<?php

namespace Stifter\SiteAnalytics;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Stifter\SiteAnalytics\Console\GeoIpUpdateCommand;
use Stifter\SiteAnalytics\Console\InstallCommand;
use Stifter\SiteAnalytics\Console\PruneCommand;
use Stifter\SiteAnalytics\Console\WarmReportsCommand;
use Stifter\SiteAnalytics\GeoIp\CountryDatabase;
use Stifter\SiteAnalytics\Http\Controllers\RecordClickController;
use Stifter\SiteAnalytics\Http\Middleware\RecordAgentRequest;
use Stifter\SiteAnalytics\Http\Middleware\RecordPageView;
use Stifter\SiteAnalytics\Http\Middleware\UseExistingSession;
use Stifter\SiteAnalytics\Visitor\VisitorIdentifier;

class SiteAnalyticsServiceProvider extends ServiceProvider
{
    /**
     * The gate that decides who may open the report pages.
     */
    public const GATE = 'viewSiteAnalytics';

    /**
     * The gate that decides who may run the admin actions on the System page. Falls back to GATE.
     */
    public const MANAGE_GATE = 'manageSiteAnalytics';

    /**
     * The route the browser script sends clicks to.
     */
    public const CLICK_ROUTE = 'site-analytics.clicks.store';

    /**
     * Clicks one IP address may send per minute.
     */
    public const CLICKS_PER_MINUTE = 60;

    private static ?string $css = null;

    /**
     * The report stylesheet, inlined by the layout so apps need no asset build or published files.
     */
    public static function css(): string
    {
        return self::$css ??= (string) file_get_contents(__DIR__.'/../resources/css/site-analytics.css');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/site-analytics.php', 'site-analytics');

        $this->app->singleton(CountryDatabase::class);
        $this->app->singleton(AgentRecorder::class);
        // One instance, so a request that records several things (page view, search, click) reads the day's salt from the cache once.
        $this->app->singleton(VisitorIdentifier::class);
    }

    public function boot(): void
    {
        $this->registerMiddleware();
        $this->registerAgentMiddleware();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'site-analytics');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'site-analytics');

        $this->registerClickRoute();
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, PruneCommand::class, GeoIpUpdateCommand::class, WarmReportsCommand::class]);

            $this->publishes([
                __DIR__.'/../config/site-analytics.php' => config_path('site-analytics.php'),
            ], 'site-analytics-config');
        }
    }

    /**
     * Register the report pages, guarded by the configured middleware and the viewSiteAnalytics gate.
     */
    private function registerRoutes(): void
    {
        if (! config('site-analytics.routes.enabled', true)) {
            return;
        }

        $this->app->booted(function (): void {
            $gate = $this->app->make(Gate::class);

            if (! $gate->has(self::GATE)) {
                $gate->define(self::GATE, fn (Authenticatable $user): bool => true);
            }

            if (! $gate->has(self::MANAGE_GATE)) {
                $gate->define(self::MANAGE_GATE, fn (Authenticatable $user): bool => $gate->forUser($user)->allows(self::GATE));
            }
        });

        Route::prefix(config('site-analytics.routes.prefix'))
            ->name(config('site-analytics.routes.name'))
            ->middleware([...config('site-analytics.routes.middleware', []), 'can:'.self::GATE])
            ->group(__DIR__.'/../routes/web.php');
    }

    /**
     * Register the endpoint the browser script sends clicks to. It reads an existing session, so logged-in users are known,
     * but starts none: a click by a visitor without a session costs no session write and sets no cookie.
     * There is no CSRF protection: sendBeacon cannot send the token header, and cached pages would carry stale tokens.
     * A click can only add one validated row, and each IP is limited to CLICKS_PER_MINUTE.
     */
    private function registerClickRoute(): void
    {
        if (! config('site-analytics.clicks.enabled', true)) {
            return;
        }

        RateLimiter::for('site-analytics-clicks', fn (Request $request): Limit => Limit::perMinute(self::CLICKS_PER_MINUTE)->by((string) $request->ip()));

        Route::post('site-analytics/clicks', RecordClickController::class)
            ->middleware([EncryptCookies::class, UseExistingSession::class, 'throttle:site-analytics-clicks'])
            ->name(self::CLICK_ROUTE);
    }

    /**
     * Register the agent request middleware as "site-analytics.agents", and add it to every request ("global"), to a middleware group, or nowhere.
     */
    private function registerAgentMiddleware(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('site-analytics.agents', RecordAgentRequest::class);

        $track = config('site-analytics.agents.track', 'global');

        if (! config('site-analytics.agents.enabled', true) || ! is_string($track) || $track === '') {
            return;
        }

        $kernel = $this->app->make(HttpKernel::class);

        if ($track === 'global') {
            if ($kernel instanceof FoundationHttpKernel) {
                $kernel->pushMiddleware(RecordAgentRequest::class);
            }

            return;
        }

        if ($kernel instanceof FoundationHttpKernel) {
            $kernel->appendMiddlewareToGroup($track, RecordAgentRequest::class);
        } else {
            $router->pushMiddlewareToGroup($track, RecordAgentRequest::class);
        }
    }

    /**
     * Register the page view middleware as "site-analytics", and add it to the configured middleware group.
     */
    private function registerMiddleware(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('site-analytics', RecordPageView::class);

        if (! is_string($group = config('site-analytics.track_group')) || $group === '') {
            return;
        }

        $kernel = $this->app->make(HttpKernel::class);

        if ($kernel instanceof FoundationHttpKernel) {
            $kernel->appendMiddlewareToGroup($group, RecordPageView::class);
        } else {
            $router->pushMiddlewareToGroup($group, RecordPageView::class);
        }
    }
}
