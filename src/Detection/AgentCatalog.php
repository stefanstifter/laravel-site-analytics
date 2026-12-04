<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Detection;

use Illuminate\Container\Container;
use Jaybizzle\CrawlerDetect\CrawlerDetect;

/**
 * Names the bot or AI agent behind a user agent: first the app's "agents.user_agents" entries, then the package's
 * list in resources/agents.php, then any other bot CrawlerDetect knows, by its product token. Browsers give null.
 * A request without a user agent is a bot too: browsers always send one.
 */
final class AgentCatalog
{
    /**
     * Longest product token kept for bots that are not in the catalogue.
     */
    public const TOKEN_LENGTH = 100;

    /**
     * The name of bots that give none: no user agent at all, or one without a product token.
     */
    public const UNKNOWN = 'Unknown bot';

    /**
     * @var array<int, array{pattern: string, name: string, operator: string|null, category: string}>|null
     */
    private static ?array $packageEntries = null;

    private static ?CrawlerDetect $crawlerDetect = null;

    public static function identify(string $userAgent): ?Agent
    {
        if (trim($userAgent) === '') {
            return new Agent(self::UNKNOWN, Agent::OTHER_BOT);
        }

        foreach (self::entries() as $entry) {
            if (@preg_match($entry['pattern'], $userAgent) === 1) {
                return new Agent($entry['name'], $entry['category'], $entry['operator'] ?? null);
            }
        }

        $crawlerDetect = self::crawlerDetect();

        if (! $crawlerDetect->isCrawler($userAgent)) {
            return null;
        }

        return new Agent(self::productToken($userAgent, $crawlerDetect->getMatches()) ?? self::UNKNOWN, Agent::OTHER_BOT);
    }

    /**
     * The agent a stored name stands for, e.g. "Claude Code" as a coding agent. Names not in the catalogue count as other bots.
     */
    public static function named(string $name): Agent
    {
        foreach (self::entries() as $entry) {
            if ($entry['name'] === $name) {
                return new Agent($entry['name'], $entry['category'], $entry['operator'] ?? null);
            }
        }

        return new Agent($name, Agent::OTHER_BOT);
    }

    /**
     * The product and version a bot names itself by, e.g. "python-httpx/0.27.0", without comments, URLs or other parts.
     * Taken around CrawlerDetect's match, or from the start of the user agent.
     */
    public static function productToken(string $userAgent, ?string $match = null): ?string
    {
        $start = 0;

        if ($match !== null && $match !== '' && ($position = stripos($userAgent, $match)) !== false) {
            $start = $position;

            while ($start > 0 && preg_match('/[A-Za-z0-9._-]/', $userAgent[$start - 1]) === 1) {
                $start--;
            }
        }

        if (preg_match('/[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)?/A', $userAgent, $matches, 0, $start) !== 1) {
            return null;
        }

        return substr($matches[0], 0, self::TOKEN_LENGTH);
    }

    /**
     * The app's entries first, so they can add agents or rename and recategorise the package's.
     *
     * @return array<int, array{pattern: string, name: string, operator: string|null, category: string}>
     */
    private static function entries(): array
    {
        self::$packageEntries ??= require __DIR__.'/../../resources/agents.php';

        $container = Container::getInstance();
        $appEntries = $container->bound('config') ? $container->make('config')->get('site-analytics.agents.user_agents', []) : [];

        $valid = array_filter(
            is_array($appEntries) ? $appEntries : [],
            fn (mixed $entry): bool => is_array($entry) && is_string($entry['pattern'] ?? null) && is_string($entry['name'] ?? null),
        );

        return [
            ...array_map(fn (array $entry): array => [
                'pattern' => $entry['pattern'],
                'name' => $entry['name'],
                'operator' => isset($entry['operator']) && is_string($entry['operator']) ? $entry['operator'] : null,
                'category' => array_key_exists($entry['category'] ?? '', Agent::CATEGORIES) ? $entry['category'] : Agent::OTHER_BOT,
            ], array_values($valid)),
            ...self::$packageEntries,
        ];
    }

    private static function crawlerDetect(): CrawlerDetect
    {
        return self::$crawlerDetect ??= new CrawlerDetect([], '');
    }
}
