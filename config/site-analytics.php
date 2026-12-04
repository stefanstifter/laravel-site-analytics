<?php

return [

    /**
     * Record page views and events at all. Set ANALYTICS_ENABLED=false to switch tracking off, e.g. in tests.
     */
    'enabled' => env('ANALYTICS_ENABLED', true),

    /**
     * Middleware group whose pages are all recorded, e.g. 'web'. Null records only routes using the "site-analytics" middleware.
     * Either way only successful HTML responses to GET requests count; use "exclude" to leave out admin and login pages.
     */
    'track_group' => null,

    /**
     * Paths not recorded as page views, as accepted by $request->is(), e.g. 'dashboard' and 'dashboard/*'. Full URLs work too.
     */
    'exclude' => [],

    /**
     * IP addresses whose page views are not recorded.
     */
    'ignored_ips' => [],

    /**
     * Do not record page views from crawlers and other bots, including requests without a user agent. Events and clicks are never recorded for bots.
     */
    'ignore_robots' => true,

    /**
     * Requests by bots and AI agents, shown on the Agents tab. Recorded at any status, after the response is sent:
     * - "paths": machine-readable files, as path pattern => kind. Added to the package's robots.txt, llms.txt, llms-full.txt,
     *   sitemap and .well-known agent files; ['robots.txt' => false] switches one off, ['docs/*.json' => 'docs'] adds one.
     * - "markdown": responses served as text/markdown, and requests asking for Markdown with Accept: text/markdown or a .md path.
     * - "html_page_views": HTML pages fetched by AI agents. True for coding agents, AI assistants, browser agents, AI search and
     *   AI training; or a list of categories, e.g. add 'search_engine' and 'other_bot' to count every bot's page fetches here.
     * "track" is 'global' to also see requests no route answers (404s), a middleware group such as 'web', or null for routes
     * with the "site-analytics.agents" middleware only. "retention_days" null keeps rows until deleted, like page views.
     * "max_per_minute" is the most rows one IP address can add per minute, so a flood cannot fill the table; null lifts it.
     * The same rules as for page views apply (exclude, ignored_ips, ignore_authenticated), except ignore_robots.
     * Files the web server or a CDN cache serves without Laravel, such as public/robots.txt, cannot be counted.
     *
     * "user_agents" adds to or overrides the package's agent list in resources/agents.php and is checked first:
     * ['pattern' => '/acme-fetcher\//i', 'name' => 'Acme Fetcher', 'operator' => 'Acme', 'category' => 'coding_agent'].
     * Categories: coding_agent, ai_assistant, browser_agent, ai_search, ai_training, search_engine, other_bot.
     * Anything the list names counts as a robot, e.g. Claude Code, Cursor and OpenCode.
     * "ai_referrers" adds referrer hosts or utm_source values to the Overview's AI assistants, e.g. ['chat.example.ai' => 'Example AI'].
     */
    'agents' => [
        'enabled' => env('ANALYTICS_AGENTS', true),
        'track' => 'global',
        'paths' => [],
        'markdown' => true,
        'html_page_views' => true,
        'retention_days' => null,
        'max_per_minute' => 120,
        'user_agents' => [],
        'ai_referrers' => [],
    ],

    /**
     * Clicks on links and buttons, sent by <x-site-analytics::script /> in your layout and shown on the Clicks tab.
     * Mark what to count with data-track-group="Side projects" on a container, or data-track="Hero CTA" on a single link.
     * With "outbound", every link that leaves the site (other hosts, mailto: and tel:) counts too, without markup.
     * The same rules as for page views apply: bots, ignored IPs, excluded paths and, by default, logged-in users are not recorded.
     */
    'clicks' => [
        'enabled' => true,
        'outbound' => true,
        'retention_days' => 365,
    ],

    /**
     * Admin report pages: whether to register them at all, URL prefix, route name prefix and middleware.
     * Access is also checked with the "viewSiteAnalytics" gate, which lets in any logged-in user unless the app defines it:
     * Gate::define('viewSiteAnalytics', fn (User $user) => $user->is_admin);
     */
    'routes' => [
        'enabled' => true,
        'prefix' => 'dashboard/analytics',
        'name' => 'admin.analytics.',
        'middleware' => ['web', 'auth'],
    ],

    /**
     * A report page that took longer than "cache_slower_than" milliseconds to build is kept in the cache for "cache_seconds",
     * so opening it again does not load the database again. The page then says from when its numbers are and offers to refresh them.
     * Reports that build faster always show the latest numbers. Null or 0 seconds never caches.
     */
    'reports' => [
        'cache_seconds' => env('ANALYTICS_REPORT_CACHE_SECONDS', 300),
        'cache_slower_than' => 250,
    ],

    /**
     * Blade component the report pages render in, e.g. 'layouts.app'. It receives a "title" attribute and the page as its slot.
     * Null renders a standalone page. The reports bring their own styles, so the app needs no Tailwind or Flux setup.
     */
    'layout' => null,

    /**
     * How the reports switch to dark mode. 'media' follows the system setting, unless an ancestor has .dark, .light or data-theme="dark|light".
     * 'class' only goes dark when an ancestor has .dark or data-theme="dark", which is how Flux does it.
     */
    'dark_mode' => 'media',

    /**
     * The app's own report tabs, shown after the package's Overview, Searches, Clicks and Agents tabs. Tabs whose route does not exist are skipped.
     * E.g. ['label' => 'Races', 'route' => 'admin.analytics.races'].
     */
    'extra_navigation' => [],

    /**
     * Do not record page views or events for logged-in users (typically the site's own admins).
     */
    'ignore_authenticated' => true,

    /**
     * Searches by the same visitor within this many seconds, whose term extends or shortens the previous one, update that search instead of adding a new one (typing "tra", "trans", "transcon" is one search).
     */
    'search_refine_seconds' => 10,

    /**
     * Page views older than "retention_days" are deleted. Null keeps them until you delete them yourself.
     */
    'page_views' => [
        'retention_days' => null,
    ],

    /**
     * Events older than this many days are deleted, per event name. Names not listed are kept.
     */
    'retention_days' => [
        'search' => 365,
    ],

    /**
     * Chance that recording a page view, event, click or agent request also deletes expired ones, after the response: [hits, out of].
     * Works without a scheduler.
     * If you schedule "site-analytics:prune" instead, set this to [0, 1].
     */
    'prune_lottery' => [1, 100],

    /**
     * Country lookup from a local copy of DB-IP's free IP-to-country database. Visitor IPs never leave the server and are not stored.
     * Download it with "site-analytics:geoip-update" or on the System page. Without the file, no country is recorded.
     * With auto_update, a page view after the database is max_age_days old downloads a new one once the response is sent.
     * Behind a proxy or load balancer, configure TrustProxies, or every visitor gets the proxy's country.
     */
    'geoip' => [
        'database' => storage_path('app/site-analytics/countries.mmdb'),
        'auto_update' => false,
        'max_age_days' => 35,
    ],

];
