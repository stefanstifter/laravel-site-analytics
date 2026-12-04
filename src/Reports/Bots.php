<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Reports;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use StefanStifter\SiteAnalytics\Detection\Agent;
use StefanStifter\SiteAnalytics\Detection\AgentCatalog;
use StefanStifter\SiteAnalytics\Models\PageView;

/**
 * Page views by bots and AI agents, per category and agent. They are recorded with device "robot" when ignore_robots is off,
 * and the agent's name in the browser column. Robot page views from before 0.4.1 carry a browser name and count as unidentified.
 */
final class Bots
{
    private const LIST_LIMIT = 10;

    /**
     * Browser names robot page views were recorded with before agents were named.
     */
    private const LEGACY_NAMES = ['Chrome', 'Safari', 'Firefox', 'Edge', 'Other'];

    /**
     * @return array{page_views: int, categories: Collection<int, array{category: string, label: string, page_views: int, share: int}>, agents: Collection<int, array{name: string, category: string, category_label: string, page_views: int, share: int}>}
     */
    public static function forPeriod(AnalyticsPeriod $period): array
    {
        $byAgent = PageView::query()
            ->whereBetween('created_at', [$period->startDate, $period->endDate])
            ->where('device', 'robot')
            ->toBase()
            ->select('browser')
            ->selectRaw('COUNT(*) as page_views')
            ->groupBy('browser')
            ->get()
            ->map(fn (object $row): array => [...self::describe($row->browser), 'page_views' => (int) $row->page_views])
            ->groupBy('name')
            ->map(fn (Collection $rows): array => [...$rows->first(), 'page_views' => (int) $rows->sum('page_views')])
            ->sortBy([['page_views', 'desc'], ['name', 'asc']])
            ->values();

        $total = (int) $byAgent->sum('page_views');

        $categories = $byAgent
            ->groupBy('category')
            ->map(fn (Collection $rows, string $category): array => [
                'category' => $category,
                'label' => Agent::categoryLabel($category),
                'page_views' => (int) $rows->sum('page_views'),
                'share' => $total > 0 ? (int) round($rows->sum('page_views') / $total * 100) : 0,
            ])
            ->sortBy(fn (array $row): int => (int) array_search($row['category'], array_keys(Agent::CATEGORIES), true))
            ->values();

        $top = max(1, (int) $byAgent->max('page_views'));

        return [
            'page_views' => $total,
            'categories' => $categories,
            'agents' => $byAgent->take(self::LIST_LIMIT)->map(fn (array $row): array => [
                ...$row,
                'category_label' => Agent::categoryLabel($row['category']),
                'share' => (int) round($row['page_views'] / $top * 100),
            ]),
        ];
    }

    /**
     * The name and category a stored browser value stands for. Bots outside the catalogue are grouped by product, without version.
     *
     * @return array{name: string, category: string}
     */
    private static function describe(?string $browser): array
    {
        if ($browser === null || $browser === '' || in_array($browser, self::LEGACY_NAMES, true)) {
            return ['name' => __('Unidentified bots'), 'category' => Agent::OTHER_BOT];
        }

        $agent = AgentCatalog::named($browser);

        return [
            'name' => $agent->category === Agent::OTHER_BOT ? Str::before($agent->name, '/') : $agent->name,
            'category' => $agent->category,
        ];
    }
}
