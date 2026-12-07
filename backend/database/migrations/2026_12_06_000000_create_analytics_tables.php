<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: precalculated analytics.
 *
 * PostgreSQL materialized views do not support Row Level Security, and under
 * FORCE RLS a refresh only sees the rows of the tenant in context. So the
 * "materialized views" are tenant tables with RLS that a job rebuilds for each
 * tenant (RefreshAnalytics, nightly and on demand): same idea, same isolation
 * as every other table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_monthly_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->unsignedInteger('orders')->default(0);
            $table->decimal('revenue', 16, 2)->default(0);
            $table->unsignedInteger('active_customers')->default(0);
            $table->unsignedInteger('new_customers')->default(0);
            $table->unsignedInteger('returning_customers')->default(0);
            $table->unsignedInteger('customers_to_date')->default(0);
            $table->unsignedInteger('repeat_customers_to_date')->default(0);
            $table->decimal('repurchase_rate', 5, 2)->nullable();
            $table->decimal('avg_days_between_purchases', 10, 2)->nullable();
            $table->unsignedInteger('recurring_active_customers')->default(0);
            $table->unsignedInteger('recovered_accounts')->default(0);
            $table->unsignedInteger('recovered_after_reminder')->default(0);
            $table->unsignedInteger('estimate_evaluated')->default(0);
            $table->decimal('estimate_mae_days', 10, 2)->nullable();
            $table->decimal('estimate_within_tolerance', 5, 2)->nullable();
            $table->unsignedInteger('reminders_sent')->default(0);
            $table->unsignedInteger('reminders_delivered')->default(0);
            $table->unsignedInteger('reminders_replied')->default(0);
            $table->unsignedInteger('reminders_converted')->default(0);
            $table->timestampTz('refreshed_at');
            $table->unique(['tenant_id', 'month']);
        });
        TenantRls::enable('analytics_monthly_metrics');

        Schema::create('analytics_cohorts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('cohort_month');
            $table->unsignedSmallInteger('months_since');
            $table->unsignedInteger('cohort_size');
            $table->unsignedInteger('active_customers');
            $table->unsignedInteger('orders');
            $table->decimal('revenue', 16, 2)->default(0);
            $table->timestampTz('refreshed_at');
            $table->unique(['tenant_id', 'cohort_month', 'months_since']);
        });
        TenantRls::enable('analytics_cohorts');

        Schema::create('analytics_segment_transitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->unsignedBigInteger('from_segment_id')->nullable();
            $table->unsignedBigInteger('to_segment_id')->nullable();
            $table->unsignedInteger('accounts');
            $table->timestampTz('refreshed_at');
            $table->index(['tenant_id', 'month']);
        });
        TenantRls::enable('analytics_segment_transitions');

        Schema::create('analytics_journey_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->unsignedBigInteger('journey_id');
            $table->string('group', 12);
            $table->unsignedInteger('units');
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('replied')->default(0);
            $table->unsignedInteger('converted')->default(0);
            $table->decimal('revenue', 16, 2)->default(0);
            $table->timestampTz('refreshed_at');
            $table->unique(['tenant_id', 'month', 'journey_id', 'group']);
        });
        TenantRls::enable('analytics_journey_results');

        // Lookups the refresh makes per order and per reminder.
        Schema::table('order_items', fn (Blueprint $table) => $table->index(['tenant_id', 'order_id']));
        Schema::table('communication_messages', fn (Blueprint $table) => $table->index(['tenant_id', 'account_id', 'sent_at']));
    }

    public function down(): void
    {
        Schema::table('communication_messages', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'account_id', 'sent_at']));
        Schema::table('order_items', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'order_id']));
        foreach (['analytics_journey_results', 'analytics_segment_transitions', 'analytics_cohorts', 'analytics_monthly_metrics'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
    }
};
