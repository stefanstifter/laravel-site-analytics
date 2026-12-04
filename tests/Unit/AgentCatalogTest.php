<?php

namespace StefanStifter\SiteAnalytics\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use StefanStifter\SiteAnalytics\Detection\Agent;
use StefanStifter\SiteAnalytics\Detection\AgentCatalog;
use StefanStifter\SiteAnalytics\Detection\UserAgent;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class AgentCatalogTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string|null}>
     */
    public static function agents(): array
    {
        return [
            'Claude Code' => ['claude-code/2.0.14', 'Claude Code', Agent::CODING_AGENT, 'Anthropic'],
            'Claude Code web fetch' => ['Claude-User (claude-code/2.0.14; +https://support.anthropic.com/)', 'Claude Code', Agent::CODING_AGENT, 'Anthropic'],
            'OpenCode' => ['opencode/0.15.3', 'OpenCode', Agent::CODING_AGENT, null],
            'Cursor' => ['Cursor/1.7', 'Cursor', Agent::CODING_AGENT, 'Anysphere'],
            'GitHub Copilot' => ['GitHub-Copilot/1.155.0', 'GitHub Copilot', Agent::CODING_AGENT, 'GitHub'],
            'Codex CLI' => ['codex_cli_rs/0.46.0 (Mac OS 15.6.1; arm64) ghostty/1.2.0', 'Codex', Agent::CODING_AGENT, 'OpenAI'],
            'Gemini CLI' => ['GoogleAgent-URLContext', 'Gemini CLI', Agent::CODING_AGENT, 'Google'],
            'Claude-Agent' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36 Claude-Agent/1.0', 'Claude-Agent', Agent::BROWSER_AGENT, 'Anthropic'],
            'ChatGPT-User' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot', 'ChatGPT-User', Agent::AI_ASSISTANT, 'OpenAI'],
            'Claude-User' => ['Claude-User/1.0; +Claude-User@anthropic.com', 'Claude-User', Agent::AI_ASSISTANT, 'Anthropic'],
            'Perplexity-User' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)', 'Perplexity-User', Agent::AI_ASSISTANT, 'Perplexity'],
            'Google-Agent' => ['Mozilla/5.0 (compatible; Google-Agent; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-agent)', 'Google-Agent', Agent::AI_ASSISTANT, 'Google'],
            'OAI-SearchBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot', 'OAI-SearchBot', Agent::AI_SEARCH, 'OpenAI'],
            'Claude-SearchBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-SearchBot/1.0; +https://www.anthropic.com)', 'Claude-SearchBot', Agent::AI_SEARCH, 'Anthropic'],
            'PerplexityBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)', 'PerplexityBot', Agent::AI_SEARCH, 'Perplexity'],
            'GPTBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', 'GPTBot', Agent::AI_TRAINING, 'OpenAI'],
            'ClaudeBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'ClaudeBot', Agent::AI_TRAINING, 'Anthropic'],
            'CCBot' => ['CCBot/2.0 (https://commoncrawl.org/faq/)', 'CCBot', Agent::AI_TRAINING, 'Common Crawl'],
            'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Googlebot', Agent::SEARCH_ENGINE, 'Google'],
            'Bingbot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0.1938.76 Safari/537.36', 'Bingbot', Agent::SEARCH_ENGINE, 'Microsoft'],
            'python-httpx' => ['python-httpx/0.27.0', 'python-httpx/0.27.0', Agent::OTHER_BOT, null],
            'aiohttp after Python' => ['Python/3.12 aiohttp/3.9.5', 'aiohttp/3.9.5', Agent::OTHER_BOT, null],
            'curl' => ['curl/8.7.1', 'curl/8.7.1', Agent::OTHER_BOT, null],
            'bot in a browser-like user agent' => ['Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)', 'SemrushBot/7', Agent::OTHER_BOT, null],
        ];
    }

    #[DataProvider('agents')]
    public function test_it_names_and_categorises_agents_as_robots(string $userAgent, string $name, string $category, ?string $operator): void
    {
        $agent = AgentCatalog::identify($userAgent);

        $this->assertNotNull($agent);
        $this->assertSame([$name, $category, $operator], [$agent->name, $agent->category, $agent->operator]);
        $this->assertTrue((new UserAgent($userAgent))->isRobot());
        $this->assertSame('robot', (new UserAgent($userAgent))->device());
    }

    public function test_browsers_are_not_agents(): void
    {
        foreach ([
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
        ] as $userAgent) {
            $this->assertNull(AgentCatalog::identify($userAgent));
            $this->assertFalse((new UserAgent($userAgent))->isRobot());
        }
    }

    public function test_a_request_without_a_user_agent_is_an_unknown_bot(): void
    {
        foreach (['', '   '] as $userAgent) {
            $agent = AgentCatalog::identify($userAgent);

            $this->assertSame(['Unknown bot', Agent::OTHER_BOT], [$agent?->name, $agent?->category]);
            $this->assertTrue((new UserAgent($userAgent))->isRobot());
        }
    }

    public function test_product_tokens_keep_only_product_and_version_and_are_cut_to_100_characters(): void
    {
        $this->assertSame('python-httpx/0.27.0', AgentCatalog::productToken('python-httpx/0.27.0 (+https://example.com; me@example.com)', 'python-httpx'));
        $this->assertSame('Go-http-client/2.0', AgentCatalog::productToken('Go-http-client/2.0'));
        $this->assertSame('MyScanner', AgentCatalog::productToken('Mozilla/5.0 (compatible) MyScanner; secret=abc', 'Scanner'));
        $this->assertSame(100, strlen((string) AgentCatalog::productToken(str_repeat('a', 150).'bot/1.0', 'bot')));
        $this->assertNull(AgentCatalog::productToken('(compatible)'));
    }

    public function test_apps_can_add_and_recategorise_agents_before_the_package_list(): void
    {
        config()->set('site-analytics.agents.user_agents', [
            ['pattern' => '/acme-fetcher\//i', 'name' => 'Acme Fetcher', 'operator' => 'Acme', 'category' => Agent::CODING_AGENT],
            ['pattern' => '/GPTBot/i', 'name' => 'OpenAI crawler', 'category' => 'not-a-category'],
            ['pattern' => 'broken entry without a name'],
        ]);

        $this->assertSame(['Acme Fetcher', Agent::CODING_AGENT, 'Acme'], $this->describe('acme-fetcher/1.0'));
        $this->assertSame(['OpenAI crawler', Agent::OTHER_BOT, null], $this->describe('Mozilla/5.0 (compatible; GPTBot/1.2)'));
        $this->assertTrue((new UserAgent('acme-fetcher/1.0'))->isRobot());
    }

    public function test_stored_names_map_back_to_their_category(): void
    {
        $this->assertSame(Agent::CODING_AGENT, AgentCatalog::named('Claude Code')->category);
        $this->assertSame(Agent::OTHER_BOT, AgentCatalog::named('python-httpx/0.27.0')->category);
    }

    /**
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function describe(string $userAgent): array
    {
        $agent = AgentCatalog::identify($userAgent);

        return [$agent?->name, $agent?->category, $agent?->operator];
    }
}
