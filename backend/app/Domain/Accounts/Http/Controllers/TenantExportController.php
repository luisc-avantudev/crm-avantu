<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\TenantExportResource;
use App\Domain\Accounts\Jobs\ExportTenantDataJob;
use App\Domain\Accounts\Models\TenantExport;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** @tags Exportación */
class TenantExportController extends Controller
{
    public function store(Request $request): TenantExportResource
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $export = TenantExport::query()->create(['requested_by' => $request->user()?->getKey(), 'status' => 'queued']);
        ExportTenantDataJob::dispatch($export->getKey());

        return new TenantExportResource($export);
    }

    public function show(int $export): TenantExportResource
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return new TenantExportResource(TenantExport::query()->findOrFail($export));
    }

    public function download(int $export): mixed
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $record = TenantExport::query()->findOrFail($export);
        abort_unless($record->status === 'completed' && $record->path !== null, 409);

        return Storage::disk('tenant')->download($record->path, 'crm-export.zip');
    }
}
