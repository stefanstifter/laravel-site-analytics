<?php

/**
 * Known bots and AI agents, matched against the user agent in this order: the first matching pattern wins,
 * so more specific entries come first (Claude Code before Claude-User). The user agent is self-declared and not verified.
 *
 * Each entry: a case-insensitive regex, the name shown in the reports, the operator and one of the Agent::CATEGORIES.
 * Apps add or override entries with the "agents.user_agents" config, which is checked before this list.
 * Google-Extended and Applebot-Extended are robots.txt tokens only and never appear in requests.
 */
return [

    // Coding agents: tools developers run, which fetch pages while they work.
    ['pattern' => '/claude-code\//i', 'name' => 'Claude Code', 'operator' => 'Anthropic', 'category' => 'coding_agent'],
    ['pattern' => '/\bopencode\//i', 'name' => 'OpenCode', 'operator' => null, 'category' => 'coding_agent'],
    ['pattern' => '/\bCursor\//', 'name' => 'Cursor', 'operator' => 'Anysphere', 'category' => 'coding_agent'],
    ['pattern' => '/github-copilot|\bcopilot-(cli|chat)\//i', 'name' => 'GitHub Copilot', 'operator' => 'GitHub', 'category' => 'coding_agent'],
    ['pattern' => '/\bcodex(_cli_rs|-cli)?\//i', 'name' => 'Codex', 'operator' => 'OpenAI', 'category' => 'coding_agent'],
    ['pattern' => '/GoogleAgent-URLContext|\bgemini-cli\//i', 'name' => 'Gemini CLI', 'operator' => 'Google', 'category' => 'coding_agent'],
    ['pattern' => '/\bWindsurf\//i', 'name' => 'Windsurf', 'operator' => 'Cognition', 'category' => 'coding_agent'],
    ['pattern' => '/\bDevin\//i', 'name' => 'Devin', 'operator' => 'Cognition', 'category' => 'coding_agent'],

    // Browser agents: hosted browsers that act for a user.
    ['pattern' => '/Claude-Agent/i', 'name' => 'Claude-Agent', 'operator' => 'Anthropic', 'category' => 'browser_agent'],
    ['pattern' => '/GoogleAgent-Mariner/i', 'name' => 'Project Mariner', 'operator' => 'Google', 'category' => 'browser_agent'],

    // AI assistants: fetches a person asked a chat assistant to make.
    ['pattern' => '/ChatGPT-User/i', 'name' => 'ChatGPT-User', 'operator' => 'OpenAI', 'category' => 'ai_assistant'],
    ['pattern' => '/Claude-User/i', 'name' => 'Claude-User', 'operator' => 'Anthropic', 'category' => 'ai_assistant'],
    ['pattern' => '/Perplexity-User/i', 'name' => 'Perplexity-User', 'operator' => 'Perplexity', 'category' => 'ai_assistant'],
    ['pattern' => '/Google-?Agent/i', 'name' => 'Google-Agent', 'operator' => 'Google', 'category' => 'ai_assistant'],
    ['pattern' => '/MistralAI-User/i', 'name' => 'MistralAI-User', 'operator' => 'Mistral AI', 'category' => 'ai_assistant'],
    ['pattern' => '/DuckAssistBot/i', 'name' => 'DuckAssistBot', 'operator' => 'DuckDuckGo', 'category' => 'ai_assistant'],

    // AI search: indexes behind AI answers.
    ['pattern' => '/OAI-SearchBot/i', 'name' => 'OAI-SearchBot', 'operator' => 'OpenAI', 'category' => 'ai_search'],
    ['pattern' => '/Claude-SearchBot/i', 'name' => 'Claude-SearchBot', 'operator' => 'Anthropic', 'category' => 'ai_search'],
    ['pattern' => '/PerplexityBot/i', 'name' => 'PerplexityBot', 'operator' => 'Perplexity', 'category' => 'ai_search'],

    // AI training: crawlers collecting training data.
    ['pattern' => '/GPTBot/i', 'name' => 'GPTBot', 'operator' => 'OpenAI', 'category' => 'ai_training'],
    ['pattern' => '/ClaudeBot|anthropic-ai/i', 'name' => 'ClaudeBot', 'operator' => 'Anthropic', 'category' => 'ai_training'],
    ['pattern' => '/CCBot/i', 'name' => 'CCBot', 'operator' => 'Common Crawl', 'category' => 'ai_training'],
    ['pattern' => '/meta-externalagent/i', 'name' => 'meta-externalagent', 'operator' => 'Meta', 'category' => 'ai_training'],
    ['pattern' => '/Amazonbot/i', 'name' => 'Amazonbot', 'operator' => 'Amazon', 'category' => 'ai_training'],
    ['pattern' => '/Bytespider/i', 'name' => 'Bytespider', 'operator' => 'ByteDance', 'category' => 'ai_training'],

    // Search engines.
    ['pattern' => '/Googlebot/i', 'name' => 'Googlebot', 'operator' => 'Google', 'category' => 'search_engine'],
    ['pattern' => '/bingbot/i', 'name' => 'Bingbot', 'operator' => 'Microsoft', 'category' => 'search_engine'],
    ['pattern' => '/Applebot/i', 'name' => 'Applebot', 'operator' => 'Apple', 'category' => 'search_engine'],
    ['pattern' => '/DuckDuckBot/i', 'name' => 'DuckDuckBot', 'operator' => 'DuckDuckGo', 'category' => 'search_engine'],
    ['pattern' => '/YandexBot/i', 'name' => 'YandexBot', 'operator' => 'Yandex', 'category' => 'search_engine'],
    ['pattern' => '/Baiduspider/i', 'name' => 'Baiduspider', 'operator' => 'Baidu', 'category' => 'search_engine'],

];
