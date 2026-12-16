<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns sent through Bridge. Bridge is the source of truth for their status and
 * results; these tables keep the local copy and the snapshot of who was in the
 * audience (including the control group), for history and attribution.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('bridge_campaign_id')->nullable();
            $table->string('channel', 20);
            $table->string('name', 160);
            $table->string('status', 30)->default('draft');
            $table->string('bridge_revision', 20)->nullable();
            $table->string('phone_number_id', 60)->nullable();
            $table->string('template_id', 60)->nullable();
            $table->string('template_name', 255)->nullable();
            $table->uuid('smtp_profile_id')->nullable();
            $table->string('subject', 255)->nullable();
            $table->text('text')->nullable();
            $table->string('text_format', 10)->nullable();
            $table->jsonb('audience_filters')->default('{}');
            $table->unsignedTinyInteger('holdout_percent')->default(0);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('holdout_count')->default(0);
            $table->unsignedInteger('excluded_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->decimal('estimated_cost', 14, 4)->nullable();
            $table->decimal('charged_cost', 14, 4)->nullable();
            $table->string('currency', 3)->nullable();
            $table->decimal('sms_budget', 14, 2)->nullable();
            $table->string('pause_reason', 255)->nullable();
            $table->string('csv_path', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'bridge_campaign_id']);
            $table->index(['tenant_id', 'channel', 'status']);
            $table->index(['tenant_id', 'created_at']);
        });
        TenantRls::enable('campaigns');

        Schema::create('campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('address', 255);
            $table->boolean('is_holdout')->default(false);
            $table->unsignedInteger('row_number')->nullable();
            $table->uuid('bridge_recipient_id')->nullable();
            $table->string('status', 30)->default('pending');
            $table->string('provider_status', 60)->nullable();
            $table->string('error', 500)->nullable();
            $table->decimal('charged_cost', 14, 4)->nullable();
            $table->jsonb('values')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'campaign_id'])->references(['tenant_id', 'id'])->on('campaigns')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->nullOnDelete();
            $table->index(['tenant_id', 'campaign_id', 'is_holdout']);
            $table->index(['tenant_id', 'account_id']);
            $table->index(['tenant_id', 'campaign_id', 'row_number']);
        });
        TenantRls::enable('campaign_recipients');
    }

    public function down(): void
    {
        TenantRls::disable('campaign_recipients');
        TenantRls::disable('campaigns');
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaigns');
    }
};
