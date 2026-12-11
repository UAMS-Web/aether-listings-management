<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings_review_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->dateTime('review_updated_at', 6);
            $table->dateTime('review_created_at', 6);
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->string('reviewer_name')->nullable();
            $table->text('reviewer_photo_url')->nullable();
            $table->text('reply_comment')->nullable();
            $table->dateTime('reply_updated_at', 6)->nullable();
            $table->string('reply_state')->nullable();
            $table->text('reply_policy_violation')->nullable();
            $table->string('location_entry_id')->nullable()->index();
            $table->string('provider_entry_id')->nullable()->index();
            $table->dateTime('stored_at', 6)->index();
            $table->unique(['location', 'review_id', 'review_updated_at'], 'listings_review_version_unique');
        });

        Schema::create('listings_review_states', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->string('acknowledged_by')->nullable();
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->boolean('needs_reply')->nullable();
            $table->string('needs_reply_set_by')->nullable();
            $table->dateTime('needs_reply_set_at', 6)->nullable();
            $table->unique(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_review_states');
        Schema::dropIfExists('listings_review_versions');
    }
};
