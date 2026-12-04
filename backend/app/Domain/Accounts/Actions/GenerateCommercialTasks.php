<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class GenerateCommercialTasks
{
    public function handle(): int
    {
        $tenantId = (int) app(TenantContext::class)->getOrFail()->getKey();
        $allCycles = AccountProductCycle::query()->whereNotNull('reminder_at')->with('product:id,name', 'account:id,name')->get();
        $activeKeys = $allCycles->map(fn ($cycle) => 'replenishment-cycle:'.$cycle->account_id.':'.$cycle->product_id.':'.$cycle->last_order_at?->format('YmdHis'))->all();
        $cycles = $allCycles->filter(fn ($cycle) => $cycle->reminder_at <= now()->addDays(7));
        $obsolete = DB::table('account_activities')->where('tenant_id', $tenantId)->where('type', 'task')->whereNull('completed_at')->where('source_key', 'like', 'replenishment-cycle:%');
        if ($activeKeys !== []) {
            $obsolete->whereNotIn('source_key', $activeKeys);
        }
        $obsolete->update(['completed_at' => now(), 'outcome' => 'purchase', 'outcome_note' => 'Ciclo actualizado tras una nueva compra.', 'updated_at' => now()]);
        $created = 0;
        foreach ($cycles as $cycle) {
            $membership = DB::table('segment_memberships')->where('tenant_id', $tenantId)->where('account_id', $cycle->account_id)->whereNull('exited_at')->orderByDesc('entered_at')->value('segment_id');
            $key = 'replenishment-cycle:'.$cycle->account_id.':'.$cycle->product_id.':'.$cycle->last_order_at?->format('YmdHis');
            $inserted = DB::table('account_activities')->insertOrIgnore([
                'tenant_id' => $tenantId, 'account_id' => $cycle->account_id, 'type' => 'task', 'title' => 'Contactar por reposición: '.($cycle->product?->name ?? 'producto habitual'),
                'description' => 'Seguimiento sugerido según el ciclo de compra estimado.', 'occurred_at' => now(), 'due_at' => $cycle->reminder_at,
                'product_id' => $cycle->product_id, 'segment_id' => $membership, 'channel' => 'phone', 'source_key' => $key, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $created += (int) $inserted;
        }

        return $created;
    }
}
