<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM template (Comunicaciones → Plantillas) an email or SMS campaign started
 * from. The campaign keeps its own copy of the text; this only records where it
 * came from, and is emptied if the template is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->unsignedBigInteger('message_template_id')->nullable();
        });
        DB::statement('ALTER TABLE campaigns ADD CONSTRAINT campaigns_message_template_fk FOREIGN KEY (tenant_id, message_template_id) REFERENCES communication_templates (tenant_id, id) ON DELETE SET NULL (message_template_id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE campaigns DROP CONSTRAINT IF EXISTS campaigns_message_template_fk');
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropColumn('message_template_id');
        });
    }
};
