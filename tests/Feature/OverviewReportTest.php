<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use StefanStifter\SiteAnalytics\Http\Controllers\OverviewController;
use StefanStifter\SiteAnalytics\Models\PageView;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class OverviewReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_visitors_page_views_devices_and_sources(): void
    {
        PageView::factory()->create(['visitor' => 'a', 'device' => 'desktop', 'uri' => '/', 'source' => 'google.com']);
        PageView::factory()->create(['visitor' => 'a', 'device' => 'desktop', 'uri' => '/about']);
        PageView::factory()->create(['visitor' => 'b', 'device' => 'phone', 'uri' => '/']);
        PageView::factory()->create(['visitor' => null, 'session' => 'legacy', 'device' => 'tablet', 'uri' => '/']);
        PageView::factory()->create(['visitor' => 'c', 'device' => 'robot', 'uri' => '/']);
        PageView::factory()->create(['visitor' => 'd', 'device' => 'desktop', 'uri' => '/', 'created_at' => now()->subDays(40)]);

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertSame(3, $data['summary']['total_visitors']);
        $this->assertSame(4, $data['summary']['page_views']);
        $this->assertSame(
            ['desktop' => 1, 'phone' => 1, 'tablet' => 1],
            $data['devices']->pluck('visitors', 'type')->sortKeys()->all(),
        );
        $this->assertSame(['/' => 3, '/about' => 1], $data['pages']->pluck('visitors', 'label')->all());
        $this->assertSame(['google.com' => 1], $data['referrers']->pluck('visitors', 'label')->all());
    }

    public function test_entries_with_the_same_visitors_are_ordered_by_page_views_and_then_by_name(): void
    {
        foreach (['a-quiet' => 1, 'b-busy' => 2, 'd-same' => 1, 'c-same' => 1] as $name => $pageViews) {
            PageView::factory()->count($pageViews)->create(['visitor' => $name, 'uri' => '/'.$name, 'utm_source' => $name]);
        }

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertSame(['b-busy', 'a-quiet', 'c-same', 'd-same'], $data['campaigns']->pluck('label')->all());
        $this->assertSame(['/b-busy', '/a-quiet', '/c-same', '/d-same'], $data['pages']->pluck('label')->all());
    }

    public function test_it_ranks_countries_by_visitors_with_unknown_ones_grouped(): void
    {
        $this->app->setLocale('de');
        PageView::factory()->count(2)->create(['visitor' => 'a', 'country_code' => 'AT']);
        PageView::factory()->create(['visitor' => 'b', 'country_code' => 'AT']);
        PageView::factory()->create(['visitor' => 'c', 'country_code' => 'DE']);
        PageView::factory()->create(['visitor' => 'd', 'country_code' => null]);
        PageView::factory()->create(['visitor' => 'e', 'country_code' => null]);

        $countries = app(OverviewController::class)(Request::create('/'))->getData()['countries'];

        $this->assertSame(['AT' => 2, 'unknown' => 2, 'DE' => 1], $countries->pluck('visitors', 'key')->all());
        $this->assertSame(['🇦🇹 Österreich', 'Unbekannt', '🇩🇪 Deutschland'], $countries->pluck('label')->all());
        $this->assertSame([3, 2, 1], $countries->pluck('page_views')->all());
    }

    public function test_bot_page_views_are_counted_apart_from_visitors_by_category_and_agent(): void
    {
        PageView::factory()->count(3)->create(['visitor' => 'a', 'device' => 'desktop']);
        PageView::factory()->count(2)->create(['visitor' => 'b', 'device' => 'robot', 'browser' => 'Claude Code']);
        PageView::factory()->create(['visitor' => 'c', 'device' => 'robot', 'browser' => 'Cursor']);
        PageView::factory()->create(['visitor' => 'd', 'device' => 'robot', 'browser' => 'Googlebot']);
        PageView::factory()->create(['visitor' => 'e', 'device' => 'robot', 'browser' => 'python-httpx/0.27.0']);
        PageView::factory()->create(['visitor' => 'f', 'device' => 'robot', 'browser' => 'python-httpx/0.28.1']);
        PageView::factory()->create(['visitor' => 'g', 'device' => 'robot', 'browser' => 'Chrome']);
        PageView::factory()->create(['visitor' => 'h', 'device' => 'robot', 'browser' => 'GPTBot', 'created_at' => now()->subDays(40)]);

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertSame(1, $data['summary']['total_visitors']);
        $this->assertSame(3, $data['summary']['page_views']);
        $this->assertSame(7, $data['summary']['bot_page_views']);
        $this->assertSame(70, $data['summary']['bot_share']);
        $this->assertSame(
            ['coding_agent' => 3, 'search_engine' => 1, 'other_bot' => 3],
            $data['bots']['categories']->pluck('page_views', 'category')->all(),
        );
        $this->assertSame(43, $data['bots']['categories']->firstWhere('category', 'coding_agent')['share']);
        $this->assertSame(
            ['Claude Code' => 2, 'python-httpx' => 2, 'Cursor' => 1, 'Googlebot' => 1, 'Unidentified bots' => 1],
            $data['bots']['agents']->pluck('page_views', 'name')->all(),
        );
    }

    public function test_without_bot_page_views_there_is_no_bot_stat(): void
    {
        PageView::factory()->create(['device' => 'desktop']);

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertArrayNotHasKey('bot_page_views', $data['summary']);
        $this->assertSame(0, $data['bots']['page_views']);
    }

    public function test_visits_from_ai_assistants_are_grouped_by_referrer_app_and_utm_source(): void
    {
        config()->set('site-analytics.agents.ai_referrers', ['chat.example.ai' => 'Example AI']);
        PageView::factory()->create(['visitor' => 'a', 'source' => 'chatgpt.com']);
        PageView::factory()->create(['visitor' => 'a', 'source' => null, 'utm_source' => 'chatgpt.com']);
        PageView::factory()->create(['visitor' => 'b', 'source' => 'chat.openai.com']);
        PageView::factory()->create(['visitor' => 'c', 'source' => null, 'utm_source' => 'ChatGPT.com']);
        PageView::factory()->create(['visitor' => 'd', 'source' => 'android-app://com.openai.chatgpt/']);
        PageView::factory()->create(['visitor' => 'e', 'source' => 'perplexity.ai']);
        PageView::factory()->create(['visitor' => 'f', 'source' => 'copilot.microsoft.com']);
        PageView::factory()->create(['visitor' => 'g', 'source' => 'gemini.google.com']);
        PageView::factory()->create(['visitor' => 'h', 'source' => 'claude.ai']);
        PageView::factory()->create(['visitor' => 'i', 'source' => 'chat.example.ai']);
        PageView::factory()->create(['visitor' => 'j', 'source' => 'google.com']);
        PageView::factory()->create(['visitor' => 'k', 'source' => 'chatgpt.com', 'device' => 'robot']);
        PageView::factory()->create(['visitor' => 'l', 'source' => 'chatgpt.com', 'created_at' => now()->subDays(40)]);

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertSame(9, $data['summary']['ai_visitors']);
        $this->assertSame(
            ['ChatGPT' => 4, 'Claude' => 1, 'Copilot' => 1, 'Example AI' => 1, 'Gemini' => 1, 'Perplexity' => 1],
            $data['aiAssistants']->pluck('visitors', 'label')->all(),
        );
        $this->assertSame(5, $data['aiAssistants']->first()['page_views']);
        $this->assertSame(
            ['chatgpt.com' => 'AI', 'google.com' => null],
            $data['referrers']->whereIn('label', ['chatgpt.com', 'google.com'])->pluck('badge', 'label')->sortKeys()->all(),
        );
    }

    public function test_without_visits_from_ai_assistants_there_is_no_ai_stat(): void
    {
        PageView::factory()->create(['source' => 'google.com']);

        $data = app(OverviewController::class)(Request::create('/'))->getData();

        $this->assertArrayNotHasKey('ai_visitors', $data['summary']);
        $this->assertTrue($data['aiAssistants']->isEmpty());
    }
}
