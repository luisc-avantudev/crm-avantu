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
        Schema::create('custom_object_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('label', 120);
            $table->string('plural_label', 120);
            $table->boolean('is_catalog')->default(false);
            $table->jsonb('fields')->default('[]');
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
            $table->unique(['tenant_id', 'id']);
        });
        TenantRls::enable('custom_object_types');

        Schema::create('custom_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('object_type_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->jsonb('data')->default('{}');
            $table->timestamps();
            $table->foreign(['tenant_id', 'object_type_id'])
                ->references(['tenant_id', 'id'])->on('custom_object_types')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'account_id'])
                ->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'object_type_id', 'account_id']);
        });
        TenantRls::enable('custom_records');
        DB::statement('CREATE INDEX custom_records_data_gin ON custom_records USING GIN (data)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS custom_records_data_gin');
        TenantRls::disable('custom_records');
        TenantRls::disable('custom_object_types');
        Schema::dropIfExists('custom_records');
        Schema::dropIfExists('custom_object_types');
    }
};
