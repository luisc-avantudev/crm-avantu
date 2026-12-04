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
            // Inbox queue that generated the task: upcoming_replenishment, overdue_repurchase, lagging_segments, upsell.
            $table->string('queue', 30)->nullable();
            $table->index(['tenant_id', 'assigned_to', 'completed_at', 'due_at']);
            $table->index(['tenant_id', 'channel', 'completed_at', 'due_at']);
            $table->index(['tenant_id', 'queue', 'completed_at', 'due_at']);
        });
        // Deleting a product or segment keeps the task history and only drops the link.
        DB::statement('ALTER TABLE account_activities ADD CONSTRAINT account_activities_product_fk FOREIGN KEY (tenant_id, product_id) REFERENCES products (tenant_id, id) ON DELETE SET NULL (product_id)');
        DB::statement('ALTER TABLE account_activities ADD CONSTRAINT account_activities_segment_fk FOREIGN KEY (tenant_id, segment_id) REFERENCES segments (tenant_id, id) ON DELETE SET NULL (segment_id)');
        DB::statement('CREATE UNIQUE INDEX account_activities_source_unique ON account_activities (tenant_id, source_key) WHERE source_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS account_activities_source_unique');
        Schema::table('account_activities', function (Blueprint $table): void {
            $table->dropForeign('account_activities_product_fk');
            $table->dropForeign('account_activities_segment_fk');
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropIndex(['tenant_id', 'assigned_to', 'completed_at', 'due_at']);
            $table->dropIndex(['tenant_id', 'channel', 'completed_at', 'due_at']);
            $table->dropIndex(['tenant_id', 'queue', 'completed_at', 'due_at']);
            $table->dropColumn(['product_id', 'segment_id', 'channel', 'outcome', 'outcome_note', 'source_key', 'queue']);
        });
    }
};
