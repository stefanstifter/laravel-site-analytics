<?php

namespace StefanStifter\SiteAnalytics\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use StefanStifter\SiteAnalytics\Tests\TestCase;

class MigrationsTest extends TestCase
{
    private const PAGE_VIEW_COLUMNS = [
        'id', 'uri', 'session', 'visitor', 'source', 'country', 'country_code', 'browser', 'device', 'host',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'created_at', 'updated_at',
    ];

    /**
     * The migrations andreaselia/analytics 2.x recorded on existing installs.
     */
    private const ANDREASELIA_MIGRATIONS = [
        '2020_01_01_100000_create_page_views_table',
        '2020_02_14_200000_add_session_to_page_views_table',
        '2023_09_23_100000_add_utm_columns_to_page_views_table',
        '2024_03_22_100000_add_host_to_page_views',
        '2024_04_18_100000_change_page_view_columns_to_nullable',
    ];

    public function test_fresh_database_gets_all_tables(): void
    {
        $this->artisan('migrate')->assertSuccessful();

        $this->assertEqualsCanonicalizing(self::PAGE_VIEW_COLUMNS, Schema::getColumnListing('page_views'));
        $this->assertTrue(Schema::hasIndex('page_views', 'page_views_created_at_visitor_index'));
        $this->assertTrue(Schema::hasTable('analytics_events'));
        $this->assertTrue(Schema::hasIndex('analytics_events', ['visitor', 'updated_at']));
        $this->assertTrue(Schema::hasTable('analytics_clicks'));
        $this->assertTrue(Schema::hasTable('analytics_agent_requests'));
        $this->assertSame(['day', 'salt'], Schema::getColumnListing('analytics_visitor_salts'));
        $this->assertTrue(Schema::hasIndex('analytics_agent_requests', ['kind', 'created_at']));
        $this->assertTrue(Schema::hasIndex('analytics_agent_requests', ['category', 'created_at']));
        $this->assertTrue(Schema::hasIndex('analytics_agent_requests', ['agent', 'created_at']));
    }

    public function test_fresh_database_can_be_rolled_back(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('migrate:rollback')->assertSuccessful();

        $this->assertFalse(Schema::hasTable('page_views'));
        $this->assertFalse(Schema::hasTable('analytics_events'));
        $this->assertFalse(Schema::hasTable('analytics_clicks'));
        $this->assertFalse(Schema::hasTable('analytics_agent_requests'));
        $this->assertFalse(Schema::hasTable('analytics_visitor_salts'));
    }

    public function test_install_upgrading_from_andreaselia_keeps_its_page_views_and_gains_the_visitor_column(): void
    {
        $this->createAndreaseliaPageViewsTable();
        $this->recordMigrations(self::ANDREASELIA_MIGRATIONS);

        $this->artisan('migrate')->assertSuccessful();

        $this->assertEqualsCanonicalizing(self::PAGE_VIEW_COLUMNS, Schema::getColumnListing('page_views'));
        $this->assertTrue(Schema::hasIndex('page_views', 'page_views_created_at_visitor_index'));
        $this->assertSame(['/', '/about'], DB::table('page_views')->orderBy('id')->pluck('uri')->all());
    }

    public function test_install_upgrading_from_0_3_adds_the_country_code_and_the_new_tables(): void
    {
        $this->createAndreaseliaPageViewsTable(withVisitor: true);
        $this->recordMigrations([
            ...self::ANDREASELIA_MIGRATIONS,
            '2026_11_19_200000_add_visitor_to_page_views_table',
            '2026_11_19_210000_create_analytics_events_table',
        ]);
        Schema::create('analytics_events', function (Blueprint $table) {
            $table->id();
            $table->string('visitor', 64)->nullable();
            $table->timestamps();
        });

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame([
            '2026_11_23_200000_add_country_code_to_page_views_table',
            '2026_11_24_100000_create_analytics_clicks_table',
            '2026_12_01_100000_create_analytics_agent_requests_table',
            '2026_12_04_100000_add_visitor_index_to_analytics_events_table',
            '2026_12_04_110000_create_analytics_visitor_salts_table',
        ], DB::table('migrations')->where('batch', 2)->pluck('migration')->all());
        $this->assertTrue(Schema::hasIndex('analytics_events', ['visitor', 'updated_at']));
        $this->assertEqualsCanonicalizing(self::PAGE_VIEW_COLUMNS, Schema::getColumnListing('page_views'));
        $this->assertSame(['Germany', null], DB::table('page_views')->orderBy('id')->pluck('country')->all());
    }

