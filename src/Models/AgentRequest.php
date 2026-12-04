<?php

namespace StefanStifter\SiteAnalytics\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use StefanStifter\SiteAnalytics\Database\Factories\AgentRequestFactory;

/**
 * One request for a machine-readable resource (robots.txt, llms.txt, a sitemap, a .well-known file), for Markdown,
 * or for an HTML page by an AI agent. Recorded at any status, so requests for missing files show up too.
 *
 * @property string $kind One of the KINDS, or a kind from the app's "agents.paths".
 * @property string $uri The path, without query string.
 * @property int $status
 * @property string $format markdown, html, text, xml, json or other, from the response's content type.
 * @property string|null $via How Markdown was asked for: "accept" (Accept header) or "extension" (a .md path).
 * @property string|null $agent The agent's name, e.g. "Claude Code", or a bot's product token. Null for browser-like clients.
 * @property string $category One of Agent::CATEGORIES, or "unknown" for browser-like clients.
 * @property string|null $operator
 * @property string|null $signature_agent The host in the Signature-Agent header. Not verified.
 * @property string|null $visitor The daily visitor hash, as for page views.
 * @property string|null $host
 */
class AgentRequest extends Model
{
    /** @use HasFactory<AgentRequestFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const ROBOTS = 'robots';

    public const LLMS = 'llms';

    public const LLMS_FULL = 'llms_full';

    public const SITEMAP = 'sitemap';

    public const MCP_CARD = 'mcp_card';

    public const AGENT_CARD = 'agent_card';

    public const SKILLS = 'skills';

    public const API_CATALOG = 'api_catalog';

    public const MARKDOWN = 'markdown';

    public const PAGE = 'page';

    /**
     * The package's kinds with their labels.
     *
     * @var array<string, string>
     */
    public const KINDS = [
        self::ROBOTS => 'robots.txt',
        self::LLMS => 'llms.txt',
        self::LLMS_FULL => 'llms-full.txt',
        self::SITEMAP => 'Sitemap',
        self::MCP_CARD => 'MCP server card',
        self::AGENT_CARD => 'A2A agent card',
        self::SKILLS => 'Agent skills',
        self::API_CATALOG => 'API catalog',
        self::MARKDOWN => 'Markdown',
        self::PAGE => 'HTML pages',
    ];

    /**
     * The category of clients with a browser-like user agent: a person, or an agent posing as a browser.
     */
    public const UNIDENTIFIED = 'unknown';

    /**
     * Statuses that mean the file does not exist.
     *
     * @var array<int, int>
     */
    public const MISSING_STATUSES = [404, 410];

    protected $table = 'analytics_agent_requests';

    protected $fillable = [
        'kind',
        'uri',
        'status',
        'format',
        'via',
        'agent',
        'category',
        'operator',
        'signature_agent',
        'visitor',
        'host',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'integer',
        ];
    }

    /**
     * Requests for files that do not exist.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMissing(Builder $query): void
    {
        $query->whereIn('status', self::MISSING_STATUSES);
    }

    /**
     * The label of a kind, e.g. "llms.txt". Custom kinds are shown as configured.
     */
    public static function kindLabel(string $kind): string
    {
        return isset(self::KINDS[$kind]) ? __(self::KINDS[$kind]) : $kind;
    }

    protected static function newFactory(): AgentRequestFactory
    {
        return AgentRequestFactory::new();
    }
}
