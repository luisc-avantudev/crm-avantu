<?php

namespace App\Domain\Accounts\Jobs;

use App\Domain\Accounts\Models\TenantExport;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

class ExportTenantDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $exportId) {}

    public function handle(): void
    {
        $export = TenantExport::query()->findOrFail($this->exportId);
        $export->update(['status' => 'processing']);
        $tenant = $this->withoutSecrets(Tenant::query()->findOrFail($export->tenant_id)->makeVisible('settings')->toArray());
        $tables = DB::select("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = 'tenant_id' ORDER BY table_name");
        $data = [];
        foreach ($tables as $table) {
            $name = (string) $table->table_name;
            if (in_array($name, ['data_imports', 'tenant_exports'], true) || preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1) {
                continue;
            }
            $data[$name] = DB::table($name)->get()->map(static fn ($row) => (array) $row)->all();
        }

        $members = DB::table('tenant_user')->where('tenant_id', $export->tenant_id)->get();
        $userIds = $members->pluck('user_id')->all();
        $data['tenant_user'] = $members->map(static fn ($row) => (array) $row)->all();
        $data['tenant_users'] = DB::table('users')->whereIn('id', $userIds)->get(['id', 'name', 'email', 'created_at'])->map(static fn ($row) => (array) $row)->all();
        $roles = DB::table('roles')->where('tenant_id', $export->tenant_id)->pluck('id')->all();
        $permissionIds = DB::table('role_has_permissions')->whereIn('role_id', $roles)->pluck('permission_id')->unique()->all();
        $data['role_has_permissions'] = DB::table('role_has_permissions')->whereIn('role_id', $roles)->get()->map(static fn ($row) => (array) $row)->all();
        $data['permissions'] = DB::table('permissions')->whereIn('id', $permissionIds)->get(['id', 'name', 'guard_name'])->map(static fn ($row) => (array) $row)->all();

        $temporary = tempnam(sys_get_temp_dir(), 'crm-export-');
        if ($temporary === false) {
            throw new \RuntimeException('No se pudo preparar el archivo de exportación.');
        }
        $zip = new ZipArchive;
        try {
            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('No se pudo crear el archivo ZIP.');
            }
            $zip->addFromString('tenant.json', json_encode($tenant, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->addFromString('data.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->close();
            $path = 'exports/'.now()->format('Ymd_His').'_tenant_'.$export->tenant_id.'.zip';
            $archive = file_get_contents($temporary);
            if (! is_string($archive) || ! Storage::disk('tenant')->put($path, $archive)) {
                throw new \RuntimeException('No se pudo guardar el archivo de exportación.');
            }
            $export->update(['path' => $path, 'status' => 'completed', 'completed_at' => now(), 'error' => null]);
        } catch (Throwable $exception) {
            $export->update(['status' => 'failed', 'error' => 'No se pudo generar la exportación.']);
            throw $exception;
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Gateway credentials stay in the platform: the export is a file anyone with it can read.
     *
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    private function withoutSecrets(array $tenant): array
    {
        $gateway = $tenant['settings']['communications']['gateway'] ?? null;
        if (is_array($gateway)) {
            foreach (['token', 'webhook_secret'] as $secret) {
                if (isset($gateway[$secret])) {
                    $gateway[$secret] = '[removed]';
                }
            }
            $tenant['settings']['communications']['gateway'] = $gateway;
        }

        if (isset($tenant['settings']['loyalty']['webhook_token'])) {
            $tenant['settings']['loyalty']['webhook_token'] = '[removed]';
        }

        return $tenant;
    }

    public function failed(Throwable $exception): void
    {
        TenantExport::query()->whereKey($this->exportId)->update(['status' => 'failed', 'error' => 'No se pudo generar la exportación.', 'completed_at' => now()]);
    }
}
