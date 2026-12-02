<?php

namespace App\Domain\Audit\Http\Resources;

use App\Domain\Audit\Models\Activity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Activity
 */
class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $causer = $this->causer;

        return [
            'id' => $this->id,
            'log' => $this->log_name,
            'event' => $this->event,
            'description' => $this->description,
            'subject_type' => $this->subject_type === null ? null : class_basename($this->subject_type),
            'subject_id' => $this->subject_id,
            /** @var array{id: int, name: string, email: string}|null */
            'causer' => $causer instanceof User ? ['id' => $causer->id, 'name' => $causer->name, 'email' => $causer->email] : null,
            /** @var array<string, mixed> */
            'properties' => (object) ($this->properties?->all() ?? []),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
