<?php

declare(strict_types=1);

namespace StefanStifter\SiteAnalytics\Detection;

use Illuminate\Http\Request;

/**
 * Classifies a user agent string as robot or device type, and names its browser or, for robots, the agent.
 */
final class UserAgent
{
    public const DESKTOP = 'desktop';

    public const PHONE = 'phone';

    public const TABLET = 'tablet';

    public const ROBOT = 'robot';

    private ?Agent $agent = null;

    private bool $identified = false;

    public function __construct(private readonly string $userAgent) {}

    /**
     * The request's user agent, classified once per request and shared by the page view and agent middlewares.
     */
    public static function fromRequest(Request $request): self
    {
        $userAgent = (string) $request->userAgent();
        $shared = $request->attributes->get(self::class);

        if ($shared instanceof self && $shared->userAgent === $userAgent) {
            return $shared;
        }

        $request->attributes->set(self::class, $instance = new self($userAgent));

        return $instance;
    }

    /**
     * Whether a bot or AI agent sent the request: a known crawler, or an agent from the catalogue such as Claude Code or Cursor.
     */
    public function isRobot(): bool
    {
        return $this->agent() !== null;
    }

    /**
     * The bot or AI agent the user agent names, or null for browsers.
     */
    public function agent(): ?Agent
    {
        if (! $this->identified) {
            $this->agent = AgentCatalog::identify($this->userAgent);
            $this->identified = true;
        }

        return $this->agent;
    }

    /**
     * One of desktop, phone, tablet or robot. iPads with iPadOS 13+ identify as a Mac and count as desktop.
     */
    public function device(): string
    {
        return match (true) {
            $this->isRobot() => self::ROBOT,
            $this->matches('/iPad|Tablet(?!.*PC)|Kindle|Silk|PlayBook|Android(?!.*Mobile)/i') => self::TABLET,
            $this->matches('/Mobile|iPhone|iPod|Android|Windows Phone|BlackBerry|BB10|Opera Mini/i') => self::PHONE,
            default => self::DESKTOP,
        };
    }

    /**
     * Chrome, Safari, Firefox, Edge or Other. Chromium-based browsers without their own entry count as Chrome.
     */
    public function browser(): string
    {
        return match (true) {
            $this->matches('/\bEdg(e|A|iOS)?\//') => 'Edge',
            $this->matches('/\b(Firefox|FxiOS)\//') => 'Firefox',
            $this->matches('/\b(Chrome|CriOS)\//') => 'Chrome',
            $this->matches('/\bSafari\//') => 'Safari',
            default => 'Other',
        };
    }

    private function matches(string $pattern): bool
    {
        return preg_match($pattern, $this->userAgent) === 1;
    }
}
