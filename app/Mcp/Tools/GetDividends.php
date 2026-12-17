<?php

namespace App\Mcp\Tools;

use App\Actions\ComputeIncomingDividends;
use App\Models\CashMovement;
use App\Models\FxRate;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Dividends: net dividend received per calendar year (after withholding tax, EUR), yield per open position (on current value and on cost), and the expected income for the next 12 months.')]
class GetDividends extends Tool
{
    public function handle(Request $request, ComputeIncomingDividends $incoming): Response
    {
        $forecast = $incoming->forUser($request->user());

        return Response::json([
            'received_per_year' => $this->receivedPerYear($request->user()),
            'positions' => $forecast['by_instrument'],
            'next_12m' => $forecast['monthly'],
            'summary' => $forecast['summary'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    private function receivedPerYear(User $user): Collection
    {
        $movements = CashMovement::whereIn('account_id', $user->accounts()->pluck('id'))
            ->whereIn('type', ['dividend', 'withholding_tax'])
            ->orderBy('occurred_at')
            ->get(['occurred_at', 'amount', 'currency']);

        // Latest rate per currency, the same conversion ComputePortfolio uses for dividend_eur.
        $rates = FxRate::whereIn('currency', $movements->pluck('currency')->unique())
            ->orderByDesc('date')
            ->get(['currency', 'rate_to_eur'])
            ->unique('currency')
            ->pluck('rate_to_eur', 'currency');

        return $movements
            ->groupBy(fn (CashMovement $movement): string => $movement->occurred_at->format('Y'))
            ->map(fn (Collection $group, string $year): array => [
                'year' => (int) $year,
                'received_eur' => round($group->sum(fn (CashMovement $movement): float => $movement->currency === 'EUR'
                    ? (float) $movement->amount
                    : (float) $movement->amount * (float) ($rates[$movement->currency] ?? 0)), 2),
            ])
            ->values();
    }
}
