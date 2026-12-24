<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opens and clicks of email campaigns, as Bridge measures them: what the campaign
 * measures (tracking_policy), its totals (tracking), when Bridge was last asked,
 * and the opens and clicks of each recipient. Null means not measured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->json('tracking_policy')->nullable();
            $table->json('tracking')->nullable();
            $table->timestamp('tracking_checked_at')->nullable();
        });
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->unsignedInteger('opens')->nullable();
            $table->unsignedInteger('clicks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->dropColumn(['opens', 'clicks']);
        });
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropColumn(['tracking_policy', 'tracking', 'tracking_checked_at']);
        });
    }
};
