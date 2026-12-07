<?php

namespace App\Domain\Onboarding\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\IndustryPacks\Actions\ApplyIndustryPack;
use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Onboarding\Actions\OnboardingChecklist;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guided onboarding for the tenant's administrators: the checklist, skipping
 * steps and choosing the industry pack when the superadmin did not apply one.
 *
 * @tags Primeros pasos
 */
class OnboardingController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly OnboardingChecklist $checklist,
    ) {}

    /**
     * The checklist, and the packs the tenant can choose while it has none.
     *
     * @response array{data: array{steps: list<array{key: string, title: string, description: string, href: string|null, done: bool, skipped: bool}>, done: int, total: int, percent: int, completed: bool, completed_at: string|null, started_at: string, minutes_to_complete: int|null, industry_pack: string|null, available_packs: list<array<string, mixed>>}}
     */
    public function show(Request $request, IndustryPacks $packs): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $this->context->getOrFail();

        return $this->respond($tenant, $this->user($request), $packs);
    }

    /** Skip a step (or undo the skip with skipped=false). */
    public function skip(Request $request, string $step, IndustryPacks $packs): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $this->context->getOrFail();
        $this->assertStep($tenant, $this->user($request), $step);
        $skipped = $request->boolean('skipped', true);

        $state = $this->checklist->state($tenant);
        $state['skipped'] = $skipped ? [...$state['skipped'], $step] : array_values(array_diff($state['skipped'], [$step]));
        $this->checklist->saveState($tenant, $state);
        $this->checklist->finishIfComplete($tenant, $this->user($request));

        return $this->respond($tenant->refresh(), $this->user($request), $packs);
    }

    /** Confirm a step that is not detected from data (the company details). */
    public function confirm(Request $request, string $step, IndustryPacks $packs): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $this->context->getOrFail();
        abort_unless(in_array($step, OnboardingChecklist::MANUAL, true), 404);

        $state = $this->checklist->state($tenant);
        $state['confirmed'][] = $step;
        $this->checklist->saveState($tenant, $state);
        $this->checklist->finishIfComplete($tenant, $this->user($request));

        return $this->respond($tenant->refresh(), $this->user($request), $packs);
    }

    /** Apply an industry pack chosen by the tenant (only while it has none). */
    public function applyPack(Request $request, ApplyIndustryPack $apply, IndustryPacks $packs): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $this->context->getOrFail();
        $data = $request->validate(['industry_pack' => ['required', 'string', Rule::in($packs->keys())]]);
        if ($tenant->industry_pack !== null) {
            throw ValidationException::withMessages(['industry_pack' => 'Tu empresa ya tiene una configuración de industria. Para cambiarla, escribe a soporte.']);
        }

        $apply->handle($tenant, $data['industry_pack']);
        $this->checklist->finishIfComplete($tenant->refresh(), $this->user($request));

        return $this->respond($tenant->refresh(), $this->user($request), $packs);
    }

    /** Finish onboarding now, even with steps left (hides the guide). */
    public function finish(Request $request, IndustryPacks $packs): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $this->context->getOrFail();
        if ($tenant->onboarding_completed_at === null) {
            $tenant->forceFill(['onboarding_completed_at' => now()])->save();
            activity('tenancy')->performedOn($tenant)->event('onboarding_completed')->log('Primeros pasos cerrados');
        }

        return $this->respond($tenant->refresh(), $this->user($request), $packs);
    }

    private function respond(Tenant $tenant, User $user, IndustryPacks $packs): JsonResponse
    {
        $available = $tenant->industry_pack !== null ? [] : array_values(array_filter(
            $packs->summaries(),
            fn (array $pack): bool => array_filter($pack['requires_modules'], fn (string $module): bool => ! $tenant->hasModule($module)) === [],
        ));

        return response()->json(['data' => [
            ...$this->checklist->handle($tenant, $user),
            'industry_pack' => $tenant->industry_pack,
            'available_packs' => $available,
        ]]);
    }

    private function assertStep(Tenant $tenant, User $user, string $step): void
    {
        $keys = array_column($this->checklist->handle($tenant, $user)['steps'], 'key');
        abort_unless(in_array($step, $keys, true), 404);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
