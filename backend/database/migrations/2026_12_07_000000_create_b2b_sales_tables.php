<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 (B2B sales): leads, configurable pipelines and stages, opportunities,
 * quotes with their lines, and the link from an accepted quote to its order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_pipelines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX sales_pipelines_one_default ON sales_pipelines (tenant_id) WHERE is_default');
        TenantRls::enable('sales_pipelines');

        // kind: open (in progress), won or lost. Each pipeline has exactly one won and one lost stage.
        Schema::create('sales_stages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pipeline_id');
            $table->string('name', 120);
            $table->string('kind', 10)->default('open');
            $table->unsignedTinyInteger('probability')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'pipeline_id'])->references(['tenant_id', 'id'])->on('sales_pipelines')->cascadeOnDelete();
            $table->index(['tenant_id', 'pipeline_id', 'position']);
        });
        TenantRls::enable('sales_stages');

        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20)->default('manual');
            $table->string('source_detail', 160)->nullable();
            $table->string('external_id', 160)->nullable();
            $table->string('status', 20)->default('new');
            $table->string('name', 160);
            $table->string('company', 160)->nullable();
            $table->string('job_title', 120)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('document_type', 30)->nullable();
            $table->string('document_number', 80)->nullable();
            $table->decimal('estimated_value', 14, 2)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('disqualified_reason', 255)->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->timestampTz('converted_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'source', 'external_id']);
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'email']);
        });
        DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_tenant_account_fk FOREIGN KEY (tenant_id, account_id) REFERENCES accounts (tenant_id, id) ON DELETE SET NULL (account_id)');
        DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_tenant_contact_fk FOREIGN KEY (tenant_id, contact_id) REFERENCES contacts (tenant_id, id) ON DELETE SET NULL (contact_id)');
        TenantRls::enable('leads');

        Schema::create('opportunities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('stage_id');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 200);
            $table->decimal('amount', 14, 2)->default(0);
            $table->char('currency', 3)->default('COP');
            $table->date('expected_close_date')->nullable();
            $table->string('status', 10)->default('open');
            $table->string('lost_reason', 255)->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('stage_changed_at')->nullable();
            $table->string('source', 20)->default('manual');
            // Stable key for generated opportunities (repurchase:{account}:{product}), so a rerun never duplicates one.
            $table->string('source_key', 160)->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'pipeline_id'])->references(['tenant_id', 'id'])->on('sales_pipelines')->restrictOnDelete();
            $table->foreign(['tenant_id', 'stage_id'])->references(['tenant_id', 'id'])->on('sales_stages')->restrictOnDelete();
            $table->index(['tenant_id', 'pipeline_id', 'stage_id', 'position']);
            $table->index(['tenant_id', 'status', 'expected_close_date']);
            $table->index(['tenant_id', 'owner_id', 'status']);
            $table->index(['tenant_id', 'account_id']);
        });
        DB::statement('ALTER TABLE opportunities ADD CONSTRAINT opportunities_tenant_contact_fk FOREIGN KEY (tenant_id, contact_id) REFERENCES contacts (tenant_id, id) ON DELETE SET NULL (contact_id)');
        DB::statement('ALTER TABLE opportunities ADD CONSTRAINT opportunities_tenant_lead_fk FOREIGN KEY (tenant_id, lead_id) REFERENCES leads (tenant_id, id) ON DELETE SET NULL (lead_id)');
        DB::statement('CREATE UNIQUE INDEX opportunities_source_key_unique ON opportunities (tenant_id, source_key) WHERE source_key IS NOT NULL');
        DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_tenant_opportunity_fk FOREIGN KEY (tenant_id, opportunity_id) REFERENCES opportunities (tenant_id, id) ON DELETE SET NULL (opportunity_id)');
        TenantRls::enable('opportunities');

        Schema::create('quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->string('status', 20)->default('draft');
            $table->char('currency', 3)->default('COP');
            $table->date('issued_on');
            $table->date('valid_until')->nullable();
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_total', 14, 2)->default(0);
            $table->decimal('tax_total', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->timestampTz('sent_at')->nullable();
            $table->string('sent_to', 254)->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('erp_reference', 180)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'number']);
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'status', 'issued_on']);
            $table->index(['tenant_id', 'opportunity_id']);
        });
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_tenant_opportunity_fk FOREIGN KEY (tenant_id, opportunity_id) REFERENCES opportunities (tenant_id, id) ON DELETE SET NULL (opportunity_id)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_tenant_contact_fk FOREIGN KEY (tenant_id, contact_id) REFERENCES contacts (tenant_id, id) ON DELETE SET NULL (contact_id)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_tenant_price_list_fk FOREIGN KEY (tenant_id, price_list_id) REFERENCES price_lists (tenant_id, id) ON DELETE SET NULL (price_list_id)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_tenant_order_fk FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE SET NULL (order_id)');
        TenantRls::enable('quotes');

        Schema::create('quote_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('quote_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('sku', 120)->nullable();
            $table->string('description', 255);
            $table->decimal('quantity', 14, 3);
            $table->decimal('list_price', 14, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('tax_percent', 5, 2)->default(0);
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('tax', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->foreign(['tenant_id', 'quote_id'])->references(['tenant_id', 'id'])->on('quotes')->cascadeOnDelete();
            $table->index(['tenant_id', 'quote_id', 'position']);
        });
        DB::statement('ALTER TABLE quote_items ADD CONSTRAINT quote_items_tenant_product_fk FOREIGN KEY (tenant_id, product_id) REFERENCES products (tenant_id, id) ON DELETE SET NULL (product_id)');
        TenantRls::enable('quote_items');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leads DROP CONSTRAINT IF EXISTS leads_tenant_opportunity_fk');
        foreach (['quote_items', 'quotes', 'opportunities', 'leads', 'sales_stages', 'sales_pipelines'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
    }
};
