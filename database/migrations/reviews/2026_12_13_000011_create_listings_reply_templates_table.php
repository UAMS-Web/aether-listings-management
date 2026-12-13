<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reusable reply text. It belongs to no listing
        Schema::create('listings_reply_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('text');
            $table->string('updated_by');
            $table->dateTime('updated_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings_reply_templates');
    }
};
