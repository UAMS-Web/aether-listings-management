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
            // Null on the rows stored before: their nanoseconds are not known
            $table->unsignedSmallInteger('review_updated_nanos')->nullable();
            $table->unsignedSmallInteger('reply_updated_nanos')->nullable();
            // Set where a reply was kept from an earlier copy rather than read again
            $table->dateTime('reply_stored_at', 6)->nullable()->index();
            $table->dropUnique('listings_review_version_unique');
            $table->unique(['location', 'review_id', 'review_updated_at', 'review_updated_nanos'], 'listings_review_version_unique');
        });

        Schema::table('listings_review_states', function (Blueprint $table): void {
            $table->string('reply_deleted_through', 32)->nullable();
            $table->dateTime('reply_deleted_at', 6)->nullable();
            $table->boolean('reply_conflict')->default(false)->index();
        });

        Schema::table('listings_review_imports', function (Blueprint $table): void {
            $table->boolean('settled')->default(false);
            $table->unsignedInteger('settle_pages')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('listings_review_imports', function (Blueprint $table): void {
            $table->dropColumn(['settled', 'settle_pages']);
        });

        Schema::table('listings_review_states', function (Blueprint $table): void {
            $table->dropIndex(['reply_conflict']);
            $table->dropColumn(['reply_deleted_through', 'reply_deleted_at', 'reply_conflict']);
        });

        Schema::table('listings_review_versions', function (Blueprint $table): void {
            $table->dropUnique('listings_review_version_unique');
            $table->unique(['location', 'review_id', 'review_updated_at'], 'listings_review_version_unique');
            $table->dropIndex(['reply_stored_at']);
            $table->dropColumn(['review_updated_nanos', 'reply_updated_nanos', 'reply_stored_at']);
        });
    }
};
