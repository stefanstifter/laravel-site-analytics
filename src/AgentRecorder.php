<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use StefanStifter\SiteAnalytics\Detection\Agent;
use StefanStifter\SiteAnalytics\Detection\UserAgent;
use StefanStifter\SiteAnalytics\Models\AgentRequest;
use StefanStifter\SiteAnalytics\Support\Page;
use StefanStifter\SiteAnalytics\Support\PruneLottery;
use StefanStifter\SiteAnalytics\Visitor\VisitorIdentifier;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records requests for machine-readable files, for Markdown and, optionally, HTML pages fetched by AI agents.
 * While the request runs it only notes the request and response; deciding and writing happen after the response is sent,
 * and nothing here ever throws into the request. Without the table (migrations not run yet) it stays silent.
 */
final class AgentRecorder
{
    /**
     * The package's path patterns, matched with Str::is() against the path without leading slash, and their kind.
     *
     * @var array<string, string>
     */
    public const DEFAULT_PATHS = [
        'robots.txt' => AgentRequest::ROBOTS,
        'llms.txt' => AgentRequest::LLMS,
        '*/llms.txt' => AgentRequest::LLMS,
        'llms-full.txt' => AgentRequest::LLMS_FULL,
        '*/llms-full.txt' => AgentRequest::LLMS_FULL,
        'sitemap.xml' => AgentRequest::SITEMAP,
        'sitemap*.xml' => AgentRequest::SITEMAP,
        'sitemaps/*' => AgentRequest::SITEMAP,
        '.well-known/mcp*' => AgentRequest::MCP_CARD,
        '.well-known/agent-card.json' => AgentRequest::AGENT_CARD,
        '.well-known/agent.json' => AgentRequest::AGENT_CARD,
        '.well-known/skills/*' => AgentRequest::SKILLS,
        '.well-known/agent-skills/*' => AgentRequest::SKILLS,
        '.well-known/api-catalog' => AgentRequest::API_CATALOG,
    ];

    /**
     * Request attribute that keeps a request from being recorded twice, e.g. by the global middleware and a route alias.
     */
    private const RECORDED = 'site-analytics.agent-request';

    /**
     * Files sites often keep in public/, where the web server serves them without Laravel.
     */
    private const STATIC_FILES = ['robots.txt', 'llms.txt', 'llms-full.txt', 'sitemap.xml'];

    private const AGENT_LENGTH = 100;

    private const OPERATOR_LENGTH = 50;

    private const MARKDOWN_TYPES = ['text/markdown', 'text/x-markdown'];

    /**
     * After a write failed (table missing, database down), how long to skip writes before trying again.
     */
    private const PAUSE_SECONDS = 300;

    /**
     * Cache key that keeps the pause across requests and workers.
     */
    private const PAUSED = 'site-analytics:agent-writes-paused';

    /**
     * Cache key prefix of the rows an IP address added in a minute, and how long a counter runs.
     */
    private const COUNTER = 'site-analytics:agent-requests:';

    private const COUNTER_SECONDS = 60;

    private ?int $pausedAt = null;

    /**
     * Requests waiting to be written once the response has been sent.
     *
     * @var array<int, array{0: Request, 1: Response}>
     */
    private array $pending = [];

    public function __construct(private readonly VisitorIdentifier $visitorIdentifier) {}

    /**
     * Record the request after the response is sent, if it is one the Agents tab counts.
     */
    public function recordAfterResponse(Request $request, Response $response): void
    {
        if ($request->attributes->getBoolean(self::RECORDED)) {
            return;
        }

        $request->attributes->set(self::RECORDED, true);

        if (! $this->isEnabled() || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        // Registered for every request: under Octane this object outlives the application the callback belongs to,
        // so a queue left over from a request whose callback never ran must not keep later ones from being written.
        $this->pending[] = [$request, $response];
        app()->terminating(fn () => $this->storePending());
    }

    /**
     * Write the rows of the requests handled so far. Runs once the response has been sent.
     */
    public function storePending(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$request, $response]) {
            try {
                $attributes = $this->attributes($request, $response);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($attributes !== null) {
                $this->store($request, $attributes);
            }
        }
    }

