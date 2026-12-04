<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Visitor;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Identifies a visitor for one day without cookies: a hash of IP and user agent with a random salt that changes daily.
 * The salt is kept in the database, so clearing the cache or a second server does not turn one visitor into two,
 * with the cache in front of it. Older salts are deleted, after which a stored ID can no longer be linked back to an IP address.
 */
final class VisitorIdentifier
{
    public const TABLE = 'analytics_visitor_salts';

    private const CACHE_HOURS = 24;

    /**
     * @var array<string, string>
     */
    private array $salts = [];

    public function __construct(private readonly Repository $cache) {}

    public function identify(Request $request): string
    {
        return hash('sha256', implode('|', [
            $this->saltFor(CarbonImmutable::now()->toDateString()),
            (string) $request->ip(),
            (string) $request->userAgent(),
        ]));
    }

    private function saltFor(string $day): string
    {
        return $this->salts[$day] ??= $this->cache->remember(
            'site-analytics:visitor-salt:'.$day,
            CarbonImmutable::now()->addHours(self::CACHE_HOURS),
            fn (): string => $this->storedSaltFor($day) ?? Str::random(64),
        );
    }

    /**
     * The day's salt from the database, created by whichever request asks first. Null until the migration has run;
     * the salt then lives in the cache only.
     */
    private function storedSaltFor(string $day): ?string
    {
        try {
            $salts = DB::table(self::TABLE);

            if ($salts->clone()->insertOrIgnore(['day' => $day, 'salt' => Str::random(64)]) > 0) {
                $salts->clone()->where('day', '<', $day)->delete();
            }

            $salt = $salts->where('day', $day)->value('salt');

            return is_string($salt) && $salt !== '' ? $salt : null;
        } catch (Throwable) {
            return null;
        }
    }
}
