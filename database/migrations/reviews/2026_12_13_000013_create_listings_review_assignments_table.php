<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who is to answer a review, and who is asked to approve its reply. Ids only
        Schema::create('listings_review_assignments', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            $table->string('assignee')->nullable()->index();
            $table->string('approver')->nullable()->index();
            $table->string('assigned_by');
            $table->dateTime('assigned_at', 6);
            $table->unique(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_review_assignments');
    }
};
