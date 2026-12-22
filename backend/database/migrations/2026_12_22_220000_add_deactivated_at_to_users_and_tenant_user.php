<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access can be turned off without deleting anyone: in one company
 * (tenant_user, by its administrators) or in the whole platform (users, by
 * the platform administrator). Null means active.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_user', function (Blueprint $table): void {
            $table->timestamp('deactivated_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('deactivated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_user', function (Blueprint $table): void {
            $table->dropColumn('deactivated_at');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('deactivated_at');
        });
    }
};
