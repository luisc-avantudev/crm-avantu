<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data forms ("enlaces mágicos"): a form the tenant designs to ask its customers
 * for data the CRM lacks (for example their pets), and the personal links sent to
 * each account. The token of a link identifies the account, so nothing has to be
 * matched when the customer answers. See docs/formularios.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_forms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('name', 160);
            $table->string('title', 160);
            $table->text('intro')->nullable();
            $table->text('thanks')->nullable();
            // Account data to ask for: built-in (email, phone, zone) and custom fields.
            $table->jsonb('account_fields')->default('[]');
            // Records of a custom object to fill (for example the pets), and which fields.
            $table->unsignedBigInteger('object_type_id')->nullable();
            $table->jsonb('object_fields')->default('[]');
            $table->boolean('allow_multiple')->default(true);
            $table->string('verification', 30)->default('document_last4');
            $table->unsignedSmallInteger('link_days')->default(15);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
            $table->foreign(['tenant_id', 'object_type_id'])->references(['tenant_id', 'id'])->on('custom_object_types')->nullOnDelete();
        });
        TenantRls::enable('data_forms');

        Schema::create('data_form_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('form_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('token', 40);
            // Where the link was sent from: campaign, journey or manual.
            $table->string('source', 20)->default('manual');
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('opened_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->unsignedInteger('submissions')->default(0);
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            // Short session after the customer passes the check (hash only).
            $table->string('session_hash', 64)->nullable();
            $table->timestampTz('session_expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'token']);
            $table->foreign(['tenant_id', 'form_id'])->references(['tenant_id', 'id'])->on('data_forms')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'form_id', 'account_id']);
            $table->index(['tenant_id', 'form_id', 'submitted_at']);
        });
        TenantRls::enable('data_form_links');

        Schema::table('campaigns', function (Blueprint $table): void {
            $table->unsignedBigInteger('form_id')->nullable();
            $table->foreign(['tenant_id', 'form_id'])->references(['tenant_id', 'id'])->on('data_forms')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'form_id']);
            $table->dropColumn('form_id');
        });
        Schema::dropIfExists('data_form_links');
        Schema::dropIfExists('data_forms');
    }
};
