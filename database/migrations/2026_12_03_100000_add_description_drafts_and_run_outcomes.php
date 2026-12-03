<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listings are never published without a description: an approved find
 * with none is kept as a draft (needs_description) until a nightly run
 * writes one. Runs also record what they described and published, and
 * when staff were alerted about them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('needs_description')->default(false)->after('is_published');
            $table->index('needs_description');
        });

        Schema::table('ai_runs', function (Blueprint $table) {
            $table->unsignedInteger('described_count')->default(0)->after('found_count');
            $table->unsignedInteger('published_count')->default(0)->after('described_count');
            $table->timestamp('alerted_at')->nullable()->after('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('ai_runs', function (Blueprint $table) {
            $table->dropColumn(['described_count', 'published_count', 'alerted_at']);
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropIndex(['needs_description']);
            $table->dropColumn('needs_description');
        });
    }
};
