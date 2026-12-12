<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per synced listing: the time its recent reviews are covered to, and where today's sweep is up to
        Schema::create('listings_review_sweeps', function (Blueprint $table): void {
            $table->id();
            $table->string('account');
            $table->string('listing')->unique();
            $table->string('location_entry_id');
            $table->string('provider_entry_id')->nullable();
            // The newest review time the last completed pass covered, as the storage tables hold times
            $table->string('checkpoint')->nullable();
            // The UTC day of the cycle in progress or last finished
            $table->string('cycle')->default('');
            $table->string('status')->default('pending')->index();
            $table->text('reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            // The pass over recent updates
            $table->boolean('recent_done')->default(false);
            $table->text('recent_token')->nullable();
            $table->string('recent_newest')->nullable();
            $table->unsignedInteger('recent_pages')->default(0);
            // The pass that looks for removals
            $table->boolean('removal_done')->default(false);
            $table->boolean('removal_listed')->default(false);
            $table->text('removal_token')->nullable();
            $table->unsignedInteger('removal_pages')->default(0);
            // What this cycle counted
            $table->unsignedInteger('recovered')->default(0);
            $table->unsignedInteger('removed')->default(0);
            $table->unsignedInteger('inconclusive')->default(0);
        });

        // The reviews Google listed for a listing in the removal pass, so a page read twice counts once
        Schema::create('listings_review_sweep_seen', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sweep_id');
            $table->string('review_id');
            $table->unique(['sweep_id', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_review_sweep_seen');
        Schema::dropIfExists('listings_review_sweeps');
    }
};
