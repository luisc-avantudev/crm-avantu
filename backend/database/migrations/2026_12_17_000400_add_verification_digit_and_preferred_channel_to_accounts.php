<?php

use App\Domain\Accounts\Support\VerificationDigit;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - verification_digit: the DIAN check digit, worked out from the document
 *   number every time the account is saved (not asked for, not shown).
 * - preferred_channel: how the customer prefers to be contacted (email,
 *   whatsapp, sms, phone). Customers that come from eSuite start with email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('verification_digit', 1)->nullable();
            $table->string('preferred_channel', 20)->nullable();
        });

        // Fill the check digit of the accounts that already exist. accounts is under
        // RLS: look inside each tenant.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::transaction(function () use ($tenantId): void {
                DB::statement('SELECT set_config(?, ?, true)', [TenantContext::SETTING, (string) $tenantId]);
                DB::table('accounts')->where('tenant_id', $tenantId)->whereNotNull('document_number')
                    ->select(['id', 'document_number'])->orderBy('id')
                    ->chunkById(1000, function ($rows): void {
                        foreach ($rows as $row) {
                            $digit = VerificationDigit::of($row->document_number);
                            if ($digit !== null) {
                                DB::table('accounts')->where('id', $row->id)->update(['verification_digit' => $digit]);
                            }
                        }
                    });
            });
        }
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['verification_digit', 'preferred_channel']);
        });
    }
};
