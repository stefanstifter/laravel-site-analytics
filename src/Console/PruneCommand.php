<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Console;

use Illuminate\Console\Command;
use StefanStifter\SiteAnalytics\AgentRecorder;
use StefanStifter\SiteAnalytics\ClickRecorder;
use StefanStifter\SiteAnalytics\EventRecorder;
use StefanStifter\SiteAnalytics\Models\PageView;

/**
 * Deletes events, clicks, agent requests and page views older than their configured retention. Schedule it daily and set prune_lottery to [0, 1] to stop pruning during requests.
 */
final class PruneCommand extends Command
{
    protected $signature = 'site-analytics:prune';

    protected $description = 'Delete analytics events, clicks, agent requests and page views older than their configured retention';

    public function handle(EventRecorder $events, ClickRecorder $clicks, AgentRecorder $agents): int
    {
        $deletedEvents = $events->pruneExpiredEvents();
        $deletedClicks = $clicks->pruneExpired();
        $deletedAgentRequests = $agents->pruneExpired();
        $deletedPageViews = PageView::pruneExpired();

        $this->components->info(sprintf(
            'Deleted %d expired %s, %d expired %s, %d expired %s and %d expired %s.',
            $deletedEvents,
            $deletedEvents === 1 ? 'event' : 'events',
            $deletedClicks,
            $deletedClicks === 1 ? 'click' : 'clicks',
            $deletedAgentRequests,
            $deletedAgentRequests === 1 ? 'agent request' : 'agent requests',
            $deletedPageViews,
            $deletedPageViews === 1 ? 'page view' : 'page views',
        ));

        return self::SUCCESS;
    }
}
