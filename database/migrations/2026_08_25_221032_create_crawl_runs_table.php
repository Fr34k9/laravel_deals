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
        Schema::create('crawl_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('platform_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('status', 20)->default('queued');
            $table->string('trigger', 20)->default('schedule');

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            /** Stored rather than derived from the timestamps: those are second-resolution, which would report a sub-second crawl as "0s". */
            $table->unsignedInteger('duration_ms')->nullable();

            $table->unsignedSmallInteger('urls_attempted')->default(0);
            $table->unsignedSmallInteger('urls_succeeded')->default(0);
            $table->unsignedSmallInteger('urls_failed')->default(0);

            $table->unsignedInteger('deals_found')->default(0);
            $table->unsignedInteger('deals_created')->default(0);
            $table->unsignedInteger('deals_updated')->default(0);

            $table->json('failed_urls')->nullable();
            $table->string('error_class')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->index(['platform_id', 'id']);
            $table->index(['status', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crawl_runs');
    }
};
