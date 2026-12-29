<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * document_key: the document number without dots, dashes or spaces, in upper
 * case, so "1.020.300" and "1020300" are the same customer. PostgreSQL works it
 * out (generated column), so no write path can leave it out of date. It is a
 * plain column, not an index on an expression, because RLS keeps such an index
 * from being used. The index is not unique on purpose: companies already have
 * repeated documents, and those are shown to the team instead of blocked.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE accounts ADD COLUMN document_key varchar(80) GENERATED ALWAYS AS (NULLIF(regexp_replace(upper(document_number), '[^A-Z0-9]', '', 'g'), '')) STORED");
        Schema::table('accounts', fn (Blueprint $table) => $table->index(['tenant_id', 'document_key']));
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'document_key']);
            $table->dropColumn('document_key');
        });
    }
};
