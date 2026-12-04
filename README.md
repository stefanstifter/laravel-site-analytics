# Site Analytics for Laravel

Privacy-friendly page view and event tracking for Laravel, with report pages that bring their own styles. No cookies, no raw session IDs, no 40 MB JavaScript tracker. Just a middleware and a couple of tables.

- Page views with hashed sessions and a cookie-free daily visitor ID
- Visitor countries from a local IP database. IPs never leave the server and are never stored
- Bots and logged-in users are ignored by default (you know you visit your own site a lot). Count bots apart from visitors if you like, by kind: coding agents, AI assistants, AI crawlers, search engines
- Visitors from ChatGPT, Perplexity, Copilot, Gemini, Claude and other AI assistants, grouped on the Overview
- Which bots and AI agents fetch your robots.txt, llms.txt, sitemaps, `.well-known` files, Markdown and pages, and which of those files they look for in vain
- Click tracking for links and buttons with a 1 KB inline script and two data attributes, plus every link to another site
- Events and search tracking that merges keystrokes into one search
- Overview, Searches, Clicks and Agents reports in English and German, plus room for your own tabs
- A System page that shows what is tracked and keeps the country database up to date

## Installation

Requires PHP 8.2+ and Laravel 12 or 13. No Tailwind, Flux or asset build needed.

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/stefanstifter/laravel-site-analytics" }
]
```

```bash
composer require stefanstifter/site-analytics:^0.5
php artisan site-analytics:install
```

That is the whole setup. It needs no queue worker, no scheduler and no Redis, and runs on shared hosting with SQLite, MySQL or MariaDB and the file or database cache. Where PHP runs as FPM, page views are written after the response has been sent; with CGI or mod_php the write (one cache read, one insert) happens at the end of the request, once the page is out. A failing write is logged and never shown to a visitor.

## Usage

Record every page of the `web` group in `config/site-analytics.php`, keeping admin pages out:

```php
'track_group' => 'web',
'exclude' => ['admin', 'admin/*', 'login'],
```

Or only some routes:

```php
Route::middleware('site-analytics')->group(function () {
    Route::view('/', 'welcome');
});
```

Either way, only successful HTML responses to GET requests count. Redirects, errors, JSON and prefetches don't.

Record events:

```php
use Stifter\SiteAnalytics\Facades\SiteAnalytics;

SiteAnalytics::event('outbound_click', $model, ['url' => $url]);
SiteAnalytics::search('listing', $term, $filters, $resultCount);
```

For clicks on links and buttons, see [Clicks](#clicks).

## Clicks

Find out which of your links and offers people actually click. Add the script to the layout of your public pages, once:

```blade
<x-site-analytics::script />
```

Then mark what to count:

```blade
<section data-track-group="Side projects">
    <a href="https://example.com">AI Agent</a>          {{-- "AI Agent" in "Side projects" --}}
    <button>Request offer</button>                       {{-- buttons count too --}}
</section>

<a href="/contact" data-track="Hero CTA">Get in touch</a> {{-- one link, own label --}}
<a href="/pricing" data-track>See pricing</a>             {{-- one link, labelled by its text --}}
<footer data-track="false">…</footer>                    {{-- never counted --}}
```

Every link and button inside a `data-track-group` counts. Labels are the `data-track` value, the `aria-label` or the visible text, without screen-reader-only text. Links to other sites, `mailto:` and `tel:` count without any markup; set `clicks.outbound` to `false` to count only what you marked. Middle-clicks count, and a click survives the browser leaving the page.

The Clicks tab shows clicks per day, groups, the top links, other sites, devices, and each page's click rate: the share of its visitors who clicked. Click a group or link to see only its clicks.

How it works: one click listener sends `group`, `label`, `href` and the page path with `navigator.sendBeacon` to `POST /site-analytics/clicks`. That route reads an existing session, so logged-in users are known, but starts none and sets no cookie. It has no CSRF check (beacons can't send the token and cached pages would carry stale ones) and is limited to 60 clicks per minute per IP. It is not part of the `web` group, so middleware your app adds to that group does not run for it. Beacons a browser sends from another site are rejected. Bots, `ignored_ips`, `exclude`d pages and, by default, logged-in users are not recorded; logged-in users don't even get the script. Links within your site are stored as paths, so `https://`, `http://` and `www.` variants count as one link. Clicks are kept for `clicks.retention_days` (365).

The script takes your CSP nonce with `nonce="…"`, and uses Vite's nonce when one is set. For clicks the browser can't see, such as a redirect route, record them from PHP:

```php
SiteAnalytics::click('AI Agent', group: 'Side projects', href: $url);
```

## Bots and AI agents

