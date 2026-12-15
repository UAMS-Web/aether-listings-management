<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The entries the review belonged to, so the history can be shown to the right people once the review is gone
        Schema::table('listings_reply_history', function (Blueprint $table): void {
            $table->string('location_entry_id')->nullable()->index();
            $table->string('provider_entry_id')->nullable()->index();
        });

        // Rows of a review still stored take its latest entries. Those of a review already gone stay without,
        // which shows them only to those no scope limits
        $reviews = DB::table('listings_reply_history')->select(['location', 'review_id'])->distinct()->get();

        foreach ($reviews as $review) {
            $latest = DB::table('listings_review_versions')
                ->where(['location' => $review->location, 'review_id' => $review->review_id])
                ->orderByDesc('review_updated_at')
                ->orderByDesc('review_updated_nanos')
                ->first(['location_entry_id', 'provider_entry_id']);

            if ($latest !== null) {
                DB::table('listings_reply_history')
                    ->where(['location' => $review->location, 'review_id' => $review->review_id])
                    ->update(['location_entry_id' => $latest->location_entry_id, 'provider_entry_id' => $latest->provider_entry_id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('listings_reply_history', function (Blueprint $table): void {
            $table->dropIndex(['location_entry_id']);
            $table->dropIndex(['provider_entry_id']);
            $table->dropColumn(['location_entry_id', 'provider_entry_id']);
        });
    }
};
