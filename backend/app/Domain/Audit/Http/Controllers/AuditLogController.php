<?php

namespace App\Domain\Audit\Http\Controllers;

use App\Domain\Audit\Http\Resources\ActivityResource;
use App\Domain\Audit\Models\Activity;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * @tags Auditoría
 */
class AuditLogController extends Controller
{
    /**
     * The tenant's audit log, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::AUDIT_VIEW);

        $activities = Activity::query()
            ->with('causer')
            ->when($request->string('log')->toString(), fn ($query, string $log) => $query->where('log_name', $log))
            ->latest('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 50))));

        return ActivityResource::collection($activities);
    }
}
