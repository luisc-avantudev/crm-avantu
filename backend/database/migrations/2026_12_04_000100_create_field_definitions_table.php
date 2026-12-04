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
        Schema::create('field_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type', 40)->default('account');
            $table->string('key', 80);
            $table->string('label', 120);
            $table->string('type', 20);
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->jsonb('options')->default('[]');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'entity_type', 'key']);
            $table->index(['tenant_id', 'entity_type', 'is_active', 'position']);
        });
        TenantRls::enable('field_definitions');

        DB::statement('CREATE INDEX accounts_custom_fields_gin ON accounts USING GIN (custom_fields)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS accounts_custom_fields_gin');
        TenantRls::disable('field_definitions');
        Schema::dropIfExists('field_definitions');
    }
};
