<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holds the random salt of the daily visitor hash, one row per day, so it survives cache clears and is the same on every server.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('analytics_visitor_salts')) {
            return;
        }

        Schema::create('analytics_visitor_salts', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->string('salt', 64);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('analytics_visitor_salts');
    }
};
