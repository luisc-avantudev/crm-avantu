<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Models\Lead;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * B2B sales report for a period (dates in the tenant's time zone):
 *
 *  - funnel: open opportunities per stage of the pipeline (today), plus the
 *    ones won and lost in the period, with amount and weighted amount;
 *  - win rate: won ÷ (won + lost) among opportunities closed in the period;
 *  - sales cycle: days from creation to won, average and median;
 *  - forecast of a month: won so far + open opportunities expected to close
 *    that month, weighted by their stage probability, per advisor;
 *  - per advisor, loss reasons and lead conversion.
 */
final class BuildSalesReport
{
    public function __construct(private readonly TenantContext $context, private readonly EnsureDefaultPipeline $pipelines) {}

    /** @return array<string, mixed> */
    public function handle(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $month, ?int $pipelineId = null, ?int $ownerId = null): array
    {
        $tenant = $this->context->getOrFail();
        $pipeline = $pipelineId !== null ? SalesPipeline::query()->findOrFail($pipelineId) : $this->pipelines->handle();
        $stages = $pipeline->stages()->get()->keyBy('id');
        $start = $from->startOfDay()->utc();
        $end = $to->endOfDay()->utc();
        $monthStart = $month->startOfMonth();
        $monthEnd = $month->endOfMonth();

        $base = fn () => Opportunity::query()->where('pipeline_id', $pipeline->id)->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId));
        $open = $base()->where('status', 'open')->get();
        $closed = $base()->whereIn('status', ['won', 'lost'])->whereBetween('closed_at', [$start, $end])->get();
        $won = $closed->where('status', 'won');
        $lost = $closed->where('status', 'lost');
        $forecastOpen = $open->filter(fn (Opportunity $item) => $item->expected_close_date !== null && $item->expected_close_date->between($monthStart, $monthEnd));
        $monthWon = $base()->where('status', 'won')->whereBetween('closed_at', [$monthStart->utc(), $monthEnd->utc()])->get();

        $probability = fn (Opportunity $item): int => $stages->get($item->stage_id)->probability ?? 0;
        $weighted = fn (Collection $items): float => round($items->sum(fn (Opportunity $item) => (float) $item->amount * $probability($item) / 100), 2);
        $amount = fn (Collection $items): float => round($items->sum(fn (Opportunity $item) => (float) $item->amount), 2);
        $cycle = fn (Collection $items): array => $this->cycle($items);

        $funnel = $stages->values()->map(function (SalesStage $stage) use ($open, $won, $lost, $amount, $weighted): array {
            $items = match ($stage->kind) {
                SalesStage::WON => $won,
                SalesStage::LOST => $lost,
                default => $open->where('stage_id', $stage->id),
            };

            return [
                'stage_id' => $stage->id, 'name' => $stage->name, 'kind' => $stage->kind, 'probability' => $stage->probability,
                'count' => $items->count(), 'amount' => $amount($items), 'weighted' => $stage->kind === SalesStage::OPEN ? $weighted($items) : $amount($items),
            ];
        })->all();

        $ownerIds = $open->pluck('owner_id')->merge($closed->pluck('owner_id'))->merge($monthWon->pluck('owner_id'))->unique()->values();
        $names = User::query()->whereIn('id', $ownerIds->filter())->pluck('name', 'id');
        $byOwner = $ownerIds->map(function (?int $owner) use ($open, $won, $lost, $forecastOpen, $monthWon, $amount, $weighted, $cycle, $names): array {
            $ownWon = $won->where('owner_id', $owner);
            $ownLost = $lost->where('owner_id', $owner);
            $ownForecast = $forecastOpen->where('owner_id', $owner);
            $ownMonthWon = $monthWon->where('owner_id', $owner);

            return [
                'owner_id' => $owner,
                'owner' => $owner !== null ? ($names[$owner] ?? 'Usuario '.$owner) : 'Sin asesor',
                'open_count' => $open->where('owner_id', $owner)->count(),
                'open_amount' => $amount($open->where('owner_id', $owner)),
                'won_count' => $ownWon->count(),
                'won_amount' => $amount($ownWon),
                'lost_count' => $ownLost->count(),
                'win_rate' => $this->rate($ownWon->count(), $ownWon->count() + $ownLost->count()),
                'cycle_days' => $cycle($ownWon)['average'],
                'forecast' => [
                    'won' => $amount($ownMonthWon),
                    'pipeline' => $amount($ownForecast),
                    'weighted' => $weighted($ownForecast),
                    'expected' => round($amount($ownMonthWon) + $weighted($ownForecast), 2),
                ],
            ];
        })->sortByDesc(fn (array $row) => $row['forecast']['expected'] + $row['won_amount'])->values()->all();

        $leads = Lead::query()->whereBetween('created_at', [$start, $end])->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId))->get(['status', 'source']);

        return [
            'currency' => $tenant->currency,
            'pipeline' => ['id' => $pipeline->id, 'name' => $pipeline->name],
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'funnel' => $funnel,
            'summary' => [
                'open_count' => $open->count(),
                'open_amount' => $amount($open),
                'weighted_amount' => $weighted($open),
                'won_count' => $won->count(),
                'won_amount' => $amount($won),
                'lost_count' => $lost->count(),
                'lost_amount' => $amount($lost),
                'win_rate' => $this->rate($won->count(), $closed->count()),
                'average_deal' => $won->isEmpty() ? null : round($amount($won) / $won->count(), 2),
                'cycle' => $cycle($won),
            ],
            'forecast' => [
                'month' => $monthStart->format('Y-m'),
                'won' => $amount($monthWon),
                'pipeline' => $amount($forecastOpen),
                'weighted' => $weighted($forecastOpen),
                'expected' => round($amount($monthWon) + $weighted($forecastOpen), 2),
                'open_count' => $forecastOpen->count(),
            ],
            'by_owner' => $byOwner,
            'lost_reasons' => $lost->groupBy(fn (Opportunity $item) => trim((string) $item->lost_reason) ?: 'Sin motivo')
                ->map(fn (Collection $items, string $reason) => ['reason' => $reason, 'count' => $items->count(), 'amount' => $amount($items)])
                ->sortByDesc('count')->values()->all(),
            'leads' => [
                'created' => $leads->count(),
                'converted' => $leads->where('status', 'converted')->count(),
                'disqualified' => $leads->where('status', 'disqualified')->count(),
                'conversion_rate' => $this->rate($leads->where('status', 'converted')->count(), $leads->count()),
                'by_source' => $leads->countBy('source')->all(),
            ],
        ];
    }

    /**
     * @param  Collection<int, Opportunity>  $won
     * @return array{average: float|null, median: float|null}
     */
    private function cycle(Collection $won): array
    {
        $days = [];
        foreach ($won as $item) {
            if ($item->closed_at !== null && $item->created_at !== null) {
                $days[] = max(0, $item->created_at->diffInSeconds($item->closed_at) / 86400);
            }
        }
        if ($days === []) {
            return ['average' => null, 'median' => null];
        }
        sort($days);
        $middle = intdiv(count($days), 2);
        $median = count($days) % 2 === 1 ? $days[$middle] : ($days[$middle - 1] + $days[$middle]) / 2;

        return ['average' => round(array_sum($days) / count($days), 1), 'median' => round($median, 1)];
    }

    private function rate(int $part, int $total): ?float
    {
        return $total === 0 ? null : round($part / $total, 4);
    }
}
