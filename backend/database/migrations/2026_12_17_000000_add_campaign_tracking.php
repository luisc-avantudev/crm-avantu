<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracking of campaigns sent through Bridge: when each recipient's status was last
 * read from Bridge, and when each recipient's status changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->timestamp('recipients_synced_at')->nullable();
        });
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->timestamp('status_at')->nullable();
            $table->index(['tenant_id', 'campaign_id', 'bridge_recipient_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'campaign_id', 'bridge_recipient_id']);
            $table->dropColumn('status_at');
        });
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropColumn('recipients_synced_at');
        });
    }
};
