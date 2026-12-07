<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Phase 9: SaaS product.
|
| `subscriptions` and `subscription_invoices` are platform tables, like
| `tenants`: the billing run and the superadmin read them across tenants,
| with no tenant context, and a suspended tenant has no context at all.
| They have no RLS; tenant endpoints always filter them by the current
| tenant explicitly (see App\Domain\Billing).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('industry_pack', 60)->nullable()->after('plan');
            $table->timestamp('pack_applied_at')->nullable()->after('industry_pack');
            $table->timestamp('onboarding_completed_at')->nullable()->after('trial_ends_at');
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('plan', 50);
            $table->string('status', 20)->index();
            $table->string('billing_cycle', 10)->default('monthly');
            $table->decimal('price', 14, 2)->default(0);
            $table->char('currency', 3);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable()->index();
            $table->timestamp('past_due_since')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->string('gateway', 30)->default('manual');
            $table->string('gateway_ref')->nullable();
            $table->string('billing_name')->nullable();
            $table->string('billing_email')->nullable();
            $table->string('billing_tax_id', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30)->unique();
            $table->string('plan', 50);
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('status', 20)->index();
            $table->date('due_on');
            $table->timestamp('paid_at')->nullable();
            $table->string('gateway', 30)->default('manual');
            $table->string('gateway_ref')->nullable();
            $table->string('payment_method', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['subscription_id', 'period_start']);
            $table->index(['tenant_id', 'status', 'due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
        Schema::dropIfExists('subscriptions');

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['industry_pack', 'pack_applied_at', 'onboarding_completed_at']);
        });
    }
};
