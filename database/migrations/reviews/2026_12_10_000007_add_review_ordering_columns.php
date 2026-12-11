<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings_review_versions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('review_updated_nanos')->default(0);
            $table->unsignedSmallInteger('reply_updated_nanos')->default(0);
            $table->dropUnique('listings_review_version_unique');
            $table->unique(['location', 'review_id', 'review_updated_at', 'review_updated_nanos'], 'listings_review_version_unique');
        });

        Schema::table('listings_review_states', function (Blueprint $table): void {
            $table->string('reply_deleted_through', 32)->nullable();
            $table->boolean('reply_conflict')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('listings_review_states', function (Blueprint $table): void {
            $table->dropIndex(['reply_conflict']);
            $table->dropColumn(['reply_deleted_through', 'reply_conflict']);
        });

        Schema::table('listings_review_versions', function (Blueprint $table): void {
            $table->dropUnique('listings_review_version_unique');
            $table->unique(['location', 'review_id', 'review_updated_at'], 'listings_review_version_unique');
            $table->dropColumn(['review_updated_nanos', 'reply_updated_nanos']);
        });
    }
};
