<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Console;

use Illuminate\Console\Command;

/**
 * Publishes the config, offers to run the migrations and download the country database, and lists what is left to wire up.
 */
final class InstallCommand extends Command
{
    protected $signature = 'site-analytics:install';

    protected $description = 'Publish the site analytics config, run its migrations and download the country database';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'site-analytics-config']);

        if ($this->confirm('Run the migrations now?', true)) {
            $this->call('migrate');
        }

        if ($this->confirm('Download the country database now? It is about 8 MB, from DB-IP.', true)) {
            $this->call('site-analytics:geoip-update');
        }

        $this->components->info('Site analytics is installed. Next:');
        $this->components->bulletList([
            "Record page views: set 'track_group' => 'web' in config/site-analytics.php, or add ->middleware('site-analytics') to your public routes.",
            "Keep admin and login pages out with 'exclude'.",
            'Count clicks: add <x-site-analytics::script /> to your layout and mark sections with data-track-group="…". Links to other sites count without markup.',
            "Decide who sees the reports: Gate::define('viewSiteAnalytics', fn (\$user) => ...). By default any logged-in user can.",
            'Agents (robots.txt, llms.txt, sitemaps, Markdown) are counted on their own. Files the web server serves from public/, such as robots.txt, never reach Laravel: serve them from a route to count them.',
            'Keep the country database fresh: run site-analytics:geoip-update monthly, or set geoip.auto_update to true.',
            'Open the reports at /'.trim((string) config('site-analytics.routes.prefix'), '/').'. The System tab shows whether everything works.',
        ]);

        return self::SUCCESS;
    }
}