Bots never count as visitors. A bot is anything [CrawlerDetect](https://github.com/JayBizzle/Crawler-Detect) knows, plus the AI agents in [resources/agents.php](resources/agents.php): coding agents such as Claude Code, Cursor, OpenCode, GitHub Copilot and Codex, AI assistants fetching a page for someone (ChatGPT-User, Claude-User, Perplexity-User), AI search and training crawlers (OAI-SearchBot, GPTBot, ClaudeBot) and search engines.

By default their page views are not recorded. Set `ignore_robots` to `false` to count them apart from your visitors: the Overview then shows bot page views and their share of all page views, split into coding agents, AI assistants, browser agents, AI search, AI training, search engines and other bots, and the top bots by name. Bots outside the list are named by their product and version, e.g. `python-httpx/0.27.0`, nothing else from the user agent. Bots name themselves in the user agent, which anyone can fake; the package does not verify them.

Add your own agents, or rename and recategorise the package's, in `agents.user_agents`. They are checked first:

```php
'agents' => [
    'user_agents' => [
        ['pattern' => '/acme-fetcher\//i', 'name' => 'Acme Fetcher', 'operator' => 'Acme', 'category' => 'coding_agent'],
    ],
],
```

The Overview also groups visitors who came from AI assistants, by referrer (`chatgpt.com`, `perplexity.ai`, `copilot.microsoft.com`, `gemini.google.com`, `claude.ai` and others, plus their Android apps) or by `utm_source` (ChatGPT adds `utm_source=chatgpt.com` to links). This works for page views recorded before, too. Many assistant apps send no referrer, so the numbers are a lower bound. Add more in `agents.ai_referrers`, e.g. `['chat.example.ai' => 'Example AI']`.

## Agents

The Agents tab shows which machines read your site the way agents do: who fetches `robots.txt`, `llms.txt`, `llms-full.txt`, sitemaps and `.well-known` agent files (MCP server card, A2A agent card, agent skills, API catalog), who asks for Markdown and gets it or not, and which HTML pages AI agents fetch. It is on by default and needs no setup beyond `php artisan migrate`.

What is recorded, for GET and HEAD requests:

- Requests for the files above, **at any status**. Requests for files your site does not have show up as "Missing files", the hint that agents would use one.
- Markdown: responses served as `text/markdown`, and requests asking for it with `Accept: text/markdown` or a `.md` path, whatever they got. "Asked for Markdown and got HTML" tells you whether building Markdown is worth it. A bare `*/*` does not count.
- HTML pages fetched by AI agents: coding agents, AI assistants, browser agents, AI search and AI training crawlers (`agents.html_page_views`). Set it to a list of categories, e.g. `['coding_agent', 'search_engine', 'other_bot']`, to choose, or `false` to stop.

Each row holds the kind, path, status, format (`markdown`, `html`, `text`, `xml`, `json`, `other`), how Markdown was asked for, the agent's name and category (see [Bots and AI agents](#bots-and-ai-agents)), the host claimed in a `Signature-Agent` header, and the daily visitor hash. No IP, no full user agent, no query string, no session. Browser-like clients are recorded as "unidentified": a person opening `/llms.txt`, or an agent posing as a browser.

How it works: a global middleware only notes the request while it runs. After the response is sent it looks at the path, the `Accept` header, the response's content type and the user agent, and writes matching requests, so none of it slows the response down. A failing write is reported, never thrown. Until the migration has run, nothing is recorded and nothing breaks. `exclude`, `ignored_ips` and `ignore_authenticated` apply, `ignore_robots` does not.

```php
'agents' => [
    'enabled' => env('ANALYTICS_AGENTS', true),
    'track' => 'global',            // or a middleware group such as 'web', or null for the site-analytics.agents middleware only
    'paths' => [                    // added to the defaults
        'robots.txt' => false,      // stop counting one
        'docs/*.json' => 'docs',    // count another, as its own kind
    ],
    'markdown' => true,
    'html_page_views' => true,
    'retention_days' => null,       // kept until deleted, like page views
    'max_per_minute' => 120,        // rows one IP address can add per minute; null for no limit
],
```

`track` must be `'global'` to see requests that no route answers, such as a 404 for `/llms.txt`. Agent requests are kept like page views unless you set `retention_days`; `site-analytics:prune` and "Prune now" honour it.

Known limits:

- **Files the web server serves itself never reach Laravel**, such as Laravel's default `public/robots.txt` or a `public/llms.txt`. The System page and the Agents tab warn about them. To count them, serve them from a route instead, e.g. `Route::get('robots.txt', fn () => response(file_get_contents(resource_path('robots.txt')))->header('Content-Type', 'text/plain'))`, or use your server's access logs.
- **Responses served from a CDN or proxy cache never reach Laravel either**, so the numbers are a lower bound.
- Agents name themselves in the user agent. It is not verified (no IP ranges, reverse DNS or Web Bot Auth signatures); the `Signature-Agent` host is only a claim.

## Countries

Countries are looked up in a local copy of [DB-IP](https://db-ip.com)'s free IP-to-country database (about 8 MB, published monthly, CC BY 4.0). Lookups happen on your server; only the country code is stored.

Get the database with `php artisan site-analytics:geoip-update`, or with the button on the System page. Without it, no country is recorded. To keep it fresh, either:

- schedule the command monthly, or
- set `geoip.auto_update` to `true` if you have no cron, as on most shared hosting. A page view after the database turns 35 days old then downloads a new one after the response is sent. Without PHP-FPM that one request stays open during the download, though its page is already out.

## Reports

Reports live at `/dashboard/analytics`, one menu entry for everything: link to `route('admin.analytics.overview')`. Any logged-in user can see them until you say otherwise:

```php
Gate::define('viewSiteAnalytics', fn (User $user) => $user->is_admin);
```

The System tab shows what is tracked, the country database and the stored data, with buttons to update the database and prune events. Who may click them is up to `manageSiteAnalytics`, which defaults to `viewSiteAnalytics`:

```php
Gate::define('manageSiteAnalytics', fn (User $user) => $user->is_owner);
```

They render as a standalone page. To show them inside your app, set `layout` to a Blade component such as `'layouts.app'` (it gets a `title` and the page as its slot). Set `dark_mode` to `'class'` if your app switches dark mode with a `.dark` class only, as Flux does. Colours are CSS variables, so `.sa { --sa-accent: #e11d48; }` makes them yours.

To add your own tab after Overview, Searches, Clicks and Agents, register a route and add it to `extra_navigation`:

```php
'extra_navigation' => [
    ['label' => 'Races', 'route' => 'admin.analytics.races'],
],
```

Build the page with `<x-site-analytics::layout>` and the `stats`, `stat`, `panel`, `ranked-list`, `bar` and `table` components so it fits in. Tracking only? Set `routes.enabled` to `false`.

Every number is counted from the tables when you open a report. On a large site, see [Optional](#optional) for the report cache.

## Configuration

The usual suspects in `config/site-analytics.php`: `enabled` (env `ANALYTICS_ENABLED`), `track_group`, `exclude`, `ignored_ips`, `ignore_robots`, `agents`, `ignore_authenticated`, `clicks`, plus route, layout, extra navigation, retention and `geoip` settings. Each one is documented in the file.

Expired events, clicks and agent requests are pruned now and then while recording, after the response is sent. Page views are kept until you set `page_views.retention_days`. To prune on a schedule instead, run `site-analytics:prune` daily and set `prune_lottery` to `[0, 1]`.

## Optional

Nothing here is needed on a small site.

**Slow reports on large tables.** A report that takes longer than a quarter of a second to build is kept in your cache for five minutes; the page then says from when its numbers are and has a Refresh link. Faster reports are never cached. Change the times, or switch the cache off with `0`:

```php
'reports' => [
    'cache_seconds' => env('ANALYTICS_REPORT_CACHE_SECONDS', 300),
    'cache_slower_than' => 250,     // milliseconds
],
```

With a scheduler, you can build the reports ahead of time so nobody waits for one. The command skips what is switched off or not migrated, never runs twice at once and caches only what is slow:

```php
Schedule::command('site-analytics:warm-reports')->everyFiveMinutes();
// or less often, with the cache time to match: ->hourly() and ANALYTICS_REPORT_CACHE_SECONDS=3600
```

It builds in the app's language; pass `--locale=de --locale=en` if your users read the reports in several.

**Proxies.** Behind a proxy, load balancer or CDN, configure Laravel's [TrustProxies](https://laravel.com/docs/requests#configuring-trusted-proxies), or every visitor gets the proxy's IP and country. Visitors with the same browser then count as one, `ignored_ips` matches nobody, and the limits per IP address for clicks and agent requests apply to the whole site. The System page shows which IP and country the app sees for you.

**Scheduled jobs instead of doing it while recording.** `site-analytics:prune` daily with `prune_lottery` set to `[0, 1]`, and `site-analytics:geoip-update` monthly.

**Octane.** Nothing to configure. It is covered by tests that simulate a long-running worker, not by a run under Octane itself.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Thanks

This package started life on top of [andreaselia/laravel-analytics](https://github.com/andreaselia/laravel-analytics). It showed the way. Thank you!

## License

MIT
