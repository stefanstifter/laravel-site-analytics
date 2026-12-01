<?php

declare(strict_types=1);

namespace Stifter\SiteAnalytics\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Stifter\SiteAnalytics\AgentRecorder;
use Stifter\SiteAnalytics\Detection\Agent;
use Stifter\SiteAnalytics\Models\AgentRequest;
use Stifter\SiteAnalytics\Reports\AnalyticsPeriod;
use Stifter\SiteAnalytics\Reports\DailyChart;

/**
 * Which bots and AI agents fetch the machine-readable files, Markdown and pages, and what they ask for that does not exist.
 * Every number is aggregated from the agent requests table at query time, always within the period's created_at range.
 */
final class AgentsController
{
    private const LIST_LIMIT = 10;

    /**
     * The value of ?agent= that selects clients with a browser-like user agent, which have no agent name.
     */
    public const UNIDENTIFIED_AGENT = '-';

    public function __construct(private readonly AgentRecorder $recorder) {}

    public function __invoke(Request $request): View
    {
        $period = AnalyticsPeriod::fromRequest($request);
        $agent = $this->stringQuery($request, 'agent');
        $category = $this->stringQuery($request, 'category');
        $tableMissing = $this->recorder->tableIsMissing();

        $shared = [
            'period' => $period->days,
            'agent' => $agent === '' ? null : $agent,
            'category' => array_key_exists($category, Agent::CATEGORIES) || $category === AgentRequest::UNIDENTIFIED ? $category : null,
            'hints' => $this->hints($tableMissing),
            'tableMissing' => $tableMissing,
        ];

        if ($tableMissing) {
            return view('site-analytics::agents', [...$shared, 'hasRequests' => false]);
        }

        $requests = fn (): Builder => AgentRequest::query()
            ->whereBetween('created_at', [$period->startDate, $period->endDate])
            ->when($shared['agent'] === self::UNIDENTIFIED_AGENT, fn (Builder $query) => $query->whereNull('agent'))
            ->when($shared['agent'] !== null && $shared['agent'] !== self::UNIDENTIFIED_AGENT, fn (Builder $query) => $query->where('agent', $shared['agent']))
            ->when($shared['category'] !== null, fn (Builder $query) => $query->where('category', $shared['category']));

        $totals = $requests()->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('COUNT(DISTINCT visitor) as clients')
            ->selectRaw("SUM(CASE WHEN format = 'markdown' AND status BETWEEN 200 AND 299 THEN 1 ELSE 0 END) as markdown_served")
            ->selectRaw("SUM(CASE WHEN via IS NOT NULL AND format <> 'markdown' THEN 1 ELSE 0 END) as markdown_not_served")
            ->selectRaw("SUM(CASE WHEN kind IN ('llms', 'llms_full') THEN 1 ELSE 0 END) as llms")
            ->selectRaw('SUM(CASE WHEN status IN ('.implode(', ', AgentRequest::MISSING_STATUSES).') THEN 1 ELSE 0 END) as missing')
            ->first();

        $days = $this->days($period, $requests());

        return view('site-analytics::agents', [
            ...$shared,
            'hasRequests' => (int) $totals->requests > 0,
            'summary' => [
                'requests' => (int) $totals->requests,
                'clients' => (int) $totals->clients,
                'markdown_served' => (int) $totals->markdown_served,
                'markdown_not_served' => (int) $totals->markdown_not_served,
                'llms' => (int) $totals->llms,
                'missing' => (int) $totals->missing,
            ],
            'days' => $days,
            'chart' => DailyChart::build($days, 'requests', fn (array $day): string => __(':requests requests · :clients clients', [
                'requests' => number_format($day['requests']),
                'clients' => number_format($day['clients']),
            ])),
            'resources' => $this->resources($requests()),
            'agents' => $this->agents($requests()),
            'categories' => $this->categories($requests()),
            'markdownPages' => $this->uris($requests()->where('kind', AgentRequest::MARKDOWN)),
            'markdownVia' => $requests()->where('kind', AgentRequest::MARKDOWN)->whereNotNull('via')->toBase()
                ->select('via')->selectRaw('COUNT(*) as requests')->groupBy('via')->pluck('requests', 'via')->map(fn ($count): int => (int) $count),
            'missingFiles' => $this->uris($requests()->missing()),
            'pages' => $this->uris($requests()->where('kind', AgentRequest::PAGE)),
            'unidentified' => [
                'browser_like' => $requests()->where('category', AgentRequest::UNIDENTIFIED)->count(),
                'bots' => $this->ranked($requests()->where('category', Agent::OTHER_BOT)->toBase()->select('agent as label')->groupBy('agent')),
            ],
        ]);
    }

    /**
     * Requests per kind, with how many got which status, e.g. "12 × 200 · 3 × 404".
     *
     * @param  Builder<AgentRequest>  $requests
     * @return Collection<int, array{key: string, label: string, requests: int, statuses: string, share: int}>
     */
    private function resources(Builder $requests): Collection
    {
        $rows = $requests->toBase()
            ->select(['kind', 'status'])
            ->selectRaw('COUNT(*) as requests')
            ->groupBy(['kind', 'status'])
            ->get()
            ->groupBy('kind')
            ->map(fn (Collection $rows, string $kind): array => [
                'key' => $kind,
                'label' => AgentRequest::kindLabel($kind),
                'requests' => (int) $rows->sum('requests'),
                'statuses' => $rows->sortBy('status')->map(fn (object $row): string => number_format((int) $row->requests).' × '.$row->status)->implode(' · '),
            ])
            ->sortBy([['requests', 'desc'], ['label', 'asc']])
            ->values();

        return $this->withShare($rows);
    }

