<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for each listing and day for which Google answered every metric, so a day with no figure
        // can be told from a day that was never read. It holds no figure, and it expires with the metric rows.
        Schema::create('listings_metric_coverage', function (Blueprint $table): void {
            $table->id();
            $table->string('listing');
            $table->date('date');
            $table->dateTime('stored_at', 6)->index();
            $table->unique(['listing', 'date'], 'listings_metric_coverage_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_metric_coverage');
    }
};
