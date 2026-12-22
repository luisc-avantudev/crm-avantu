<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a company's front looks: its main color (#rrggbb) and its logo (a file
 * on the tenant disk). Null means the product's own look. See docs/personalizacion.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('brand_color', 7)->nullable();
            $table->string('brand_logo_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['brand_color', 'brand_logo_path']);
        });
    }
};
