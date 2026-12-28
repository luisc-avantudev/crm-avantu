<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points: a ledger of points earned and redeemed per account, the
 * rewards points are redeemed for, and every invoice event eSuite posts to the
 * webhook, kept as received. The balance is the sum of the ledger, never a
 * stored number. See docs/puntos.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_rewards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->unsignedInteger('points');
            // What the reward is worth, for reference.
            $table->decimal('value', 14, 2)->nullable();
            // Product code in eSuite: an invoice line with it and no charge redeems the reward.
            $table->string('product_code', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'product_code']);
        });
        TenantRls::enable('loyalty_rewards');

        Schema::create('loyalty_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 30)->default('esuite');
            $table->string('invoice_number', 100)->nullable();
            // The request body exactly as it came, so it can be read again once the format is confirmed.
            $table->text('payload');
            $table->string('status', 20)->default('received');
            $table->text('detail')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'invoice_number']);
        });
        TenantRls::enable('loyalty_events');

        Schema::create('loyalty_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->string('type', 20);
            // Signed: positive adds to the balance, negative takes from it.
            $table->integer('points');
            $table->string('source', 20)->default('manual');
            $table->string('invoice_number', 100)->nullable();
            $table->decimal('purchase_amount', 14, 2)->nullable();
            $table->unsignedBigInteger('reward_id')->nullable();
            // Name at the time, so the history survives a renamed reward.
            $table->string('reward_name', 160)->nullable();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'reward_id'])->references(['tenant_id', 'id'])->on('loyalty_rewards');
            $table->foreign(['tenant_id', 'event_id'])->references(['tenant_id', 'id'])->on('loyalty_events');
            $table->index(['tenant_id', 'account_id', 'occurred_at']);
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'invoice_number']);
        });
        // An invoice earns points once, whether it was typed by hand or came from the webhook.
        DB::statement("CREATE UNIQUE INDEX loyalty_movements_invoice_earns_once ON loyalty_movements (tenant_id, invoice_number) WHERE type = 'earn' AND invoice_number IS NOT NULL");
        TenantRls::enable('loyalty_movements');
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_movements');
        Schema::dropIfExists('loyalty_events');
        Schema::dropIfExists('loyalty_rewards');
    }
};