    public function test_install_upgrading_from_0_4_only_adds_the_agent_requests_table(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        DB::table('migrations')->where('migration', '2026_12_01_100000_create_analytics_agent_requests_table')->delete();
        Schema::drop('analytics_agent_requests');
        DB::table('page_views')->insert(['uri' => '/', 'created_at' => now()]);

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame(
            ['2026_12_01_100000_create_analytics_agent_requests_table'],
            DB::table('migrations')->where('batch', 2)->pluck('migration')->all(),
        );
        $this->assertTrue(Schema::hasTable('analytics_agent_requests'));
        $this->assertSame(1, DB::table('page_views')->count());
    }

    public function test_existing_table_without_recorded_migrations_is_left_in_place(): void
    {
        $this->createAndreaseliaPageViewsTable(withVisitor: true);

        $this->artisan('migrate')->assertSuccessful();

        $this->assertEqualsCanonicalizing(self::PAGE_VIEW_COLUMNS, Schema::getColumnListing('page_views'));
        $this->assertTrue(Schema::hasIndex('page_views', 'page_views_created_at_visitor_index'));
        $this->assertSame(2, DB::table('page_views')->count());
    }

    public function test_rolling_back_keeps_a_page_views_table_that_holds_rows(): void
    {
        $this->createAndreaseliaPageViewsTable();
        $this->artisan('migrate')->assertSuccessful();

        $this->artisan('migrate:rollback')->assertSuccessful();

        $this->assertSame(['/', '/about'], DB::table('page_views')->orderBy('id')->pluck('uri')->all());
        $this->assertFalse(Schema::hasTable('analytics_events'));

        $this->artisan('migrate')->assertSuccessful();

        $this->assertEqualsCanonicalizing(self::PAGE_VIEW_COLUMNS, Schema::getColumnListing('page_views'));
        $this->assertSame(2, DB::table('page_views')->count());
    }

    /**
     * The page_views table as andreaselia/analytics' migrations left it, holding two rows. With $withVisitor, as after 0.1's visitor migration.
     */
    private function createAndreaseliaPageViewsTable(bool $withVisitor = false): void
    {
        Schema::create('page_views', function (Blueprint $table) use ($withVisitor) {
            $table->id();
            $table->string('uri');
            $table->string('session')->nullable();
            $table->string('source')->nullable();
            $table->string('country')->nullable();
            $table->string('browser')->nullable();
            $table->string('device')->nullable();
            $table->string('utm_content')->nullable();
            $table->string('utm_term')->nullable();
            $table->string('utm_campaign')->nullable();
            $table->string('utm_medium')->nullable();
            $table->string('utm_source')->nullable();
            $table->string('host')->nullable();
            $table->timestamps();

            if ($withVisitor) {
                $table->string('visitor', 64)->nullable();
                $table->index(['created_at', 'visitor'], 'page_views_created_at_visitor_index');
            }
        });

        DB::table('page_views')->insert([
            ['uri' => '/', 'session' => 'abc', 'country' => 'Germany', 'device' => 'desktop', 'created_at' => now()],
            ['uri' => '/about', 'session' => 'def', 'country' => null, 'device' => 'phone', 'created_at' => now()],
        ]);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function recordMigrations(array $names): void
    {
        $this->artisan('migrate:install')->assertSuccessful();

        DB::table('migrations')->insert(array_map(fn (string $name): array => ['migration' => $name, 'batch' => 1], $names));
    }
}
