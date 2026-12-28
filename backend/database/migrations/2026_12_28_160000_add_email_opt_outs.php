<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email opt-outs in step with Bridge, and the retry Bridge offers for the emails
 * it knows for sure were refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table): void {
            // Applied to the consent only the first time, so a later consent is not withdrawn again.
            $table->timestamp('unsubscribed_at')->nullable();
        });
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->jsonb('email_retry')->nullable();
        });
        Schema::table('contact_communication_preferences', function (Blueprint $table): void {
            // Fingerprint of the address and Bridge key this withdrawal was registered with.
            $table->string('bridge_opt_out', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn('unsubscribed_at'));
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('email_retry'));
        Schema::table('contact_communication_preferences', fn (Blueprint $table) => $table->dropColumn('bridge_opt_out'));
    }
};
