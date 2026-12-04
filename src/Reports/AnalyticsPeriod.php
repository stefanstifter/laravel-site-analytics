<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Reports;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use StefanStifter\SiteAnalytics\Models\PageView;

/**
 * The selectable reporting window for the admin analytics pages, ending today.
 */
final class AnalyticsPeriod
{
    /**
     * @var array<int, string>
     */
    public const OPTIONS = [
        7 => 'Last 7 days',
        30 => 'Last 30 days',
        365 => 'Last 12 months',
    ];

    public const DEFAULT_DAYS = 30;

    /**
     * SQL expression identifying a visitor: the daily visitor hash, falling back to the session for page views recorded before visitor IDs existed.
     */
    public const VISITOR_SQL = 'COALESCE(visitor, session)';

    public function __construct(
        public readonly int $days,
        public readonly CarbonImmutable $startDate,
        public readonly CarbonImmutable $endDate,
    ) {}

    /**
     * The period options with translated labels, keyed by number of days.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return array_map(fn (string $label): string => __($label), self::OPTIONS);
    }

    public static function fromRequest(Request $request): self
    {
        $days = (int) $request->input('period', self::DEFAULT_DAYS);

        return self::ofDays(array_key_exists($days, self::OPTIONS) ? $days : self::DEFAULT_DAYS);
    }

    /**
     * The period of the given number of days that ends today.
     */
    public static function ofDays(int $days): self
    {
        $today = CarbonImmutable::today();

        return new self($days, $today->subDays($days - 1)->startOfDay(), $today->endOfDay());
    }

    /**
     * A query parameter that filters a report, or an empty string when it is missing or not a string.
     */
    public static function filter(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    /**
     * One entry for every day of the period, oldest first: the date, its label and what $values returns for it.
     *
     * @template T of array<string, mixed>
     *
     * @param  Closure(string): T  $values  Receives the date as Y-m-d.
     * @return Collection<int, T&array{date: string, label: string}>
     */
    public function eachDay(Closure $values): Collection
    {
        return collect(range(0, $this->days - 1))->map(function (int $offset) use ($values): array {
            $date = $this->startDate->addDays($offset);

            return [
                'date' => $date->toDateString(),
                'label' => $date->locale(app()->getLocale())->translatedFormat(__('M j, Y')),
                ...$values($date->toDateString()),
            ];
        });
    }

    /**
     * Page views in the period, without crawler traffic recorded before robots were excluded at tracking time.
     *
     * @return Builder<PageView>
     */
    public function humanPageViews(): Builder
    {
        return PageView::query()
            ->whereBetween('created_at', [$this->startDate, $this->endDate])
            ->where(fn (Builder $query) => $query->whereNull('device')->orWhere('device', '!=', 'robot'));
    }
}
