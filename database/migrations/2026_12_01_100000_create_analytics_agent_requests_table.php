<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('analytics_agent_requests')) {
            return;
        }

        Schema::create('analytics_agent_requests', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('uri');
            $table->unsignedSmallInteger('status');
            $table->string('format', 10);
            $table->string('via', 10)->nullable();
            $table->string('agent', 100)->nullable();
            $table->string('category', 20);
            $table->string('operator', 50)->nullable();
            $table->string('signature_agent', 100)->nullable();
            $table->string('visitor', 64)->nullable();
            $table->string('host')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index(['kind', 'created_at']);
            $table->index(['category', 'created_at']);
            $table->index(['agent', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('analytics_agent_requests');
    }
};
