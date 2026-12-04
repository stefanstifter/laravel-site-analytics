<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Reports;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use stdClass;
use Throwable;

/**
 * Keeps the numbers of a report page that took long to build for a few minutes, so opening it again, switching back to it
 * or a second person looking at it does not run the same heavy queries again. Reports that build quickly are never kept
 * and always show the latest numbers. While one request builds a report, others asking for the same one wait for it.
 */
final class ReportCache
{
    /**
     * The request attribute holding when the shown numbers were built, set when they come from the cache.
     */
    public const BUILT_AT = 'site-analytics.report-built-at';

    /**
     * The query parameter that builds the report anew.
     */
    public const FRESH = 'fresh';

    private const KEY = 'site-analytics:report:';

    private const LOCK_SECONDS = 60;

    private const WAIT_SECONDS = 15;

    /**
     * How much longer than "cache_seconds" a report built ahead of time is kept, so it is still there while the next scheduled run builds its successor.
     */
    private const WARM_GRACE_SECONDS = 120;

    public function __construct(private readonly Repository $cache) {}

    /**
     * @param  string  $report  The page, e.g. "clicks".
     * @param  array<string, mixed>  $filters  What else the numbers depend on, e.g. the selected group.
     * @param  Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    public function remember(Request $request, string $report, AnalyticsPeriod $period, array $filters, Closure $build): array
    {
        $seconds = (int) config('site-analytics.reports.cache_seconds');

        if ($seconds <= 0) {
            return $build();
        }

        $key = $this->key($report, $period, $filters);
        $fresh = $request->query->has(self::FRESH);

        // Told apart from a failure of the cache, which must not run the build a second time or hide its error.
        $guarded = function () use ($build): array {
            try {
                return $build();
            } catch (Throwable $exception) {
                throw new ReportBuildFailed(previous: $exception);
            }
        };

        try {
            return $this->whileNobodyElseBuilds($key, function () use ($request, $key, $seconds, $fresh, $guarded): array {
                $stored = $fresh ? null : $this->stored($key);

                if ($stored !== null) {
                    $request->attributes->set(self::BUILT_AT, $stored['at']);

                    return $stored['data'];
                }

                $startedAt = hrtime(true);
                $data = $guarded();

                try {
                    if ($this->isSlow($startedAt)) {
                        $this->put($key, $data, $seconds);
                    } elseif ($fresh) {
                        $this->cache->forget($key);
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }

                return $data;
            });
        } catch (ReportBuildFailed $exception) {
            throw $exception->getPrevious() ?? $exception;
        } catch (Throwable $exception) {
            // The cache is a shortcut: when it fails, the report is still built.
            report($exception);

            return $build();
        }
    }

    /**
     * Build a report ahead of time, for the site-analytics:warm-reports command, and keep it like remember() does:
     * only when it was slow to build. A report somebody else is building right now is left to them.
     *
     * @param  array<string, mixed>  $filters
     * @param  Closure(): array<string, mixed>  $build
     * @return bool Whether the report is in the cache now.
     */
    public function warm(string $report, AnalyticsPeriod $period, array $filters, Closure $build): bool
    {
        $seconds = (int) config('site-analytics.reports.cache_seconds');

        if ($seconds <= 0) {
            return false;
        }

        $key = $this->key($report, $period, $filters);
        $warm = function () use ($key, $seconds, $build): bool {
            $startedAt = hrtime(true);
            $data = $build();

            if (! $this->isSlow($startedAt)) {
                return false;
            }

            $this->put($key, $data, $seconds + self::WARM_GRACE_SECONDS);

            return true;
        };

        if (! $this->cache->getStore() instanceof LockProvider) {
            return $warm();
        }

        try {
            return $this->cache->getStore()->lock($key.':building', self::LOCK_SECONDS)->block(self::WAIT_SECONDS, $warm);
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function key(string $report, AnalyticsPeriod $period, array $filters): string
    {
        return self::KEY.sha1(serialize([$report, $period->days, $period->startDate->toDateString(), $filters, app()->getLocale()]));
    }

    private function isSlow(int|float $startedAt): bool
    {
        return (hrtime(true) - $startedAt) / 1_000_000 >= (float) config('site-analytics.reports.cache_slower_than', 250);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function put(string $key, array $data, int $seconds): void
    {
        $this->cache->put($key, ['at' => CarbonImmutable::now()->getTimestamp(), 'data' => serialize($data)], $seconds);
    }

    /**
     * Run $build under a lock where the cache store has locks, after waiting for a request that already builds the same report.
     * Past the wait, or without locks, it runs anyway.
     *
     * @param  Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    private function whileNobodyElseBuilds(string $key, Closure $build): array
    {
        if (! $this->cache->getStore() instanceof LockProvider) {
            return $build();
        }

        try {
            return $this->cache->getStore()->lock($key.':building', self::LOCK_SECONDS)->block(self::WAIT_SECONDS, $build);
        } catch (LockTimeoutException) {
            return $build();
        }
    }

    /**
     * @return array{at: CarbonImmutable, data: array<string, mixed>}|null
     */
    private function stored(string $key): ?array
    {
        $stored = $this->cache->get($key);

        if (! is_array($stored) || ! is_int($stored['at'] ?? null) || ! is_string($stored['data'] ?? null)) {
            return null;
        }

        // Kept as a string and read back allowing only the two classes reports are made of, whatever the cache store may unserialize.
        $data = @unserialize($stored['data'], ['allowed_classes' => [Collection::class, stdClass::class]]);

        return is_array($data) && $this->isReportData($data)
            ? ['at' => CarbonImmutable::createFromTimestamp($stored['at'], config('app.timezone')), 'data' => $data]
            : null;
    }

    /**
     * Whether the value holds nothing but scalars, arrays, collections and plain objects: an entry with any other object in it is not ours.
     */
    private function isReportData(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }

        $values = match (true) {
            is_array($value) => $value,
            $value instanceof Collection => $value->all(),
            $value instanceof stdClass => get_object_vars($value),
            default => null,
        };

        if ($values === null) {
            return false;
        }

        foreach ($values as $item) {
            if (! $this->isReportData($item)) {
                return false;
            }
        }

        return true;
    }
}
