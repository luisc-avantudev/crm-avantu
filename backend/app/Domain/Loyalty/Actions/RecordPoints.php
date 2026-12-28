<?php

namespace App\Domain\Loyalty\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way points move. Locks the account, so two redemptions at once
 * cannot spend the same points, and never lets the balance go below zero.
 */
final class RecordPoints
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  int  $points  how many points; only an adjustment can be negative
     * @param  array<string, mixed>  $details  the other columns of the movement
     */
    public function handle(Account $account, string $type, int $points, array $details = []): LoyaltyMovement
    {
        if ($type !== LoyaltyMovement::ADJUST && $points < 1) {
            throw ValidationException::withMessages(['points' => 'Escribe al menos 1 punto.']);
        }
        $signed = $type === LoyaltyMovement::REDEEM ? -$points : $points;

        return DB::transaction(function () use ($account, $type, $signed, $details): LoyaltyMovement {
            Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $minimum = LoyaltySettings::of($this->context->getOrFail())->minRedeemPoints;
            if ($type === LoyaltyMovement::REDEEM && -$signed < $minimum) {
                throw ValidationException::withMessages(['points' => "Se redimen puntos a partir de {$minimum}."]);
            }
            $balance = LoyaltyMovement::balanceOf($account->id);
            if ($signed < 0 && $balance + $signed < 0) {
                throw ValidationException::withMessages(['points' => "El cliente tiene {$balance} puntos: no alcanzan para descontar ".-$signed.'.']);
            }

            return LoyaltyMovement::query()->create([
                'source' => 'manual', 'occurred_at' => now(), ...$details,
                'account_id' => $account->id, 'type' => $type, 'points' => $signed,
            ]);
        });
    }
}
