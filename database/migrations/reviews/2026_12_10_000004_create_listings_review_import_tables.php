<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings_review_versions', function (Blueprint $table): void {
            $table->boolean('reviewer_anonymous')->default(false);
        });

        // One row per listing of the current import: where it is up to, and what it counted
        Schema::create('listings_review_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('account');
            $table->string('listing')->unique();
            $table->string('location_entry_id');
            $table->string('provider_entry_id')->nullable();
            $table->string('status')->index();
            $table->text('page_token')->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->boolean('restarted')->default(false);
            $table->unsignedInteger('seen')->default(0);
            $table->unsignedInteger('retained')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('unusable')->default(0);
            $table->unsignedInteger('total')->nullable();
            $table->text('reason')->nullable();
        });

        // The reviews already counted for a listing still being read, so a page read twice counts once
        Schema::create('listings_review_import_seen', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->string('review_id');
            $table->string('outcome');
            $table->unique(['import_id', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_review_import_seen');
        Schema::dropIfExists('listings_review_imports');
        Schema::table('listings_review_versions', function (Blueprint $table): void {
            $table->dropColumn('reviewer_anonymous');
        });
    }
};
