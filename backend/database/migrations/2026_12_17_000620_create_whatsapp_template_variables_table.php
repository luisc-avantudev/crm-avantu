<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which CRM variable fills each variable of a Meta-approved WhatsApp template,
 * saved once per template (Bridge/Meta template id) and reused by journeys and
 * campaigns. The template itself lives in Bridge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_template_variables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 60);
            $table->string('template_id', 60);
            $table->string('template_name', 255);
            $table->string('language', 20);
            $table->jsonb('variables')->default('{}');
            $table->timestamps();
            $table->unique(['tenant_id', 'template_id']);
        });
        TenantRls::enable('whatsapp_template_variables');
    }

    public function down(): void
    {
        TenantRls::disable('whatsapp_template_variables');
        Schema::dropIfExists('whatsapp_template_variables');
    }
};
