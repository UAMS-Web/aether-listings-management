<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who acknowledged the reply guardrail, and for which wording. No review or reply text is kept
        Schema::create('listings_reply_acknowledgements', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->string('acknowledged_by');
            $table->dateTime('acknowledged_at', 6);
            $table->string('reply_hash', 64);
            $table->string('checklist_hash', 64);
            $table->index(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_reply_acknowledgements');
    }
};
