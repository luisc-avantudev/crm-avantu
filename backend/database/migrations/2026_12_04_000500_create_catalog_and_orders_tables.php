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
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('document_type', 30)->nullable();
            $table->string('document_number', 80)->nullable();
            $table->string('zone', 120)->nullable();
            $table->index(['tenant_id', 'document_type', 'document_number']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 80)->default('manual');
            $table->string('external_id', 160)->nullable();
            $table->string('sku', 120)->nullable();
            $table->string('name');
            $table->string('category', 160)->nullable();
            $table->string('brand', 160)->nullable();
            $table->string('presentation', 160)->nullable();
            $table->string('recurrence_type', 40)->default('occasional');
            $table->unsignedSmallInteger('cycle_days')->nullable();
            $table->unsignedSmallInteger('reminder_days')->nullable();
            $table->string('substitute_group', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->jsonb('attributes')->default('{}');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'source', 'external_id']);
            $table->unique(['tenant_id', 'sku']);
            $table->index(['tenant_id', 'category', 'brand']);
            $table->index(['tenant_id', 'substitute_group']);
        });
        TenantRls::enable('products');

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('name', 160);
            $table->char('currency', 3)->default('COP');
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->index(['tenant_id', 'is_active', 'starts_at', 'ends_at']);
        });
        TenantRls::enable('price_lists');

        Schema::create('price_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('price_list_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('unit_price', 14, 2);
            $table->timestamps();
            $table->foreign(['tenant_id', 'price_list_id'])->references(['tenant_id', 'id'])->on('price_lists')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['tenant_id', 'price_list_id', 'product_id']);
            $table->index(['tenant_id', 'product_id']);
        });
        TenantRls::enable('price_list_items');

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 80)->default('manual');
            $table->string('external_id', 160)->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('channel', 80)->nullable();
            $table->string('store', 120)->nullable();
            $table->string('status', 40)->default('completed');
            $table->char('currency', 3)->default('COP');
            $table->timestampTz('occurred_at');
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_total', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('margin', 14, 2)->nullable();
            $table->jsonb('promotion')->nullable();
            $table->jsonb('source_payload')->default('{}');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'source', 'external_id']);
            $table->index(['tenant_id', 'account_id', 'occurred_at']);
            $table->index(['tenant_id', 'channel', 'occurred_at']);
            $table->index(['tenant_id', 'occurred_at']);
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_tenant_account_fk FOREIGN KEY (tenant_id, account_id) REFERENCES accounts (tenant_id, id) ON DELETE SET NULL (account_id)');
        TenantRls::enable('orders');

        DB::statement('CREATE UNIQUE INDEX custom_records_tenant_id_id_unique ON custom_records (tenant_id, id)');
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('pet_record_id')->nullable();
            $table->string('external_id', 160)->nullable();
            $table->string('sku', 120)->nullable();
            $table->string('product_name');
            $table->decimal('quantity', 14, 3);
            $table->decimal('list_price', 14, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->jsonb('promotion')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'order_id'])->references(['tenant_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['tenant_id', 'product_id']);
            $table->index(['tenant_id', 'sku']);
        });
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_tenant_product_fk FOREIGN KEY (tenant_id, product_id) REFERENCES products (tenant_id, id) ON DELETE SET NULL (product_id)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_tenant_pet_fk FOREIGN KEY (tenant_id, pet_record_id) REFERENCES custom_records (tenant_id, id) ON DELETE SET NULL (pet_record_id)');
        TenantRls::enable('order_items');

        DB::statement('CREATE UNIQUE INDEX contacts_tenant_id_id_unique ON contacts (tenant_id, id)');
        Schema::create('contact_communication_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id');
            $table->string('channel', 40);
            $table->boolean('is_allowed')->default(false);
            $table->string('consent_status', 30)->default('unknown');
            $table->timestampTz('consented_at')->nullable();
            $table->string('consent_source', 160)->nullable();
            $table->string('legal_basis', 120)->nullable();
            $table->jsonb('preferences')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'contact_id'])->references(['tenant_id', 'id'])->on('contacts')->cascadeOnDelete();
            $table->unique(['tenant_id', 'contact_id', 'channel']);
            $table->index(['tenant_id', 'account_id', 'channel']);
        });
        TenantRls::enable('contact_communication_preferences');
    }

    public function down(): void
    {
        foreach (['contact_communication_preferences', 'order_items', 'orders', 'price_list_items', 'price_lists', 'products'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
        DB::statement('DROP INDEX IF EXISTS custom_records_tenant_id_id_unique');
        DB::statement('DROP INDEX IF EXISTS contacts_tenant_id_id_unique');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'document_type', 'document_number']);
            $table->dropColumn(['document_type', 'document_number', 'zone']);
        });
    }
};
