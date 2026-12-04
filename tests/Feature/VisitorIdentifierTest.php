<?php

namespace Stifter\SiteAnalytics\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stifter\SiteAnalytics\Tests\TestCase;
use Stifter\SiteAnalytics\Visitor\VisitorIdentifier;

class VisitorIdentifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_ip_and_user_agent_give_the_same_visitor_and_others_do_not(): void
    {
        $identifier = app(VisitorIdentifier::class);

        $this->assertSame($identifier->identify($this->request()), $identifier->identify($this->request()));
        $this->assertNotSame($identifier->identify($this->request()), $identifier->identify($this->request(ip: '203.0.113.8')));
        $this->assertNotSame($identifier->identify($this->request()), $identifier->identify($this->request(userAgent: 'Other/1.0')));
    }

    public function test_a_visitor_stays_the_same_after_the_cache_is_cleared(): void
    {
        $visitor = app(VisitorIdentifier::class)->identify($this->request());

        Cache::flush();

        $this->assertSame($visitor, app(VisitorIdentifier::class)->identify($this->request()));
    }

    public function test_servers_with_their_own_cache_agree_on_the_visitor(): void
    {
        $first = new VisitorIdentifier(new Repository(new ArrayStore));
        $second = new VisitorIdentifier(new Repository(new ArrayStore));

        $this->assertSame($first->identify($this->request()), $second->identify($this->request()));
        $this->assertSame(1, DB::table(VisitorIdentifier::TABLE)->count());
    }

    public function test_the_salt_is_read_from_the_database_once_and_then_from_the_cache(): void
    {
        app(VisitorIdentifier::class)->identify($this->request());
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        app(VisitorIdentifier::class)->identify($this->request());

        $this->assertSame(0, $queries);
    }

    public function test_the_visitor_changes_at_midnight_and_the_old_salt_is_deleted(): void
    {
        $this->travelTo('2026-12-04 23:59:00');
        $today = app(VisitorIdentifier::class)->identify($this->request());

        $this->travelTo('2026-12-05 00:01:00');
        $tomorrow = app(VisitorIdentifier::class)->identify($this->request());

        $this->assertNotSame($today, $tomorrow);
        $this->assertSame(['2026-12-05'], DB::table(VisitorIdentifier::TABLE)->pluck('day')->map(fn ($day): string => substr((string) $day, 0, 10))->all());
    }

    public function test_until_the_migration_has_run_the_salt_lives_in_the_cache(): void
    {
        Schema::drop(VisitorIdentifier::TABLE);

        $visitor = app(VisitorIdentifier::class)->identify($this->request());

        $this->assertSame($visitor, app(VisitorIdentifier::class)->identify($this->request()));
    }

    private function request(string $ip = '198.51.100.7', string $userAgent = 'Mozilla/5.0 Chrome/140.0'): Request
    {
        return Request::create('/', server: ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $userAgent]);
    }
}
