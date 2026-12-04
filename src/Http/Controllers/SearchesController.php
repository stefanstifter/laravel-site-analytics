<?php

namespace Stifter\SiteAnalytics\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Stifter\SiteAnalytics\Models\AnalyticsEvent;
use Stifter\SiteAnalytics\Reports\AnalyticsPeriod;

class SearchesController
{
    private const TERM_LIMIT = 25;

    private const COMBINATION_LIMIT = 15;

    public function __invoke(Request $request): View
    {
        $period = AnalyticsPeriod::fromRequest($request);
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

        return view('site-analytics::searches', [
            'period' => $period->days,
            'summary' => [
                'searches' => $total,
                'searchers' => $searchers,
                'without_results' => $withoutResults,
                'without_results_share' => $total > 0 ? (int) round($withoutResults / $total * 100) : null,
            ],
            'topTerms' => $terms->sortBy([['searches', 'desc'], ['term', 'asc']])->take(self::TERM_LIMIT)->values(),
            'termsWithoutResults' => $terms->where('without_results', '>', 0)->sortBy([['without_results', 'desc'], ['term', 'asc']])->take(self::TERM_LIMIT)->values(),
            'filterUsage' => $filterUsage,
            'combinations' => $combinations,
            'termLimit' => self::TERM_LIMIT,
        ]);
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

        $combinations = collect($combinationCounts)
            ->map(fn (int $count, int|string $label): array => ['label' => (string) $label, 'searches' => $count])
            ->sortBy([['searches', 'desc'], ['label', 'asc']])
            ->take(self::COMBINATION_LIMIT)
            ->values();

        return [$filterUsage, $combinations];
    }

    /**
     * Turn identifiers like "team_4" into "Team 4"; free text such as locations is shown as entered.
     */
    private function label(int|string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[a-z0-9_-]+$/', $value) === 1 ? Str::headline($value) : $value;
    }
}
