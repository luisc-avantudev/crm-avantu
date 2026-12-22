<?php

use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp conversations of companies that answer through Bridge. Bridge has no
 * inbox: it hands over each message once, so the CRM keeps them. (With Chatwoot
 * nothing is stored here.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 60);
            // International number, digits only, or WhatsApp's own id when the contact hides the number.
            $table->string('contact_id', 100);
            $table->string('contact_name', 191)->nullable();
            $table->string('status', 20)->default('open');
            $table->unsignedInteger('unread_count')->default(0);
            // Opens WhatsApp's 24-hour window for free-form replies.
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->string('last_message_preview', 160)->nullable();
            $table->string('last_message_direction', 10)->nullable();
            $table->boolean('last_message_has_attachments')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'phone_number_id', 'contact_id']);
            $table->index(['tenant_id', 'phone_number_id', 'status', 'last_message_at']);
        });
        TenantRls::enable('whatsapp_conversations');

        Schema::create('whatsapp_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 10);
            $table->string('type', 30)->default('text');
            $table->text('body')->nullable();
            // What Bridge said about the file (Meta media id, type, name). The file itself is not downloaded.
            $table->jsonb('media')->nullable();
            // WhatsApp's id (wamid…); a reply gets it once Bridge reports it as sent.
            $table->string('provider_message_id', 191)->nullable();
            $table->string('bridge_message_id', 60)->nullable();
            $table->string('status', 20)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestampTz('occurred_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'provider_message_id']);
            $table->index(['tenant_id', 'conversation_id', 'id']);
            $table->index(['tenant_id', 'bridge_message_id']);
        });
        TenantRls::enable('whatsapp_messages');
    }

    public function down(): void
    {
        foreach (['whatsapp_messages', 'whatsapp_conversations'] as $table) {
            TenantRls::disable($table);
            Schema::dropIfExists($table);
        }
    }
};
