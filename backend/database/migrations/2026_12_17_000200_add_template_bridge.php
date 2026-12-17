<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A WhatsApp journey template linked to a Meta-approved template in Bridge: line,
 * template name, language, its text and which CRM variable fills each of its variables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communication_templates', function (Blueprint $table): void {
            $table->jsonb('bridge')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('communication_templates', function (Blueprint $table): void {
            $table->dropColumn('bridge');
        });
    }
};
