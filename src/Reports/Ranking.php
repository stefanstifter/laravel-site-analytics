<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Reports;

use Illuminate\Support\Collection;

/**
 * What the lists of the report pages share: bar widths, and counts per device type.
 */
final class Ranking
{
    /**
     * @var array<string, string>
     */
    private const DEVICE_LABELS = [
        'desktop' => 'Desktop',
        'phone' => 'Phone',
        'tablet' => 'Tablet',
    ];

    /**
     * Add each row's bar width: its count relative to the largest one.
     *
     * @template T of array<string, mixed>
     *
     * @param  Collection<int, T>  $rows
     * @param  string  $key  The count in each row, e.g. "clicks".
     * @return Collection<int, T&array{share: int}>
     */
    public static function withShare(Collection $rows, string $key): Collection
    {
        $top = max(1, (int) $rows->max($key));

        return $rows->map(fn (array $row): array => [...$row, 'share' => (int) round($row[$key] / $top * 100)]);
    }

    /**
     * Counts per device type, largest first, with each type's share of the total. Devices other than desktop, phone and tablet count as "other".
     *
     * @param  Collection<int, object>  $rows  One row per stored device value, with the count in $key.
     * @param  string  $key  The count in each row, e.g. "visitors".
     * @return Collection<int, array{type: string, label: string, share: int}>
     */
    public static function byDeviceType(Collection $rows, string $key): Collection
    {
        $byType = $rows
            ->groupBy(fn (object $row): string => array_key_exists((string) $row->device, self::DEVICE_LABELS) ? $row->device : 'other')
            ->map(fn (Collection $rows): int => (int) $rows->sum($key));

        $total = max(1, $byType->sum());

        return $byType
            ->map(fn (int $count, string $type): array => [
                'type' => $type,
                'label' => __(self::DEVICE_LABELS[$type] ?? 'Other'),
                $key => $count,
                'share' => (int) round($count / $total * 100),
            ])
            ->sortByDesc($key)
            ->values();
    }
}
