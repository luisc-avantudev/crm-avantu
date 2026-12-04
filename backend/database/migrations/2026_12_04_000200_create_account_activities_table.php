<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])
                ->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'account_id', 'occurred_at']);
            $table->index(['tenant_id', 'due_at', 'completed_at']);
        });
        TenantRls::enable('account_activities');
    }

    public function down(): void
    {
        TenantRls::disable('account_activities');
        Schema::dropIfExists('account_activities');
    }
};
