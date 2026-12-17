<?php

namespace App\Mcp\Tools;

use App\Models\CashMovement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Deposits per month in EUR over the whole history (the user\'s contributions), oldest first. Months without a deposit are omitted.')]
class GetDeposits extends Tool
{
    public function handle(Request $request): Response
    {
        // Same definition of "deposited" as ComputePortfolio's summary.
        $months = CashMovement::whereIn('account_id', $request->user()->accounts()->pluck('id'))
            ->where('type', 'deposit')
            ->where('currency', 'EUR')
            ->where('amount', '>', 0)
            ->orderBy('occurred_at')
            ->get(['occurred_at', 'amount'])
            ->groupBy(fn (CashMovement $movement): string => $movement->occurred_at->format('Y-m'))
            ->map(fn (Collection $group, string $month): array => [
                'month' => $month,
                'deposited_eur' => round((float) $group->sum('amount'), 2),
            ])
            ->values();

        return Response::json([
            'months' => $months,
            'total_deposited_eur' => round($months->sum('deposited_eur'), 2),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
