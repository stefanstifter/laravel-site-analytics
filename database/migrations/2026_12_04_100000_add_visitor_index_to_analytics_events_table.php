<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets recording a search find the visitor's previous search without reading every stored search.
 */
return new class extends Migration
{
    private const INDEX = 'analytics_events_visitor_updated_at_index';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasIndex('analytics_events', self::INDEX)) {
            return;
        }

        Schema::table('analytics_events', function (Blueprint $table) {
            $table->index(['visitor', 'updated_at'], self::INDEX);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('analytics_events', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