    /**
     * Requests per agent with its category, most requests first.
     *
     * @param  Builder<AgentRequest>  $requests
     * @return Collection<int, array{key: string, label: string, category: string, category_label: string, requests: int, clients: int, share: int}>
     */
    private function agents(Builder $requests): Collection
    {
        $rows = $requests->toBase()
            ->select(['agent', 'category'])
            ->selectRaw('COUNT(*) as requests, COUNT(DISTINCT visitor) as clients')
            ->groupBy(['agent', 'category'])
            ->orderByDesc('requests')
            ->orderBy('agent')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (object $row): array => [
                'key' => $row->agent ?? self::UNIDENTIFIED_AGENT,
                'label' => $row->agent ?? __('Browser-like clients'),
                'category' => (string) $row->category,
                'category_label' => $this->categoryLabel((string) $row->category),
                'requests' => (int) $row->requests,
                'clients' => (int) $row->clients,
            ]);

        return $this->withShare($rows);
    }

    /**
     * Requests per category, in the order of Agent::CATEGORIES, with each one's share of all requests.
     *
     * @param  Builder<AgentRequest>  $requests
     * @return Collection<int, array{category: string, label: string, requests: int, share: int}>
     */
    private function categories(Builder $requests): Collection
    {
        $counts = $requests->toBase()->select('category')->selectRaw('COUNT(*) as requests')->groupBy('category')->pluck('requests', 'category');
        $total = max(1, (int) $counts->sum());
        $order = [...array_keys(Agent::CATEGORIES), AgentRequest::UNIDENTIFIED];

        return $counts
            ->map(fn ($count, string $category): array => [
                'category' => $category,
                'label' => $this->categoryLabel($category),
                'requests' => (int) $count,
                'share' => (int) round((int) $count / $total * 100),
            ])
            ->sortBy(fn (array $row): int => ($index = array_search($row['category'], $order, true)) === false ? count($order) : (int) $index)
            ->values();
    }

    /**
     * The most requested paths.
     *
     * @param  Builder<AgentRequest>  $requests
     * @return Collection<int, array{label: string, requests: int, clients: int, share: int}>
     */
    private function uris(Builder $requests): Collection
    {
        return $this->ranked($requests->toBase()->select('uri as label')->groupBy('uri'));
    }

    /**
     * @return Collection<int, array{label: string, requests: int, clients: int, share: int}>
     */
    private function ranked(\Illuminate\Database\Query\Builder $query): Collection
    {
        $rows = $query
            ->selectRaw('COUNT(*) as requests, COUNT(DISTINCT visitor) as clients')
            ->orderByDesc('requests')
            ->orderBy('label')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (object $row): array => [
                'label' => (string) $row->label,
                'requests' => (int) $row->requests,
                'clients' => (int) $row->clients,
            ]);

        return $this->withShare($rows);
    }

    /**
     * Requests and distinct clients for every day of the period, oldest first.
     *
     * @param  Builder<AgentRequest>  $requests
     * @return Collection<int, array{date: string, label: string, requests: int, clients: int}>
     */
    private function days(AnalyticsPeriod $period, Builder $requests): Collection
    {
        $rows = $requests->toBase()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as requests, COUNT(DISTINCT visitor) as clients')
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('day');

        return collect(range(0, $period->days - 1))->map(function (int $offset) use ($period, $rows): array {
            $date = $period->startDate->addDays($offset);
            $row = $rows->get($date->toDateString());

            return [
                'date' => $date->toDateString(),
                'label' => $date->locale(app()->getLocale())->translatedFormat(__('M j, Y')),
                'requests' => (int) ($row->requests ?? 0),
                'clients' => (int) ($row->clients ?? 0),
            ];
        });
    }

    /**
     * Why the tab may show less than expected: tracking is off or not global, the table is missing, or files are served statically.
     *
     * @return array<int, string>
     */
    private function hints(bool $tableMissing): array
    {
        $track = config('site-analytics.agents.track', 'global');

        return array_values(array_filter([
            $tableMissing ? __('The agent requests table does not exist yet. Run php artisan migrate.') : null,
            ! config('site-analytics.enabled') || ! config('site-analytics.agents.enabled', true) ? __('Agent tracking is switched off in config/site-analytics.php.') : null,
            $track !== 'global' ? __('Tracking is not global, so requests for missing files that no route answers are not counted.') : null,
            ...array_map(fn (string $file): string => __('public/:file is served by the web server without Laravel, so requests for it are not counted.', ['file' => $file]), AgentRecorder::staticFiles()),
        ]));
    }

    private function categoryLabel(string $category): string
    {
        return $category === AgentRequest::UNIDENTIFIED ? __('Unidentified (browser-like)') : Agent::categoryLabel($category);
    }

    /**
     * Add each row's bar width relative to the row with the most requests.
     *
     * @template T of array{requests: int}
     *
     * @param  Collection<int, T>  $rows
     * @return Collection<int, T&array{share: int}>
     */
    private function withShare(Collection $rows): Collection
    {
        $top = max(1, (int) $rows->max('requests'));

        return $rows->map(fn (array $row): array => [...$row, 'share' => (int) round($row['requests'] / $top * 100)]);
    }

    private function stringQuery(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }
}
