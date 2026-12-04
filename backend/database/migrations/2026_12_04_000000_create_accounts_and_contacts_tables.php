<?php

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Database\TenantRls;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone', 40)->nullable();
            $table->jsonb('custom_fields')->default('{}');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'type', 'name']);
            $table->index(['tenant_id', 'email']);
        });
        TenantRls::enable('accounts');

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('job_title')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->foreign(['tenant_id', 'account_id'])
                ->references(['tenant_id', 'id'])->on('accounts')->cascadeOnDelete();
            $table->index(['tenant_id', 'account_id']);
            $table->index(['tenant_id', 'email']);
        });
        TenantRls::enable('contacts');

        // Existing tenants receive the new CRM permissions as part of the upgrade.
        Permissions::sync();
        $context = app(TenantContext::class);
        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($context): void {
            $context->run($tenant, function (): void {
                foreach (Permissions::defaultRoles() as $name => $permissions) {
                    $role = Role::query()->where('name', $name)->first();
                    if ($role !== null) {
                        $additions = Permission::query()
                            ->whereIn('name', $permissions)
                            ->where('guard_name', Permissions::GUARD)
                            ->get();
                        $role->syncPermissions($role->permissions->merge($additions)->unique('id'));
                    }
                }
            });
        });
    }

    public function down(): void
    {
        TenantRls::disable('contacts');
        TenantRls::disable('accounts');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('accounts');
    }
};
