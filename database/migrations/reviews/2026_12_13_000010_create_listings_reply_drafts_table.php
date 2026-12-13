<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The reply being written and approved for a review. It is the add-on's own data, not Google's
        Schema::create('listings_reply_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->text('comment');
            $table->string('state');
            $table->text('authors');
            $table->string('written_by');
            $table->string('submitted_by')->nullable();
            $table->dateTime('submitted_at', 6)->nullable();
            $table->string('approved_by')->nullable();
            $table->dateTime('approved_at', 6)->nullable();
            $table->string('review_hash', 64);
            $table->unsignedInteger('version');
            $table->unique(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_reply_drafts');
    }
};
