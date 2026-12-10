<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->string('location');
            $table->string('metric', 100);
            $table->date('date');
            $table->unsignedBigInteger('value');
            $table->dateTime('stored_at', 6)->index();
            $table->unique(['location', 'metric', 'date'], 'listings_daily_metric_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_daily_metrics');
    }
};
