<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Support;

use Closure;
use Throwable;

/**
 * Prunes expired rows now and then while recording, per the "prune_lottery" config: [hits, out of].
 * The deleting runs once the response has been sent, and a failure is reported, never thrown.
 */
final class PruneLottery
{
    public static function wins(): bool
    {
        $lottery = config('site-analytics.prune_lottery', [1, 100]);
        [$hits, $outOf] = is_array($lottery) ? [(int) ($lottery[0] ?? 0), (int) ($lottery[1] ?? 1)] : [0, 1];

        return random_int(1, max(1, $outOf)) <= $hits;
    }

    /**
     * Run the prune after the response if the lottery hits.
     *
     * @param  Closure(): mixed  $prune
     */
    public static function draw(Closure $prune): void
    {
        if (! self::wins()) {
            return;
        }

        $pruned = false;

        app()->terminating(function () use ($prune, &$pruned): void {
            if ($pruned) {
                return;
            }

            $pruned = true;

            try {
                $prune();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
