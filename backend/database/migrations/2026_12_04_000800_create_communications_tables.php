<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('name', 160);
            $table->string('channel', 20);
            $table->string('subject', 255)->nullable();
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->index(['tenant_id', 'channel', 'is_active']);
        });
        TenantRls::enable('communication_templates');

        Schema::create('communication_journeys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('template_id');
            $table->string('key', 80);
            $table->string('name', 160);
            $table->string('channel', 20);
            $table->string('anchor', 30)->default('next_estimated_at');
            $table->smallInteger('offset_days')->default(0);
            $table->boolean('is_active')->default(false);
            $table->jsonb('settings')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'template_id'])->references(['tenant_id', 'id'])->on('communication_templates')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->index(['tenant_id', 'is_active', 'channel']);
        });
        TenantRls::enable('communication_journeys');

        Schema::create('communication_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('journey_id')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('channel', 20);
            $table->string('status', 24)->default('scheduled');
            $table->string('dedupe_key', 100);
            $table->timestampTz('anchor_order_at')->nullable();
            $table->timestampTz('scheduled_at');
            $table->timestampTz('sent_at')->nullable();
            $table->string('provider_message_id', 180)->nullable();
            $table->string('suppression_reason', 80)->nullable();
            $table->text('error')->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'status', 'scheduled_at']);
            $table->index(['tenant_id', 'contact_id', 'channel', 'created_at']);
            $table->unique(['tenant_id', 'dedupe_key']);
        });
        DB::statement('ALTER TABLE communication_messages ADD CONSTRAINT communication_messages_contact_fk FOREIGN KEY (tenant_id, contact_id) REFERENCES contacts (tenant_id, id) ON DELETE SET NULL (contact_id)');
        DB::statement('ALTER TABLE communication_messages ADD CONSTRAINT communication_messages_journey_fk FOREIGN KEY (tenant_id, journey_id) REFERENCES communication_journeys (tenant_id, id) ON DELETE SET NULL (journey_id)');
        DB::statement('ALTER TABLE communication_messages ADD CONSTRAINT communication_messages_template_fk FOREIGN KEY (tenant_id, template_id) REFERENCES communication_templates (tenant_id, id) ON DELETE SET NULL (template_id)');
        DB::statement('ALTER TABLE communication_messages ADD CONSTRAINT communication_messages_product_fk FOREIGN KEY (tenant_id, product_id) REFERENCES products (tenant_id, id) ON DELETE SET NULL (product_id)');
        TenantRls::enable('communication_messages');
    }

    public function down(): void
    {
        foreach (['communication_messages', 'communication_journeys', 'communication_templates'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
    }
};
