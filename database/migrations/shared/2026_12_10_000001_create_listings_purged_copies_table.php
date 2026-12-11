<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings_purged_copies', function (Blueprint $table): void {
            $table->char('hash', 64)->primary();
            $table->dateTime('purged_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_purged_copies');
    }
};
