<?php

namespace StefanStifter\SiteAnalytics\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use StefanStifter\SiteAnalytics\Models\AgentRequest;

/**
 * @extends Factory<AgentRequest>
 */
class AgentRequestFactory extends Factory
{
    protected $model = AgentRequest::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => AgentRequest::LLMS,
            'uri' => '/llms.txt',
            'status' => 200,
            'format' => 'markdown',
            'via' => null,
            'agent' => 'Claude Code',
            'category' => 'coding_agent',
            'operator' => 'Anthropic',
            'signature_agent' => null,
            'visitor' => hash('sha256', fake()->uuid()),
            'host' => 'localhost',
        ];
    }

    /**
     * A request from a client with a browser-like user agent.
     */
    public function unidentified(): static
    {
        return $this->state(fn (): array => ['agent' => null, 'category' => AgentRequest::UNIDENTIFIED, 'operator' => null]);
    }
}
