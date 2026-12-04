<?php

namespace Stifter\SiteAnalytics\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Stifter\SiteAnalytics\Models\AnalyticsEvent;
use Stifter\SiteAnalytics\Reports\AnalyticsPeriod;
use Stifter\SiteAnalytics\Reports\ReportCache;

class SearchesController
{
    private const TERM_LIMIT = 25;

    private const COMBINATION_LIMIT = 15;

    /**
     * Labels already worked out for this page: the same few filter names and values come up in every set of filters.
     *
     * @var array<string, string>
     */
    private array $labels = [];

    public function __construct(private readonly ReportCache $cache) {}

    public function __invoke(Request $request): View
    {
        $period = AnalyticsPeriod::fromRequest($request);

        return view('site-analytics::searches', $this->cache->remember($request, 'searches', $period, [], fn (): array => $this->report($period)));
    }

    /**
     * Build the numbers of a period ahead of time, as site-analytics:warm-reports does.
     */
    public function warm(AnalyticsPeriod $period): bool
    {
        return $this->cache->warm('searches', $period, [], fn (): array => $this->report($period));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(AnalyticsPeriod $period): array
    {
        $searches = fn (): Builder => AnalyticsEvent::query()
            ->where('name', AnalyticsEvent::SEARCH)
            ->whereBetween('created_at', [$period->startDate, $period->endDate]);

        $query = $searches()->getQuery();
        $grammar = $query->getGrammar();
        $termSql = 'LOWER('.$grammar->wrap('properties->term').')';
        // PostgreSQL reads JSON values as text and does not compare text with a number, so the count is cast there.
        $resultsSql = $query->getConnection()->getDriverName() === 'pgsql'
            ? '('.$grammar->wrap('properties->results').')::numeric'
            : $grammar->wrap('properties->results');
        $withoutResultsSql = 'SUM(CASE WHEN '.$resultsSql.' = 0 THEN 1 ELSE 0 END)';

        // One pass groups the searches by term, the empty term included, so the totals need no pass of their own.
        $groups = $searches()
            ->selectRaw($termSql.' as term')
            ->selectRaw('COUNT(*) as searches')
            ->selectRaw('COUNT(DISTINCT '.AnalyticsPeriod::VISITOR_SQL.') as searchers')
            ->selectRaw($withoutResultsSql.' as without_results')
            ->groupByRaw($termSql)
            ->toBase()
            ->get();

        $terms = $groups->filter(fn (object $row): bool => $row->term !== null && $row->term !== '')->values();
        $total = (int) $groups->sum('searches');
        $withoutResults = (int) $groups->sum('without_results');
        $searchers = (int) $searches()->selectRaw('COUNT(DISTINCT '.AnalyticsPeriod::VISITOR_SQL.') as total')->toBase()->value('total');

        [$filterUsage, $combinations] = $this->filterStatistics($searches(), $grammar->wrap('properties->filters'));

        return [
            'period' => $period->days,
            'summary' => [
                'searches' => $total,
                'searchers' => $searchers,
                'without_results' => $withoutResults,
                'without_results_share' => $total > 0 ? (int) round($withoutResults / $total * 100) : null,
            ],
            'topTerms' => $this->top($terms, 'searches'),
            'termsWithoutResults' => $this->top($terms->where('without_results', '>', 0), 'without_results'),
            'filterUsage' => $filterUsage,
            'combinations' => $combinations,
            'termLimit' => self::TERM_LIMIT,
        ];
    }

    /**
     * Count how often each filter value and each combination of filters was used. The database groups the searches by their filters,
     * so only one row per distinct set of filters is read, in the order the sets were first used.
     *
     * @param  Builder<AnalyticsEvent>  $searches
     * @param  string  $filtersSql  The SQL expression for the filters of a search, as JSON text.
     * @return array{0: Collection<string, array{label: string, total: int, values: Collection<int, array{label: string, searches: int, share: int}>}>, 1: Collection<int, array{label: string, searches: int}>}
     */
    private function filterStatistics(Builder $searches, string $filtersSql): array
    {
        $valueCounts = [];
        $combinationCounts = [];

        $rows = $searches
            ->selectRaw($filtersSql.' as filters')
            ->selectRaw('COUNT(*) as searches')
            ->selectRaw('MIN(id) as first_id')
            ->groupByRaw($filtersSql)
            ->orderBy('first_id')
            ->toBase()
            ->cursor();

        foreach ($rows as $row) {
            $filters = is_string($row->filters) ? json_decode($row->filters, true) : null;
            $count = (int) $row->searches;

            if (! is_array($filters) || $filters === []) {
                continue;
            }

            foreach ($filters as $name => $value) {
                $valueCounts[$name][$value] = ($valueCounts[$name][$value] ?? 0) + $count;
            }

            $combination = collect($filters)
                ->map(fn (int|string $value, int|string $name): string => $this->label($name).': '.$this->label($value))
                ->implode(' · ');
            $combinationCounts[$combination] = ($combinationCounts[$combination] ?? 0) + $count;
        }

        $filterUsage = collect($valueCounts)
            ->map(function (array $values, int|string $name): array {
                $total = array_sum($values);

                return [
                    'label' => $this->label($name),
                    'total' => $total,
                    'values' => collect($values)
                        ->map(fn (int $count, int|string $value): array => [
                            'label' => $this->label($value),
                            'searches' => $count,
                            'share' => (int) round($count / $total * 100),
                        ])
                        ->sortByDesc('searches')
                        ->values(),
                ];
            })
            ->sortByDesc('total');

        $combinations = [];

        foreach ($combinationCounts as $label => $count) {
            $combinations[] = ['label' => (string) $label, 'searches' => $count];
        }

        usort($combinations, fn (array $a, array $b): int => [$b['searches'], $a['label']] <=> [$a['searches'], $b['label']]);
        $combinations = collect(array_slice($combinations, 0, self::COMBINATION_LIMIT));

        return [$filterUsage, $combinations];
    }

    /**
     * The terms with the highest count, ties by term. Sorted with usort: a collection's sortBy with two keys takes
     * most of a second for the terms of a year.
     *
     * @param  Collection<int, object>  $terms
     * @return Collection<int, object>
     */
    private function top(Collection $terms, string $key): Collection
    {
        $terms = $terms->all();

        usort($terms, fn (object $a, object $b): int => [$b->{$key}, $a->term] <=> [$a->{$key}, $b->term]);

        return collect(array_slice($terms, 0, self::TERM_LIMIT));
    }

    /**
     * Turn identifiers like "team_4" into "Team 4"; free text such as locations is shown as entered.
     */
    private function label(int|string $value): string
    {
        $value = (string) $value;

        return $this->labels[$value] ??= preg_match('/^[a-z0-9_-]+$/', $value) === 1 ? Str::headline($value) : $value;
    }
}
