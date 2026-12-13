<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every step a reply has taken. It outlives the review, so it keeps no reviewer text
        Schema::create('listings_reply_history', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->text('comment')->nullable();
            $table->string('from_state')->nullable();
            $table->string('to_state');
            $table->string('changed_by')->nullable();
            $table->dateTime('changed_at', 6)->index();
            $table->index(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_reply_history');
    }
};
