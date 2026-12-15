<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A review whose stored reply a list read did not return, until a later import run confirms it or sees the reply again
        Schema::create('listings_reply_misses', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('review_id');
            // The listing's row of the import run that first missed the reply; a later run has another
            $table->unsignedBigInteger('import_id');
            $table->dateTime('missed_at', 6);
            $table->unique(['location', 'review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_reply_misses');
    }
};
