<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Accounts\Models\AccountActivity;

/** Writes B2B sales events (conversions, stage changes, quotes) on the account timeline. */
final class RecordSalesActivity
{
    public function handle(int $accountId, string $title, ?string $description = null, string $type = 'note'): void
    {
        AccountActivity::query()->create([
            'account_id' => $accountId,
            'actor_id' => auth()->id(),
            'type' => $type,
            'title' => mb_substr($title, 0, 255),
            'description' => $description,
            'occurred_at' => now(),
        ]);
    }
}
