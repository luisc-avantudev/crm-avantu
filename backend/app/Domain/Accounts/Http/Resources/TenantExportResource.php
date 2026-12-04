<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\TenantExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TenantExport */
class TenantExportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'error' => $this->error,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
            'download_url' => $this->status === 'completed' ? route('tenant-exports.download', ['export' => $this->id]) : null,
        ];
    }
}
