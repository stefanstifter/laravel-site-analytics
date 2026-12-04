<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use StefanStifter\SiteAnalytics\Tests\TestCase;

/**
 * Pins every number, label and order the report pages show for one fixed set of rows, so changes to how the reports
 * are queried cannot change what they say. The expected values are in tests/Fixtures/reports; after a change that is meant
 * to alter a report, write them anew with UPDATE_REPORT_SNAPSHOTS=1 and review the diff.
 */
class ReportNumbersTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-06-15 14:30:00';

    private int $sequence = 20261204;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('site-analytics.routes.middleware', ['web']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pages(): array
    {
        $pages = [];

        foreach ([7, 30, 365] as $period) {
            $pages["overview-$period"] = ["?period=$period"];
            $pages["searches-$period"] = ["searches?period=$period"];
            $pages["clicks-$period"] = ["clicks?period=$period"];
            $pages["agents-$period"] = ["agents?period=$period"];
        }

        return [
            ...$pages,
            'clicks-group' => ['clicks?period=365&group=Hero'],
            'clicks-ungrouped' => ['clicks?period=365&group='],
            'clicks-link' => ['clicks?period=365&link='.urlencode('https://site2.example/x')],
            'clicks-button' => ['clicks?period=30&link='.urlencode('Button 5')],
            'agents-agent' => ['agents?period=365&agent=GPTBot'],
            'agents-browser-like' => ['agents?period=365&agent=-'],
            'agents-category' => ['agents?period=30&category=ai_training'],
            'agents-unidentified' => ['agents?period=365&category=unidentified'],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_report_shows_the_pinned_numbers(string $path): void
    {
        $this->travelTo(self::TODAY);
        $this->seedRows();

        $response = $this->actingAs(new User)->get('/dashboard/analytics/'.$path)->assertOk();

        $data = json_decode(json_encode($response->original->getData(), JSON_THROW_ON_ERROR), true);
        unset($data['countryDatabase']);

        // The chart and the days without anything recorded would fill megabytes: the chart is pinned by its hash, the empty days by their number.
        if (isset($data['days'])) {
            $data['chart'] = sha1(json_encode($data['chart'], JSON_THROW_ON_ERROR));
            $recorded = array_values(array_filter($data['days'], fn (array $day): bool => array_sum(array_filter($day, 'is_int')) > 0));
            $data['empty_days'] = count($data['days']) - count($recorded);
            $data['days'] = $recorded;
        }

        $actual = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $file = $this->snapshotDirectory().'/'.$this->dataName().'.json';

        if (getenv('UPDATE_REPORT_SNAPSHOTS')) {
            file_put_contents($file, $actual);
        }

        $this->assertFileExists($file);
        $this->assertSame(file_get_contents($file), $actual);
    }

    protected function snapshotDirectory(): string
    {
        return __DIR__.'/../Fixtures/reports';
    }

    /**
     * Rows over 400 days: visitors with and without a visitor ID, bots, AI referrers, campaigns, searches with filters
     * in varying order, clicks on links and buttons, and agent requests of every kind.
     */
    private function seedRows(): void
    {
        $pageViews = $searches = $clicks = $agentRequests = [];

        for ($i = 0; $i < 700; $i++) {
            $at = $this->moment();
            $robot = $this->chance(8);
            $legacy = $this->chance(10);
            $pageViews[] = [
                'uri' => $this->pick(['/', '/', '/', '/about', '/about', '/pricing', '/blog/a', '/blog/b', '/blog/c', '/contact', '/docs/1', '/docs/2', '/docs/3', '/docs/4', '/Über uns']),
                'session' => 's'.$this->number(120),
                'visitor' => $legacy ? null : 'v'.$at->format('md').'-'.$this->number(25),
                'source' => $this->pick(['google.com', 'google.com', 'bing.com', 'chatgpt.com', 'perplexity.ai', 'android-app://com.openai.chatgpt/x', 'github.com', '', null, null, null, null]),
                'country' => null,
                'country_code' => $this->pick(['DE', 'DE', 'AT', 'CH', 'US', 'GB', '', null]),
                'browser' => $robot ? $this->pick(['GPTBot', 'ClaudeBot', 'Googlebot', 'Chrome', 'acme-bot/1.2', null]) : $this->pick(['Chrome', 'Safari', 'Firefox']),
                'device' => $robot ? 'robot' : $this->pick(['desktop', 'desktop', 'phone', 'phone', 'tablet', 'tv', null]),
                'host' => 'localhost',
                'utm_source' => $this->chance(12) ? $this->pick(['newsletter', 'ChatGPT', 'twitter', 'claude']) : null,
                'utm_medium' => $this->chance(10) ? $this->pick(['email', 'social']) : null,
                'utm_campaign' => $this->chance(8) ? $this->pick(['spring', 'launch']) : null,
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }

        for ($i = 0; $i < 420; $i++) {
            $at = $this->moment();
            $filters = $this->pick([
                [],
                [],
                ['region' => $this->pick(['europe', 'alps', 'north_america', 'Tirol / Südtirol'])],
                ['region' => $this->pick(['europe', 'alps']), 'month' => 'month_'.(1 + $this->number(4))],
                ['month' => 'month_'.(1 + $this->number(4)), 'region' => $this->pick(['europe', 'alps'])],
                ['distance' => $this->pick(['10k', '42k']), 'year' => 2026 + $this->number(2), 'location' => 'City '.$this->number(6)],
            ]);
            $searches[] = [
                'name' => 'search',
                'visitor' => $this->chance(10) ? null : 'v'.$at->format('md').'-'.$this->number(25),
                'session' => 's'.$this->number(120),
                'device' => 'desktop',
                'properties' => json_encode([
                    'context' => 'listing',
                    'term' => $this->pick(['alps', 'Alps', 'ALPS', 'trail', 'Trail run', 'ultra', 'Ötztal', 'ötztal', 'zermatt', '10', '9', '', '', 'x'.$this->number(40)]),
                    'filters' => $filters,
                    'results' => $this->chance(25) ? 0 : 1 + $this->number(30),
                ]),
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }

        for ($i = 0; $i < 60; $i++) {
            $at = $this->moment();
            $searches[] = [
                'name' => 'outbound_click', 'visitor' => 'v'.$at->format('md').'-'.$this->number(25), 'session' => null, 'device' => 'phone',
                'properties' => json_encode(['url' => 'https://example.com']), 'created_at' => $at, 'updated_at' => $at,
            ];
        }

        for ($i = 0; $i < 300; $i++) {
            $link = $this->number(12);
            $clicks[] = [
                'group_name' => $this->pick(['Hero', 'Hero', 'Footer', 'Sidebar', null]),
                'label' => $link % 5 === 0 ? 'Button '.$link : 'Link '.$link.$this->pick(['', '', ' (new)']),
                'href' => $link % 5 === 0 ? null : ($link % 2 === 0 ? 'https://site'.$link.'.example/x' : '/page-'.$link),
                'target_host' => $link % 5 !== 0 && $link % 2 === 0 ? 'site'.$link.'.example' : null,
                'uri' => $this->pick(['/', '/', '/about', '/pricing', '/blog/a', '/not-viewed']),
                'visitor' => $this->chance(5) ? null : 'v'.($at = $this->moment())->format('md').'-'.$this->number(25),
                'session' => null,
                'device' => $this->pick(['desktop', 'phone', 'tablet', 'tv', null]),
                'created_at' => $at ?? $this->moment(),
            ];
            $at = null;
        }

        for ($i = 0; $i < 400; $i++) {
            $kind = $this->pick(['page', 'page', 'markdown', 'markdown', 'llms', 'llms_full', 'robots', 'sitemap', 'well_known']);
            $agent = $this->pick(['GPTBot', 'GPTBot', 'ClaudeBot', 'PerplexityBot', 'Claude Code', 'curl', 'acme-bot', null, null]);
            $at = $this->moment();
            $agentRequests[] = [
                'kind' => $kind,
                'uri' => match ($kind) {
                    'page' => $this->pick(['/', '/about', '/pricing', '/docs/1']),
                    'markdown' => $this->pick(['/about.md', '/pricing.md', '/docs/1', '/gone.md']),
                    'llms' => '/llms.txt',
                    'llms_full' => '/llms-full.txt',
                    'robots' => '/robots.txt',
                    'sitemap' => '/sitemap.xml',
                    default => '/.well-known/'.$this->pick(['mcp.json', 'ai-plugin.json']),
                },
                'status' => $this->pick([200, 200, 200, 304, 404, 410, 500]),
                'format' => $kind === 'markdown' && $this->chance(70) ? 'markdown' : 'html',
                'via' => $kind === 'markdown' ? $this->pick(['extension', 'accept', null]) : null,
                'agent' => $agent,
                'category' => match ($agent) {
                    null => 'unidentified',
                    'GPTBot', 'ClaudeBot' => 'ai_training',
                    'PerplexityBot' => 'ai_search',
                    'Claude Code' => 'coding_agent',
                    default => 'other_bot',
                },
                'operator' => $agent === null ? null : 'Operator',
                'visitor' => 'a'.$at->format('md').'-'.$this->number(15),
                'host' => 'localhost',
                'created_at' => $at,
            ];
        }

        foreach (['page_views' => $pageViews, 'analytics_events' => $searches, 'analytics_clicks' => $clicks, 'analytics_agent_requests' => $agentRequests] as $table => $rows) {
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    /**
     * A moment in the last 400 days, more often a recent one, including today.
     */
    private function moment(): CarbonImmutable
    {
        $daysAgo = $this->pick([0, 0, 1, 2, 3, 5, 6, 7, 8, 12, 20, 29, 30, 31, 45, 90, 180, 300, 364, 365, 366, 399]);

        return CarbonImmutable::parse(self::TODAY)->startOfDay()->subDays($daysAgo)->addSeconds($this->number(86400));
    }

    /**
     * A number from 0 to $below - 1 from a fixed sequence, the same on every run and PHP version.
     */
    private function number(int $below): int
    {
        $this->sequence = ($this->sequence * 1103515245 + 12345) % 2147483648;

        return intdiv($this->sequence, 65536) % $below;
    }

    private function chance(int $percent): bool
    {
        return $this->number(100) < $percent;
    }

    /**
     * @template T
     *
     * @param  array<int, T>  $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->number(count($values))];
    }
}
