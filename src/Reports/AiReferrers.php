<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Reports;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Visits people made from AI assistants such as ChatGPT or Perplexity, by referrer host, app referrer or utm_source.
 * Grouped when the report is built, so page views recorded before this existed count too.
 * Many assistant apps send no referrer at all, so the numbers are a lower bound.
 */
final class AiReferrers
{
    /**
     * Referrer hosts, as page views store them (lowercase, without "www."), and the assistant they belong to.
     *
     * @var array<string, string>
     */
    public const HOSTS = [
        'chatgpt.com' => 'ChatGPT',
        'chat.openai.com' => 'ChatGPT',
        'perplexity.ai' => 'Perplexity',
        'copilot.microsoft.com' => 'Copilot',
        'copilot.cloud.microsoft' => 'Copilot',
        'edgeservices.bing.com' => 'Copilot',
        'gemini.google.com' => 'Gemini',
        'bard.google.com' => 'Gemini',
        'claude.ai' => 'Claude',
        'chat.mistral.ai' => 'Le Chat',
        'grok.com' => 'Grok',
        'meta.ai' => 'Meta AI',
        'chat.deepseek.com' => 'DeepSeek',
        'you.com' => 'You.com',
        'phind.com' => 'Phind',
        'duck.ai' => 'Duck.ai',
    ];

    /**
     * Referrers sent by assistant apps, matched by prefix.
     *
     * @var array<string, string>
     */
    public const APPS = [
        'android-app://com.openai.chatgpt' => 'ChatGPT',
        'android-app://ai.perplexity.app.android' => 'Perplexity',
        'android-app://com.anthropic.claude' => 'Claude',
        'android-app://com.google.android.apps.bard' => 'Gemini',
        'android-app://com.microsoft.copilot' => 'Copilot',
    ];

    /**
     * utm_source values assistants add to links, besides the hosts above, compared in lowercase.
     *
     * @var array<string, string>
     */
    public const UTM_SOURCES = [
        'chatgpt' => 'ChatGPT',
        'openai' => 'ChatGPT',
        'perplexity' => 'Perplexity',
        'copilot' => 'Copilot',
        'copilot.com' => 'Copilot',
        'gemini' => 'Gemini',
        'claude' => 'Claude',
        'mistral' => 'Le Chat',
        'grok' => 'Grok',
        'deepseek' => 'DeepSeek',
    ];

    /**
     * The assistant a visit came from, or null for other visits.
     */
    public static function label(?string $source, ?string $utmSource): ?string
    {
        $hosts = self::hosts();
        $source = Str::lower((string) $source);

        if ($source !== '' && isset($hosts[$source])) {
            return $hosts[$source];
        }

        foreach (self::APPS as $prefix => $label) {
            if ($source !== '' && str_starts_with($source, $prefix)) {
                return $label;
            }
        }

        $utmSource = Str::of((string) $utmSource)->trim()->lower()->chopStart('www.')->toString();

        return $utmSource === '' ? null : ($hosts[$utmSource] ?? self::UTM_SOURCES[$utmSource] ?? null);
    }

    /**
     * Visitors and page views per assistant in the period, most visitors first, plus the visitors from any assistant.
     *
     * @return array{visitors: int, assistants: Collection<int, array{label: string, visitors: int, page_views: int, share: int}>}
     */
    public static function forPeriod(AnalyticsPeriod $period): array
    {
        $hosts = array_keys(self::hosts());
        $utmSources = array_values(array_unique([...$hosts, ...array_keys(self::UTM_SOURCES)]));

        $rows = $period->humanPageViews()
            ->where(function (Builder $query) use ($hosts, $utmSources): void {
                $query->whereIn('source', $hosts);

                foreach (array_keys(self::APPS) as $prefix) {
                    $query->orWhere('source', 'like', $prefix.'%');
                }

                $query->orWhereRaw('LOWER(utm_source) IN ('.implode(', ', array_fill(0, count($utmSources), '?')).')', $utmSources);
            })
            ->toBase()
            ->select(['source', 'utm_source'])
            ->selectRaw(AnalyticsPeriod::VISITOR_SQL.' as visitor_key')
            ->selectRaw('COUNT(*) as page_views')
            ->groupBy(['source', 'utm_source'])
            ->groupByRaw(AnalyticsPeriod::VISITOR_SQL)
            ->get()
            ->map(fn (object $row): array => [
                'label' => self::label($row->source, $row->utm_source),
                'visitor' => (string) $row->visitor_key,
                'page_views' => (int) $row->page_views,
            ])
            ->filter(fn (array $row): bool => $row['label'] !== null);

        $assistants = $rows
            ->groupBy('label')
            ->map(fn (Collection $rows, string $label): array => [
                'label' => $label,
                'visitors' => $rows->pluck('visitor')->unique()->count(),
                'page_views' => (int) $rows->sum('page_views'),
            ])
            ->sortBy([['visitors', 'desc'], ['page_views', 'desc'], ['label', 'asc']])
            ->values();

        $top = max(1, (int) $assistants->max('visitors'));

        return [
            'visitors' => $rows->pluck('visitor')->unique()->count(),
            'assistants' => $assistants->map(fn (array $row): array => [...$row, 'share' => (int) round($row['visitors'] / $top * 100)]),
        ];
    }

    /**
     * The package's hosts with the app's "agents.ai_referrers" entries, keyed in lowercase without "www.".
     *
     * @return array<string, string>
     */
    private static function hosts(): array
    {
        $extra = collect(config('site-analytics.agents.ai_referrers', []))
            ->filter(fn (mixed $label, mixed $key): bool => is_string($label) && is_string($key) && $key !== '')
            ->mapWithKeys(fn (string $label, string $key): array => [Str::of($key)->trim()->lower()->chopStart('www.')->toString() => $label])
            ->all();

        return [...self::HOSTS, ...$extra];
    }
}
