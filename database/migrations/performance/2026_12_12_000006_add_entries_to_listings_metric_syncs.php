<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The entries each listing belongs to, so the dashboard filters and scopes without asking Google
        Schema::table('listings_metric_syncs', function (Blueprint $table): void {
            $table->string('location_entry_id')->nullable();
            $table->string('provider_entry_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings_metric_syncs', function (Blueprint $table): void {
            $table->dropColumn(['location_entry_id', 'provider_entry_id']);
        });
    }
};