    /**
     * What to store for this request, or null if it is not recorded.
     *
     * @return array<string, string|int|null>|null
     */
    public function attributes(Request $request, Response $response): ?array
    {
        if (! $this->isEnabled() || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $path = $request->decodedPath();
        $format = $this->format($response);
        $via = $this->markdownAskedVia($request, $path);
        $userAgent = UserAgent::fromRequest($request);

        $kind = $this->kindForPath($path) ?? match (true) {
            ! config('site-analytics.agents.markdown', true) => null,
            $format === 'markdown', $via !== null => AgentRequest::MARKDOWN,
            default => null,
        } ?? ($this->isAgentPage($request, $response, $format, $userAgent) ? AgentRequest::PAGE : null);

        if ($kind === null || $this->isIgnored($request)) {
            return null;
        }

        $agent = $userAgent->agent();

        return [
            'kind' => mb_substr($kind, 0, 20),
            'uri' => Page::path($request),
            'status' => $response->getStatusCode(),
            'format' => $format,
            'via' => $via,
            'agent' => $agent === null ? null : mb_substr($agent->name, 0, self::AGENT_LENGTH),
            'category' => $agent->category ?? AgentRequest::UNIDENTIFIED,
            'operator' => $agent?->operator === null ? null : mb_substr($agent->operator, 0, self::OPERATOR_LENGTH),
            'signature_agent' => $this->signatureAgent($request),
            'host' => $request->getHost(),
        ];
    }

    /**
     * Write the row. Failures are reported, never thrown; a missing table is not even reported.
     * Without the table or the database, writes pause for a while, so a database that is down is reported once and not tried on every request.
     *
     * @param  array<string, string|int|null>  $attributes
     */
    public function store(Request $request, array $attributes): ?AgentRequest
    {
        if ($this->isPaused()) {
            return null;
        }

        try {
            if ($this->isOverLimit($request)) {
                return null;
            }

            $agentRequest = AgentRequest::query()->create([
                ...$attributes,
                'visitor' => $this->visitorIdentifier->identify($request),
            ]);
        } catch (Throwable $exception) {
            $tableExists = $this->tableExists();

            if ($tableExists !== false) {
                report($exception);
            }

            // A write that fails although the table is there, such as a busy SQLite database, says nothing about the next one.
            if ($tableExists !== true) {
                $this->pause();
            }

            return null;
        }

        PruneLottery::draw(fn (): int => $this->pruneExpired());

        return $agentRequest;
    }

    /**
     * Whether this IP address has used up "agents.max_per_minute", so a flood of requests cannot fill the table.
     * It applies to every recorded request, since a client is free to send a known bot's user agent.
     * Counted on one cache key per IP address that ends a minute after its first request. The key is reused, never one per minute:
     * the file and database cache stores only remove an expired entry when it is read again.
     */
    private function isOverLimit(Request $request): bool
    {
        $limit = config('site-analytics.agents.max_per_minute', 120);

        if (! is_numeric($limit) || (int) $limit < 1) {
            return false;
        }

        $key = self::COUNTER.sha1((string) $request->ip());

        if (Cache::add($key, 1, self::COUNTER_SECONDS)) {
            return false;
        }

        $count = Cache::increment($key);

        // The key ended between the two calls: stores then count nothing (false) or start a counter without an end (1).
        if (! is_int($count) || $count <= 1) {
            Cache::put($key, 1, self::COUNTER_SECONDS);

            return false;
        }

        return $count > (int) $limit;
    }

    /**
     * Delete agent requests older than agents.retention_days. Null keeps them, like page views.
     */
    public function pruneExpired(): int
    {
        $days = config('site-analytics.agents.retention_days');

        if ($days === null || $this->tableIsMissing()) {
            return 0;
        }

        return AgentRequest::query()->where('created_at', '<', CarbonImmutable::now()->subDays((int) $days))->delete();
    }

    /**
     * The package's path patterns with the app's "agents.paths" merged over them. A pattern set to false is dropped.
     *
     * @return array<string, string>
     */
    public static function paths(): array
    {
        $paths = config('site-analytics.agents.paths', []);

        return array_filter(
            [...self::DEFAULT_PATHS, ...(is_array($paths) ? $paths : [])],
            fn (mixed $kind, mixed $pattern): bool => is_string($kind) && $kind !== '' && is_string($pattern) && $pattern !== '',
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public function kindForPath(string $path): ?string
    {
        $path = ltrim($path, '/');

        foreach (self::paths() as $pattern => $kind) {
            if (Str::is(ltrim($pattern, '/'), $path)) {
                return $kind;
            }
        }

        return null;
    }

    private function isEnabled(): bool
    {
        return config('site-analytics.enabled') && config('site-analytics.agents.enabled', true);
    }

    /**
     * The same rules as for page views, apart from ignore_robots: recording bots is the point.
     * Asked only for requests that would be recorded, so no other request resolves the user.
     */
    private function isIgnored(Request $request): bool
    {
        return in_array($request->ip(), config('site-analytics.ignored_ips', []), true)
            || Page::isExcluded($request)
            || (config('site-analytics.ignore_authenticated') && $request->hasSession() && $request->user() !== null);
    }

    /**
     * How the request asked for Markdown: "extension" for a .md path, "accept" for text/markdown in the Accept header
     * with a quality above zero. A bare *\/* asks for nothing in particular.
     */
    private function markdownAskedVia(Request $request, string $path): ?string
    {
        if (str_ends_with(strtolower($path), '.md')) {
            return 'extension';
        }

        foreach (explode(',', (string) $request->headers->get('Accept')) as $range) {
            $parts = array_map('trim', explode(';', strtolower($range)));

            if (! in_array($parts[0], self::MARKDOWN_TYPES, true)) {
                continue;
            }

            foreach (array_slice($parts, 1) as $parameter) {
                if (str_starts_with($parameter, 'q=') && (float) substr($parameter, 2) <= 0) {
                    continue 2;
                }
            }

            return 'accept';
        }

        return null;
    }

    private function format(Response $response): string
    {
        $type = strtolower((string) $response->headers->get('Content-Type'));

        return match (true) {
            Str::contains($type, self::MARKDOWN_TYPES) => 'markdown',
            str_contains($type, 'html') => 'html',
            str_contains($type, 'json') => 'json',
            str_contains($type, 'xml') => 'xml',
            str_starts_with($type, 'text/') => 'text',
            default => 'other',
        };
    }

    /**
     * A successful HTML page, not prefetched, fetched by an agent of a category "agents.html_page_views" covers.
     */
    private function isAgentPage(Request $request, Response $response, string $format, UserAgent $userAgent): bool
    {
        $setting = config('site-analytics.agents.html_page_views', true);
        $categories = $setting === true ? Agent::AI_CATEGORIES : (is_array($setting) ? $setting : []);

        return $categories !== []
            && $format === 'html'
            && $response->isSuccessful()
            && ! Page::isDownload($response)
            && ! Page::isPrefetch($request)
            && in_array($userAgent->agent()?->category, $categories, true);
    }

    /**
     * The host in the Signature-Agent header (Web Bot Auth), e.g. "chatgpt.com". Only a claim: the signature is not verified.
     */
    private function signatureAgent(Request $request): ?string
    {
        $value = trim((string) $request->headers->get('Signature-Agent'), " \t\"");

        if ($value === '') {
            return null;
        }

        $host = str_contains($value, '://') ? parse_url($value, PHP_URL_HOST) : strtok($value, '/');
        $host = strtolower((string) preg_replace('/[^A-Za-z0-9.\-]/', '', (string) $host));

        return $host === '' ? null : substr($host, 0, 100);
    }

    /**
     * Files in public/ the web server answers without Laravel, so requests for them cannot be counted.
     *
     * @return array<int, string>
     */
    public static function staticFiles(): array
    {
        return array_values(array_filter(self::STATIC_FILES, fn (string $file): bool => is_file(public_path($file))));
    }

    /**
     * Whether the table cannot be used: it does not exist, or the database cannot be asked.
     */
    public function tableIsMissing(): bool
    {
        return $this->tableExists() !== true;
    }

    /**
     * Null when the database cannot be asked, e.g. because the connection is down.
     */
    private function tableExists(): ?bool
    {
        try {
            return Schema::hasTable((new AgentRequest)->getTable());
        } catch (Throwable) {
            return null;
        }
    }

    private function isPaused(): bool
    {
        if ($this->pausedAt !== null && Carbon::now()->getTimestamp() - $this->pausedAt < self::PAUSE_SECONDS) {
            return true;
        }

        try {
            return (bool) Cache::get(self::PAUSED, false);
        } catch (Throwable) {
            return false;
        }
    }

    private function pause(): void
    {
        $this->pausedAt = Carbon::now()->getTimestamp();

        try {
            Cache::put(self::PAUSED, true, self::PAUSE_SECONDS);
        } catch (Throwable) {
            // The pause still holds for this worker.
        }
    }
}
