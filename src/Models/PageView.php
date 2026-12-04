<?php

namespace StefanStifter\SiteAnalytics\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use StefanStifter\SiteAnalytics\Database\Factories\PageViewFactory;

/**
 * One recorded page view. The legacy "country" column holds names recorded before 0.4 and is no longer filled.
 *
 * @property string $uri
 * @property string|null $session
 * @property string|null $visitor
 * @property string|null $source
 * @property string|null $country_code ISO 3166-1 alpha-2, e.g. "AT"
 * @property string|null $browser Chrome, Safari, Firefox, Edge or Other. For robots, the agent's name, e.g. "Claude Code" or "python-httpx/0.27.0".
 * @property string|null $device
 * @property string|null $host
 */
class PageView extends Model
{
    /** @use HasFactory<PageViewFactory> */
    use HasFactory;

    protected $fillable = [
        'uri',
        'session',
        'visitor',
        'source',
        'country_code',
        'browser',
        'device',
        'host',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
    ];

    /**
     * Delete page views older than page_views.retention_days. Null, the default, keeps them.
     */
    public static function pruneExpired(): int
    {
        $days = config('site-analytics.page_views.retention_days');

        if (! is_numeric($days) || (int) $days < 1) {
            return 0;
        }

        return self::query()->where('created_at', '<', CarbonImmutable::now()->subDays((int) $days))->delete();
    }

    protected static function newFactory(): PageViewFactory
    {
        return PageViewFactory::new();
    }
}
