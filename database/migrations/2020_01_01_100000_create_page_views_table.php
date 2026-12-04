<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shares its name with andreaselia/analytics' migration, so installs that already have the table never run it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('page_views')) {
            return;
        }

        Schema::create('page_views', function (Blueprint $table) {
            $table->id();
            $table->string('uri');
            $table->string('session')->nullable();
            $table->string('source')->nullable();
            $table->string('country')->nullable();
            $table->string('browser')->nullable();
            $table->string('device')->nullable();
            $table->string('host')->nullable();
            $table->string('utm_source')->nullable();
            $table->string('utm_medium')->nullable();
            $table->string('utm_campaign')->nullable();
            $table->string('utm_term')->nullable();
            $table->string('utm_content')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations. up() leaves an existing table alone, so this cannot know whether the table is the package's:
     * a table that holds rows is kept, and only an empty one is dropped.
     */
    public function down(): void
    {
        if (Schema::hasTable('page_views') && DB::table('page_views')->exists()) {
            return;
        }

        Schema::dropIfExists('page_views');
    }
};
