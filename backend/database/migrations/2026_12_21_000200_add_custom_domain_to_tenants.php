<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's own domain for the CRM (e.g. crm.laholandapets.com), besides
 * its {slug} subdomain. Set by the platform administrator; it only serves the
 * company once a DNS record proves the company owns it (custom_domain_verified_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('custom_domain', 253)->nullable()->unique();
            $table->string('custom_domain_token', 64)->nullable();
            $table->timestamp('custom_domain_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['custom_domain', 'custom_domain_token', 'custom_domain_verified_at']);
        });
    }
};
