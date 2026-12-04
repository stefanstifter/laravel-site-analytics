<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Detection;

/**
 * A bot or AI agent as it names itself in the user agent. Not verified: anyone can send any user agent.
 */
final class Agent
{
    public const AI_TRAINING = 'ai_training';

    public const AI_SEARCH = 'ai_search';

    public const AI_ASSISTANT = 'ai_assistant';

    public const CODING_AGENT = 'coding_agent';

    public const BROWSER_AGENT = 'browser_agent';

    public const SEARCH_ENGINE = 'search_engine';

    public const OTHER_BOT = 'other_bot';

    /**
     * Every category with its English label, in the order the reports list them.
     *
     * @var array<string, string>
     */
    public const CATEGORIES = [
        self::CODING_AGENT => 'Coding agents',
        self::AI_ASSISTANT => 'AI assistants',
        self::BROWSER_AGENT => 'Browser agents',
        self::AI_SEARCH => 'AI search',
        self::AI_TRAINING => 'AI training',
        self::SEARCH_ENGINE => 'Search engines',
        self::OTHER_BOT => 'Other bots',
    ];

    /**
     * Categories of agents that work for AI products.
     *
     * @var array<int, string>
     */
    public const AI_CATEGORIES = [self::CODING_AGENT, self::AI_ASSISTANT, self::BROWSER_AGENT, self::AI_SEARCH, self::AI_TRAINING];

    /**
     * @param  string  $name  The catalogue name, e.g. "Claude Code", or for bots not in the catalogue their product token, e.g. "python-httpx/0.27.0".
     */
    public function __construct(
        public readonly string $name,
        public readonly string $category,
        public readonly ?string $operator = null,
    ) {}

    public function isAi(): bool
    {
        return in_array($this->category, self::AI_CATEGORIES, true);
    }

    /**
     * The category's label in the app locale.
     */
    public static function categoryLabel(string $category): string
    {
        return __(self::CATEGORIES[$category] ?? self::CATEGORIES[self::OTHER_BOT]);
    }
}
