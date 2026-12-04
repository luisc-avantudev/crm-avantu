<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name');
            $table->string('path');
            $table->string('extension', 10);
            $table->jsonb('headers')->nullable();
            $table->jsonb('mapping')->nullable();
            $table->string('status', 30)->default('awaiting_mapping');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->jsonb('errors')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });
        TenantRls::enable('data_imports');

        Schema::create('tenant_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('path')->nullable();
            $table->string('status', 20)->default('queued');
            $table->text('error')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });
        TenantRls::enable('tenant_exports');
    }

    public function down(): void
    {
        TenantRls::disable('tenant_exports');
        TenantRls::disable('data_imports');
        Schema::dropIfExists('tenant_exports');
        Schema::dropIfExists('data_imports');
    }
};
