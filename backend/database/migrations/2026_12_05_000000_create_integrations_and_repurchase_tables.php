<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: the tenant's inventory and price connector, stock levels and alerts,
 * reservations, repurchase links, cross-sell rules, API keys and outgoing webhooks.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One connector per tenant: where availability, prices and reservations come from (README section 10).
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40)->default('snapshot');
            $table->string('status', 20)->default('active');
            $table->jsonb('config')->default('{}');
            $table->text('credentials')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique('tenant_id');
        });
        TenantRls::enable('integrations');

        Schema::create('integration_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 40);
            $table->string('source', 80)->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedInteger('read')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->jsonb('errors')->default('[]');
            $table->timestamps();
            $table->index(['tenant_id', 'operation', 'started_at']);
        });
        TenantRls::enable('integration_runs');

        // Last known stock per product and store ('' = all stores), pushed by the source system or cached from the connector.
        Schema::create('inventory_levels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('store', 120)->default('');
            $table->decimal('quantity', 14, 3)->default(0);
            $table->decimal('reserved', 14, 3)->default(0);
            $table->string('source', 80)->default('manual');
            $table->timestampTz('synced_at');
            $table->timestamps();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['tenant_id', 'product_id', 'store']);
        });
        TenantRls::enable('inventory_levels');

        Schema::create('stock_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('store', 120)->default('');
            $table->decimal('quantity', 14, 3)->nullable();
            $table->unsignedInteger('demand_accounts')->default(0);
            $table->decimal('demand_units', 14, 3)->default(0);
            $table->unsignedSmallInteger('horizon_days');
            $table->timestampTz('opened_at');
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('evaluated_at');
            $table->timestamps();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->index(['tenant_id', 'resolved_at', 'demand_accounts']);
        });
        DB::statement('CREATE UNIQUE INDEX stock_alerts_open_unique ON stock_alerts (tenant_id, product_id, store) WHERE resolved_at IS NULL');
        TenantRls::enable('stock_alerts');

        Schema::create('stock_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('quantity', 14, 3);
            $table->string('store', 120)->nullable();
            $table->string('external_reference', 180)->nullable();
            $table->string('status', 20)->default('reserved');
            $table->timestampTz('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->index(['tenant_id', 'account_id', 'created_at']);
        });
        TenantRls::enable('stock_reservations');

        Schema::create('repurchase_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('mode', 20);
            $table->jsonb('items');
            $table->text('target_url');
            $table->unsignedInteger('clicks')->default(0);
            $table->timestampTz('last_clicked_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'account_id', 'created_at']);
            $table->unique(['tenant_id', 'message_id', 'mode']);
        });
        TenantRls::enable('repurchase_links');

        Schema::create('cross_sell_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->unsignedBigInteger('if_product_id')->nullable();
            $table->string('if_category', 160)->nullable();
            $table->unsignedBigInteger('suggest_product_id')->nullable();
            $table->string('suggest_category', 160)->nullable();
            $table->jsonb('conditions')->default('{}');
            $table->smallInteger('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign(['tenant_id', 'if_product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'suggest_product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->index(['tenant_id', 'is_active', 'priority']);
        });
        TenantRls::enable('cross_sell_rules');

        // Platform table, like personal_access_tokens: a key is looked up by its hash before any tenant is known.
        // Every tenant-side query goes through the BelongsToTenant scope.
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('prefix', 16)->unique();
            $table->char('token_hash', 64)->unique();
            $table->jsonb('abilities');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'revoked_at']);
        });

        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('description', 255)->nullable();
            $table->text('secret');
            $table->jsonb('events');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestampTz('last_delivery_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'is_active']);
        });
        TenantRls::enable('webhook_endpoints');

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('webhook_endpoint_id');
            $table->uuid('uuid')->unique();
            $table->string('event', 80);
            $table->jsonb('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'webhook_endpoint_id'])->references(['tenant_id', 'id'])->on('webhook_endpoints')->cascadeOnDelete();
            $table->index(['tenant_id', 'webhook_endpoint_id', 'created_at']);
        });
        TenantRls::enable('webhook_deliveries');
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'webhook_endpoints', 'cross_sell_rules', 'repurchase_links', 'stock_reservations', 'stock_alerts', 'inventory_levels', 'integration_runs', 'integrations'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
        Schema::dropIfExists('api_keys');
    }
};
