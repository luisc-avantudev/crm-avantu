<?php

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each campaign message reached the person and when it was read (WhatsApp)
 * or opened (email), kept apart from status_at, which moves with every status,
 * so the campaign metrics can draw how deliveries and reads came in over time.
 * Existing rows take status_at as their best known time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
        });
        // campaign_recipients is under RLS: fill each tenant's rows inside that tenant.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::transaction(function () use ($tenantId): void {
                DB::statement('SELECT set_config(?, ?, true)', [TenantContext::SETTING, (string) $tenantId]);
                DB::statement(<<<'SQL'
UPDATE campaign_recipients
SET delivered_at = coalesce(status_at, updated_at),
    read_at = CASE WHEN status IN ('read', 'opened', 'clicked', 'replied') THEN coalesce(status_at, updated_at) END
WHERE status IN ('delivered', 'read', 'opened', 'clicked', 'replied')
SQL);
            });
        }
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            $table->dropColumn(['delivered_at', 'read_at']);
        });
    }
};
