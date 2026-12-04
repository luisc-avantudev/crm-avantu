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
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('category', 160)->nullable();
            $table->string('brand', 160)->nullable();
            $table->string('presentation', 160)->nullable();
        });

        Schema::create('account_product_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('purchase_count')->default(0);
            $table->decimal('average_days', 10, 2)->nullable();
            $table->decimal('standard_deviation_days', 10, 2)->nullable();
            $table->string('pattern', 24)->default('insufficient_data');
            $table->string('cycle_source', 24)->default('product_default');
            $table->unsignedSmallInteger('cycle_days')->nullable();
            $table->unsignedSmallInteger('reminder_days')->nullable();
            $table->timestampTz('last_order_at')->nullable();
            $table->timestampTz('next_estimated_at')->nullable();
            $table->timestampTz('reminder_at')->nullable();
            $table->string('habitual_brand', 160)->nullable();
            $table->string('habitual_presentation', 160)->nullable();
            $table->string('substitute_group', 120)->nullable();
            $table->boolean('brand_changed')->default(false);
            $table->boolean('presentation_changed')->default(false);
            $table->boolean('substitute_changed')->default(false);
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['tenant_id', 'account_id', 'product_id']);
            $table->index(['tenant_id', 'reminder_at']);
            $table->index(['tenant_id', 'account_id', 'next_estimated_at']);
        });
        TenantRls::enable('account_product_cycles');

        Schema::create('account_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->decimal('churn_risk', 5, 2)->default(0);
            $table->decimal('second_purchase_probability', 5, 2)->default(0);
            $table->decimal('promo_sensitivity', 5, 2)->default(0);
            $table->decimal('priority', 5, 2)->default(0);
            $table->unsignedInteger('total_orders')->default(0);
            $table->decimal('average_order_value', 14, 2)->default(0);
            $table->timestampTz('last_order_at')->nullable();
            $table->jsonb('components')->default('{}');
            $table->timestampTz('calculated_at')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->unique(['tenant_id', 'account_id']);
            $table->index(['tenant_id', 'priority']);
            $table->index(['tenant_id', 'churn_risk']);
        });
        TenantRls::enable('account_scores');

        Schema::create('segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->jsonb('rules')->default('{"operator":"and","conditions":[]}');
            $table->boolean('is_active')->default(true);
            $table->timestampTz('evaluated_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->index(['tenant_id', 'is_active', 'name']);
        });
        TenantRls::enable('segments');

        Schema::create('segment_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('segment_id');
            $table->unsignedBigInteger('account_id');
            $table->timestampTz('entered_at');
            $table->timestampTz('exited_at')->nullable();
            $table->jsonb('snapshot')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'segment_id'])->references(['tenant_id', 'id'])->on('segments')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'segment_id', 'exited_at']);
            $table->index(['tenant_id', 'account_id', 'entered_at']);
        });
        TenantRls::enable('segment_memberships');
        DB::statement('CREATE UNIQUE INDEX segment_memberships_current_unique ON segment_memberships (tenant_id, segment_id, account_id) WHERE exited_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS segment_memberships_current_unique');
        foreach (['segment_memberships', 'segments', 'account_scores', 'account_product_cycles'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['category', 'brand', 'presentation']);
        });
    }
};
