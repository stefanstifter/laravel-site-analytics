# Changelog

All notable changes to this package. It follows [Semantic Versioning](https://semver.org); until 1.0, minor versions may break things.

## 0.6.0 - 2026-12-04

### Upgrading

- The PHP namespace is now `StefanStifter\SiteAnalytics`, matching the Composer package `stefanstifter/site-analytics`. In your app, replace `Stifter\SiteAnalytics\` with `StefanStifter\SiteAnalytics\` wherever it is written out: `use` lines for the facade, models, `AnalyticsPeriod` or other classes, and middleware or provider class names in `bootstrap/` or `config/`. One search for `Stifter\SiteAnalytics` in `app`, `bootstrap`, `config`, `database`, `routes`, `resources` and `tests` finds them all. Nothing else changes: the `SiteAnalytics` facade alias, the `site-analytics` and `site-analytics.agents` middleware, the `<x-site-analytics::…>` components, the config file, the routes and the tables keep their names.
- Run `php artisan migrate` for the two new migrations below.

### Added

- `page_views.retention_days` to delete old page views with `site-analytics:prune`, "Prune now" and the prune lottery. `null`, the default, keeps them as before.
- Report pages that take longer than 250 ms to build are kept in the cache for five minutes (`reports.cache_seconds`, `reports.cache_slower_than`; `0` seconds switches it off). A cached page says from when its numbers are and has a Refresh link. Reports that build faster are never cached. The cache takes no locks, so it works with the file and database cache stores as they are, and a report that builds quickly costs one cache read.
- An `analytics_visitor_salts` table for the daily visitor salt. A request reads the salt from the cache once, however many things it records. `cache:clear`, `optimize:clear` or a second server with its own cache no longer turn one visitor into two. Older salts are deleted when a new day starts. Run the migrations; until then the salt lives in the cache as before.
- An index on `analytics_events` (`visitor`, `updated_at`), so recording a search no longer reads every stored search to find the one it continues. Run the migrations.

### Changed

- One IP address can add at most 120 agent request rows per minute (`agents.max_per_minute`, `null` for no limit), so a flood of requests for `.md` paths or `llms.txt` cannot fill the table. Behind a proxy without TrustProxies the limit applies to the whole site. Counting keeps one cache entry per IP address and costs one cache write per recorded request.
- Page views are written after the response is sent, so they add no queries to the page.
- The agent middleware decides what to record after the response is sent too, and resolves the logged-in user only for requests it would record.
- `SiteAnalytics::event()`, `search()` and `click()` never throw into your code. A failing write is reported and the call returns `null`.
- `SiteAnalytics::event()`, `search()` and `click()` record nothing when called from a console command or queue job, where there is no visitor. Before, all such events counted for one phantom visitor.
- The prune lottery deletes expired rows after the response is sent, not during the visitor's request.
- `site-analytics:prune` and "Prune now" report page views too.
- The Searches report counts filters in the database, one row per distinct set of filters, instead of loading every search of the period into PHP, and needs three queries whatever the number of searches. Sorting the terms of a year no longer takes over a second in PHP.
- `composer.json` requires `ext-zlib`, which unpacking the country database has always needed.
- The country database download is streamed to disk instead of held in memory, with a 10 second connect timeout. The automatic update never throws, and no longer reports an error when another update is already running.
- `POST /site-analytics/clicks` no longer runs in the `web` group. It reads an existing session but starts none, so a click by a visitor without a session costs no session write and sets no cookie; such clicks have no `session` hash. Middleware you added to the `web` group no longer runs for this route.
- `POST /site-analytics/clicks` answers 403 to beacons a browser sends from another site (`Sec-Fetch-Site` other than `same-origin`, or a foreign `Origin`).

### Fixed

- A failing page view write (missing table, database down) is reported instead of turning the page into a 500.
- Paths longer than 255 characters are cut instead of failing the write on MySQL.
- A `prune_lottery` of `[0, 0]` no longer throws while recording an event.
- Prefetches by Turbo (`X-Sec-Purpose`), Safari previews (`X-Purpose`) and older Firefox (`X-Moz`) are no page views, like Chrome's `Sec-Purpose` before.
- Downloads (`Content-Disposition: attachment`) are no page views, even when Laravel labels a streamed download as HTML.
- A request for `//other.example/page` is stored as `/other.example/page`, and report links always point to this site. Before, such a path became a link to the other host in the Agents and Clicks reports.
- Agent names and operators from `agents.user_agents` longer than their columns are cut instead of failing the write on MySQL.
- Rolling back the migrations keeps a `page_views` table that holds rows. The first migration leaves an existing table alone, so its rollback could drop a table the package did not create.
- The Searches report compares the result count as a number on PostgreSQL, which rejected the text-to-number comparison.
- Entries with the same count in the report lists have a fixed order: in the Overview by page views and then by name, click groups, links and agents by name. Before, the database decided, and which campaigns made the top ten could change between two page loads.
- Under Octane, an agent request whose write after the response never ran no longer keeps later agent requests from being recorded.
- Requests without a user agent count as bots ("Unknown bot"), not as visitors on a desktop.
- A database that is down while an agent request is written is reported, once per five minutes, instead of being taken for a missing table and swallowed. The pause is kept in the cache, so it also holds under PHP-FPM. A single failed write with the table in place, such as a busy SQLite database, no longer pauses agent recording for five minutes.

## 0.5.0 - 2026-12-01

### Added

- Agents tab: requests for `robots.txt`, `llms.txt`, `llms-full.txt`, sitemaps and `.well-known` agent files at any status, Markdown served or asked for (by `Accept` or `.md`), and HTML pages fetched by AI agents. With stats, requests per day, agents, categories, resources with their statuses, missing files, Markdown, pages and unidentified clients, and drill-down into an agent or category. Run the migrations.
- A global `RecordAgentRequest` middleware that writes after the response is sent, never throws, and stays silent until the new `analytics_agent_requests` table exists. Also available as the `site-analytics.agents` middleware.
- `agents` config: `enabled` (env `ANALYTICS_AGENTS`), `track`, `paths`, `markdown`, `html_page_views` and `retention_days` (null keeps rows like page views). On by default.
- The System page shows agent tracking, static files in `public/` that cannot be counted, and stored agent requests. `site-analytics:prune` and "Prune now" delete expired agent requests.

### Changed

- `site-analytics:prune` and "Prune now" report agent requests too.

## 0.4.1 - 2026-12-01

### Added

- AI assistants on the Overview: visitors who came from ChatGPT, Perplexity, Copilot, Gemini, Claude and other assistants, by referrer, Android app or `utm_source`. Page views recorded before count too. AI referrers get an "AI" badge in the Referrers list. Add more with `agents.ai_referrers`.
- Bots on the Overview, when `ignore_robots` is `false`: bot page views and their share of all page views, by category (coding agents, AI assistants, browser agents, AI search, AI training, search engines, other bots) and by agent.
- A list of AI agents in `resources/agents.php`, each with a name, operator and category. Add or override entries with `agents.user_agents`.

### Changed

- Robot page views store the agent's name in `browser`, e.g. `Claude Code` or `GPTBot`. Bots not in the list get their product and version, e.g. `python-httpx/0.27.0`, and nothing else from the user agent.

### Fixed

- Coding agents whose user agent CrawlerDetect does not know, such as `claude-code/…` and `Cursor/…`, count as robots. Before, their page views, events and clicks were recorded as human visits.

## 0.4.0 - 2026-11-23

### Added

- Local IP-to-country database from DB-IP Lite, downloaded with `site-analytics:geoip-update`. Optional monthly `geoip.auto_update` without cron. `site-analytics:install` offers the first download.
- Page views record the visitor's country in a new `country_code` column (ISO code, e.g. `AT`). The IP is not stored. Run the migrations.
- Countries panel on the Overview, with flags and names in the app locale.
- System page: what is tracked, the country database's state and stored data, with "Update now" and "Prune now" buttons.
- `manageSiteAnalytics` gate for the System page actions. Falls back to `viewSiteAnalytics`.
- Click tracking. `<x-site-analytics::script />` counts clicks on links and buttons inside `data-track-group="…"`, on elements with `data-track`, and on every link to another site, `mailto:` and `tel:` (`clicks.outbound`). Clicks go to a new `analytics_clicks` table. Run the migrations.
- Clicks tab: clicks per day, groups, top links, other sites, devices and each page's click rate, with drill-down into a group or link. The Overview shows a Clicks total, and the System page shows click tracking and stored clicks.
- `SiteAnalytics::click()` to record a click from PHP, e.g. in a redirect route.
- `clicks` config: `enabled`, `outbound` and `retention_days` (365). `site-analytics:prune` and "Prune now" delete expired clicks too.

### Changed

- The package's own tabs are always shown. The `navigation` config is now `extra_navigation` and only lists the app's tabs. Remove Overview and Searches from it.
- The `line-chart` component takes points with `value` and `tooltip`, built by `Reports\DailyChart::build()`. Its points carry `data-chart-value` instead of `data-chart-visitors`.

### Fixed

- Events are no longer recorded for `ignored_ips`, the same as page views.

## 0.3.0 - 2026-11-23

### Added

- Laravel 13 support, tested on PHP 8.2 to 8.5 with Laravel 12 and 13.
- `track_group` config to record every page of a middleware group such as `web`, without route middleware.
- `viewSiteAnalytics` gate guarding the reports. Any logged-in user passes until the app defines it.
- `routes.enabled` config to switch the report pages off and only track.
- `SiteAnalytics` facade: `SiteAnalytics::event()` and `SiteAnalytics::search()` record for the current request.
- `site-analytics:install` and `site-analytics:prune` commands.
- German translations of the reports. Dates follow the app locale.
- `dark_mode` config and `--sa-*` CSS variables to fit the reports into the app's look.
- `table` component for custom report pages.

### Changed

- The Composer package is now `stefanstifter/site-analytics`. The PHP namespace stays `Stifter\SiteAnalytics`.
- The reports no longer need Flux, Livewire or Tailwind. They bring their own scoped stylesheet.
- `layout` defaults to `null`, a standalone page. Set it to your layout component, e.g. `'layouts.app'`, to embed the reports.
- `verified` is no longer in the default route middleware.
- Only successful HTML responses to GET requests are recorded as page views. Redirects, errors, JSON, XML and prefetches are not.

### Removed

- The `analytics` middleware alias. Use `site-analytics`.
- The `livewire/flux` dependency. Drop the `@source` line for this package from your CSS.

## 0.1.0 - 0.2.0

First prototype.
