<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_activities', function (Blueprint $table): void {
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('segment_id')->nullable();
            $table->string('channel', 20)->nullable();
            $table->string('outcome', 30)->nullable();
            $table->text('outcome_note')->nullable();
            $table->string('source_key', 180)->nullable();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['tenant_id', 'segment_id'])->references(['tenant_id', 'id'])->on('segments')->restrictOnDelete();
            $table->index(['tenant_id', 'assigned_to', 'completed_at', 'due_at']);
            $table->index(['tenant_id', 'channel', 'completed_at', 'due_at']);
        });
        DB::statement('CREATE UNIQUE INDEX account_activities_source_unique ON account_activities (tenant_id, source_key) WHERE source_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS account_activities_source_unique');
        Schema::table('account_activities', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'product_id']);
            $table->dropForeign(['tenant_id', 'segment_id']);
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropIndex(['tenant_id', 'assigned_to', 'completed_at', 'due_at']);
            $table->dropIndex(['tenant_id', 'channel', 'completed_at', 'due_at']);
            $table->dropColumn(['product_id', 'segment_id', 'channel', 'outcome', 'outcome_note', 'source_key']);
        });
    }
};
