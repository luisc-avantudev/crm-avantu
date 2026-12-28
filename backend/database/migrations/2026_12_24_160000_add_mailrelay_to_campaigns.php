<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email campaigns sent through Mailrelay: the company's account in Bridge and the
 * contact group they go to (its name is kept to show it without asking Bridge),
 * and the error Mailrelay gave, if any. Null in the ones sent by SMTP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->uuid('email_provider_profile_id')->nullable();
            $table->unsignedBigInteger('email_audience_id')->nullable();
            $table->string('email_audience_name', 255)->nullable();
            $table->string('provider_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropColumn(['email_provider_profile_id', 'email_audience_id', 'email_audience_name', 'provider_error']);
        });
    }
};
