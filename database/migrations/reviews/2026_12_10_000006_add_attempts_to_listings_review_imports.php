<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many reads of a listing Google has refused in a row
        Schema::table('listings_review_imports', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('listings_review_imports', function (Blueprint $table): void {
            $table->dropColumn('attempts');
        });
    }
};
