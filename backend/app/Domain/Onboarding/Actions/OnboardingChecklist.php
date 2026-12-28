<?php

namespace App\Domain\Onboarding\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Guided onboarding of a new tenant (phase 9): the steps that leave it
 * operating without technical help. Most steps check the tenant's real data
 * (it has users, accounts, products...), so a step done from its own screen
 * counts without coming back here. Steps can be skipped; skips and manual
 * confirmations live in tenants.settings.onboarding.
 *
 * Runs inside the tenant context (RLS).
 */
final class OnboardingChecklist
{
    /** Steps confirmed by hand rather than detected. */
    public const MANUAL = ['company'];

    /**
     * @return array{steps: list<array{key: string, title: string, description: string, href: string|null, done: bool, skipped: bool}>, done: int, total: int, percent: int, completed: bool, completed_at: string|null, started_at: string, minutes_to_complete: int|null}
     */
    public function handle(Tenant $tenant, User $user): array
    {
        $state = $this->state($tenant);
        $b2c = $tenant->hasModule('b2c');
        $b2b = $tenant->hasModule('b2b');

        $steps = [
            $this->step('company', 'Confirma los datos de tu empresa', 'Nombre, moneda, zona horaria e idioma con los que trabaja el CRM.', '/configuracion', in_array('company', $state['confirmed'], true)),
            $this->step('industry_pack', 'Elige la configuración de tu industria', 'Campos, segmentos, pipelines y plantillas listos para tu tipo de negocio.', null, $tenant->industry_pack !== null),
            $this->step('team', 'Invita a tu equipo', 'Crea los usuarios de tus asesores y administradores con su rol.', '/usuarios?nuevo=1', $tenant->users()->count() > 1),
            $this->step('accounts', 'Carga tus clientes', 'Importa un archivo CSV o Excel, o conecta tu sistema para sincronizarlos.', '/importaciones', Account::query()->exists()),
        ];
        if ($b2c || $b2b) {
            $steps[] = $this->step('catalog', 'Carga tu catálogo de productos', 'Productos y precios: la base de la recompra, las cotizaciones y los reportes.', '/catalogo', Product::query()->exists() || Integration::query()->exists());
        }
        if ($b2c) {
            $communications = CommunicationSettings::of($tenant);
            $steps[] = $this->step('channel', 'Conecta tu canal de mensajes', 'Bridge o la pasarela de WhatsApp, SMS o email con la que salen los recordatorios.', '/comunicaciones', $communications->gatewayConfigured() || BridgeSettings::of($tenant)->configured());
            $steps[] = $this->step('journeys', 'Activa tus journeys de recompra', 'Revisa las plantillas y activa los recordatorios automáticos.', '/comunicaciones', CommunicationJourney::query()->where('is_active', true)->exists());
        }
        if ($b2b) {
            $steps[] = $this->step('sales', 'Crea tu primera oportunidad', 'Revisa las etapas de tu pipeline y registra una oportunidad o un lead.', '/ventas/oportunidades?nuevo=1', Opportunity::query()->exists());
        }
        $steps[] = $this->step('security', 'Activa la verificación en dos pasos', 'Protege tu cuenta de administrador con un código de tu celular.', '/seguridad', $user->hasTwoFactorEnabled());
        $steps[] = $this->step('billing', 'Completa tus datos de facturación', 'A quién facturamos tu suscripción y a qué correo llegan las facturas.', '/suscripcion', ! empty(Subscription::query()->where('tenant_id', $tenant->id)->value('billing_email')));

        $steps = array_values(array_map(fn (array $step): array => [
            ...$step,
            'skipped' => ! $step['done'] && in_array($step['key'], $state['skipped'], true),
        ], $steps));

        $total = count($steps);
        $done = count(array_filter($steps, fn (array $step): bool => $step['done'] || $step['skipped']));
        $completedAt = $tenant->onboarding_completed_at;

        return [
            'steps' => $steps,
            'done' => $done,
            'total' => $total,
            'percent' => (int) floor(100 * $done / $total),
            'completed' => $completedAt !== null,
            'completed_at' => $completedAt?->toIso8601String(),
            'started_at' => $tenant->created_at->toIso8601String(),
            'minutes_to_complete' => $completedAt === null ? null : (int) $tenant->created_at->diffInMinutes($completedAt),
        ];
    }

    /** Marks onboarding as finished once every step is done or skipped (idempotent). */
    public function finishIfComplete(Tenant $tenant, User $user): bool
    {
        if ($tenant->onboarding_completed_at !== null) {
            return true;
        }
        $checklist = $this->handle($tenant, $user);
        if ($checklist['done'] < $checklist['total']) {
            return false;
        }
        $tenant->forceFill(['onboarding_completed_at' => Carbon::now()])->save();
        activity('tenancy')->performedOn($tenant)->event('onboarding_completed')->log('Primeros pasos completados');

        return true;
    }

    /** @return array{skipped: list<string>, confirmed: list<string>} */
    public function state(Tenant $tenant): array
    {
        $stored = $tenant->settings['onboarding'] ?? [];

        return [
            'skipped' => array_values(array_filter((array) ($stored['skipped'] ?? []), 'is_string')),
            'confirmed' => array_values(array_filter((array) ($stored['confirmed'] ?? []), 'is_string')),
        ];
    }

    /** @param array{skipped: list<string>, confirmed: list<string>} $state */
    public function saveState(Tenant $tenant, array $state): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'onboarding' => [
            'skipped' => array_values(array_unique($state['skipped'])),
            'confirmed' => array_values(array_unique($state['confirmed'])),
        ]];
        $tenant->save();
    }

    /** @return array{key: string, title: string, description: string, href: string|null, done: bool} */
    private function step(string $key, string $title, string $description, ?string $href, bool $done): array
    {
        return ['key' => $key, 'title' => $title, 'description' => $description, 'href' => $href, 'done' => $done];
    }
}
