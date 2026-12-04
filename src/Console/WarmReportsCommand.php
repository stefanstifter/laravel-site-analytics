<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Schema;
use Stifter\SiteAnalytics\Http\Controllers\AgentsController;
use Stifter\SiteAnalytics\Http\Controllers\ClicksController;
use Stifter\SiteAnalytics\Http\Controllers\OverviewController;
use Stifter\SiteAnalytics\Http\Controllers\SearchesController;
use Stifter\SiteAnalytics\Reports\AnalyticsPeriod;
use Throwable;

/**
 * Builds the report pages ahead of time and puts them into the report cache, so nobody waits for a report that is slow to build.
 * Made to be scheduled: a second run while one is going does nothing, missing tables are skipped, and a report that fails is reported
 * while the others are still built. Reports that build quickly are not cached, like when a page is opened, so on a small site this costs a few fast queries.
 */
final class WarmReportsCommand extends Command
{
    private const LOCK = 'site-analytics:warm-reports';

    /**
     * How long a run may hold the lock before another one may start, should it die without releasing it.
     */
    private const LOCK_SECONDS = 1800;

    /**
     * The reports, with the controller that builds them, the tables they read and the config that switches them off.
     *
     * @var array<string, array{0: class-string, 1: array<int, string>, 2: string|null}>
     */
    private const REPORTS = [
        'overview' => [OverviewController::class, ['page_views', 'analytics_events', 'analytics_clicks'], null],
        'searches' => [SearchesController::class, ['analytics_events'], null],
        'clicks' => [ClicksController::class, ['analytics_clicks', 'page_views'], 'site-analytics.clicks.enabled'],
        'agents' => [AgentsController::class, ['analytics_agent_requests'], 'site-analytics.agents.enabled'],
    ];

    protected $signature = 'site-analytics:warm-reports {--locale=* : Languages to build the reports in, when your users read them in others than the app\'s}';

    protected $description = 'Build the report pages ahead of time and cache them, so opening a report never waits for slow queries';

    public function handle(Repository $cache): int
    {
        if ((int) config('site-analytics.reports.cache_seconds') <= 0) {
            $this->components->info('The report cache is switched off (reports.cache_seconds), so there is nothing to build.');

            return self::SUCCESS;
        }

        $lock = $cache->getStore() instanceof LockProvider ? $cache->getStore()->lock(self::LOCK, self::LOCK_SECONDS) : null;

        try {
            $free = $lock === null || $lock->get();
        } catch (Throwable) {
            // A cache store whose locks do not work, e.g. the database store without its cache_locks table: run unguarded.
            $lock = null;
            $free = true;
        }

        if (! $free) {
            $this->components->info('Another run is still building the reports.');

            return self::SUCCESS;
        }

        try {
            return $this->warm() ? self::SUCCESS : self::FAILURE;
        } finally {
            rescue(fn () => $lock?->release());
        }
    }

    /**
     * @return bool False when a report could not be built.
     */
    private function warm(): bool
    {
        $appLocale = app()->getLocale();
        $locales = array_values(array_filter((array) $this->option('locale'), 'is_string')) ?: [$appLocale];
        $succeeded = true;

        try {
            foreach (self::REPORTS as $report => [$controller, $tables, $switch]) {
                $skipped = $this->reasonToSkip($tables, $switch);

                foreach ($skipped === null ? $locales : [] as $locale) {
                    app()->setLocale($locale);

                    foreach (array_keys(AnalyticsPeriod::OPTIONS) as $days) {
                        $succeeded = $this->build($report, $controller, $days, $locale) && $succeeded;
                    }
                }

                if ($skipped !== null) {
                    $this->components->twoColumnDetail($report, $skipped);
                }
            }
        } finally {
            app()->setLocale($appLocale);
        }

        return $succeeded;
    }

    /**
     * @param  class-string  $controller
     */
    private function build(string $report, string $controller, int $days, string $locale): bool
    {
        $startedAt = hrtime(true);

        try {
            $cached = app($controller)->warm(AnalyticsPeriod::ofDays($days));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error(sprintf('%s, %d days: %s', $report, $days, $exception->getMessage()));

            return false;
        }

        $this->components->twoColumnDetail(
            sprintf('%s, %d days (%s)', $report, $days, $locale),
            sprintf('%s in %d ms', $cached ? 'cached' : 'quick or empty, not cached', (hrtime(true) - $startedAt) / 1_000_000),
        );

        return true;
    }

    /**
     * Why a report is left out: switched off, or its tables are not migrated yet. A database that cannot be asked counts as a failure of each build instead.
     *
     * @param  array<int, string>  $tables
     */
    private function reasonToSkip(array $tables, ?string $switch): ?string
    {
        if ($switch !== null && ! config($switch, true)) {
            return 'switched off';
        }

        try {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    return 'table '.$table.' is missing';
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
