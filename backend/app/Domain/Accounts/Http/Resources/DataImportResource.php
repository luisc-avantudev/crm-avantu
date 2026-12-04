<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\DataImport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DataImport */
class DataImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'headers' => $this->headers,
            'status' => $this->status,
            'total_rows' => $this->total_rows,
            'imported_rows' => $this->imported_rows,
            'failed_rows' => $this->failed_rows,
            'errors' => $this->errors,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
        ];
    }
}
