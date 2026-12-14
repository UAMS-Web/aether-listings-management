<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The version of the saved reply a step was about. Null where a reply was sent with approval off
        Schema::table('listings_reply_history', function (Blueprint $table): void {
            $table->unsignedInteger('version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings_reply_history', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
