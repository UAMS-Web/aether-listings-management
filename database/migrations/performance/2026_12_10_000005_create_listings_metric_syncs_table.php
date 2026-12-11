<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A day Google reports as zero keeps its row, and so the date it was first stored, with no value
        Schema::table('listings_daily_metrics', function (Blueprint $table): void {
            $table->unsignedBigInteger('value')->nullable()->change();
        });

        // Where each listing's metrics are read to
        Schema::create('listings_metric_syncs', function (Blueprint $table): void {
            $table->id();
            $table->string('account');
            $table->string('listing')->unique();
            $table->string('status', 20)->index();
            $table->date('read_through')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_metric_syncs');
    }
};
