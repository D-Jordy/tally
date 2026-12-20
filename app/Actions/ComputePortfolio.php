<?php

namespace App\Actions;

use App\Models\CashMovement;
use App\Models\FxRate;
use App\Models\PriceHistory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ComputePortfolio
{
    public function forUser(User $user): array
    {
        $accountIds = $user->accounts()->pluck('id');

        if ($accountIds->isEmpty()) {
            return ['positions' => [], 'closed_positions' => [], 'summary' => $this->emptySummary()];
        }

        $transactions = Transaction::whereIn('account_id', $accountIds)
            ->with('instrument')
            ->orderBy('executed_at')
            ->get();

        if ($transactions->isEmpty()) {
            return ['positions' => [], 'closed_positions' => [], 'summary' => $this->emptySummary()];
        }

        $byInstrument = $transactions->groupBy('instrument_id');
        $instrumentIds = $byInstrument->keys()->all();

        $latestPrices = $this->latestPricesFor($instrumentIds);
        $previousCloses = $this->previousClosesFor($instrumentIds);

        // Load FX rates for all relevant currencies: prices + dividend currencies.
        $dividendRows = $this->rawDividendRows($accountIds, $instrumentIds);
        $allCurrencies = $latestPrices->pluck('currency')
            ->merge($dividendRows->pluck('currency'))
            ->unique()
            ->filter(fn ($c) => $c && $c !== 'EUR')
            ->values();
        $latestFxRates = $this->latestFxRatesFor($allCurrencies);

        // Net dividend income per instrument in EUR.
        $dividendsByInstrument = $this->dividendsEurByInstrument($dividendRows, $latestFxRates);

        $today = now()->startOfDay();
        $allResults = [];
        $openPositions = [];
        $closedPositions = [];

        foreach ($byInstrument as $instrumentId => $txns) {
            $result = $this->buildPosition(
                $txns->first()->instrument,
                $txns,
                $latestPrices->get($instrumentId),
                $latestFxRates,
                (float) ($dividendsByInstrument->get($instrumentId) ?? 0),
                $previousCloses->get($instrumentId),
            );

            if ($result === null) {
                continue;
            }

            $allResults[] = $result;

            if ($result['quantity'] > 0) {
                $openPositions[] = $result;
            } else {
                $closedPositions[] = $result;
            }
        }

        usort($openPositions, fn ($a, $b) => ($b['current_value_eur'] ?? 0) <=> ($a['current_value_eur'] ?? 0));
        usort($closedPositions, fn ($a, $b) => ($b['closed_at'] ?? '') <=> ($a['closed_at'] ?? ''));

        $deposited = $this->depositedEur($accountIds);
        $fees = $this->feesEur($accountIds);

        return [
            'positions' => $openPositions,
            'closed_positions' => $closedPositions,
            'summary' => $this->summarise($allResults, $deposited, $fees),
        ];
    }

    private function buildPosition(
        $instrument,
        Collection $txns,
        $latestPrice,
        Collection $fxRates,
        float $dividendEur,
        ?string $previousClose = null,
    ): ?array {
        // Running WAC — two cost tracks:
        //   runningLocalCost  abs(local_value) in instrument's own currency, fee-free → avg price display
        //   runningEurCost    abs(total_eur) including all fees/AutoFX → actual EUR deployed
        //
        // Unrealised P&L uses the fee-free track: (current_price − avg_cost) × qty × fx_rate.
        // This matches DEGIRO's display.
        //
        // Short positions: opening sell books proceeds into realizedGain; closing buy deducts
        // its cost from realizedGain rather than inflating the long cost basis.
        $runningQty = 0.0;
        $runningLocalCost = 0.0;
        $runningEurCost = 0.0;
        $realizedGain = 0.0;
        $priceCurrency = null;
        $hasTransactions = false;
        // Total EUR ever put into this instrument — the denominator for a closed
        // position's return, since a sold-out position has no current value.
        $deployedEur = 0.0;
        $openedAt = null;
        $closedAt = null;

        foreach ($txns->sortBy('executed_at') as $txn) {
            if ($txn->total_eur === null) {
                continue;
            }

            $hasTransactions = true;
            $openedAt ??= $txn->executed_at;
            $closedAt = $txn->executed_at;
            $qty = (float) $txn->quantity;
            $totalEur = (float) $txn->total_eur;
            $localCost = $txn->local_value !== null
                ? abs((float) $txn->local_value)
                : $qty * (float) $txn->price;

            if ($txn->type === 'buy') {
                if ($runningQty < -0.0001) {
                    // Close (part of) short — deduct buy cost from realizedGain.
                    $closingQty = min($qty, abs($runningQty));
                    $closingFrac = $closingQty / $qty;
                    $realizedGain -= abs($totalEur) * $closingFrac;
                    $runningQty += $closingQty;
                    $qty -= $closingQty;
                }

                if ($qty > 0.0001) {
                    $priceCurrency = $txn->price_currency;
                    $openFrac = (float) $txn->quantity > 0.0001 ? $qty / (float) $txn->quantity : 1.0;
                    $runningLocalCost += $localCost * $openFrac;
                    $runningEurCost += abs($totalEur) * $openFrac;
                    $deployedEur += abs($totalEur) * $openFrac;
                    $runningQty += $qty;
                }
            } else {
                $fraction = $runningQty > 0.0001 ? min($qty, $runningQty) / $runningQty : 0.0;
                $eurSold = $runningEurCost * $fraction;
                $localSold = $runningLocalCost * $fraction;
                $realizedGain += $totalEur - $eurSold;
                $runningEurCost -= $eurSold;
                $runningLocalCost -= $localSold;
                $runningQty -= $qty;
            }

            if (abs($runningQty) < 0.0001) {
                $runningQty = $runningLocalCost = $runningEurCost = 0.0;
            }
        }

        if (! $hasTransactions) {
            return null;
        }

        $currentQty = $runningQty;
        $avgCostPerShare = $currentQty > 0.0001 ? $runningLocalCost / $currentQty : null;

        // Closed position — no current value, so the result is realised gain plus
        // dividends measured against the capital actually deployed. cost_basis_eur
        // stays 0 so the portfolio summary is unaffected.
        if ($currentQty < 0.0001) {
            $totalGain = $realizedGain + $dividendEur;

            return [
                'instrument_id' => $instrument->id,
                'name' => $instrument->name,
                'isin' => $instrument->isin,
                'symbol' => $instrument->symbol,
                'yahoo_symbol' => $instrument->yahoo_symbol,
                'quantity' => 0,
                'cost_basis_eur' => 0,
                'current_value_eur' => null,
                'unrealized_gain_eur' => null,
                'unrealized_gain_pct' => null,
                'realized_gain_eur' => round($realizedGain, 2),
                'dividend_eur' => round($dividendEur, 2),
                'deployed_eur' => round($deployedEur, 2),
                'realized_gain_pct' => $deployedEur > 0 ? round($realizedGain / $deployedEur, 4) : null,
                'total_gain_eur' => round($totalGain, 2),
                'total_gain_pct' => $deployedEur > 0 ? round($totalGain / $deployedEur, 4) : null,
                'opened_at' => $openedAt?->toDateString(),
                'closed_at' => $closedAt?->toDateString(),
            ];
        }

        [$currentValueEur, $fxRate] = $this->currentValueEur($currentQty, $latestPrice, $fxRates);

        // Fee-free unrealised: (current_price − avg_cost) × qty × fx_rate.
        $feeFreeBasicEur = $avgCostPerShare !== null ? $avgCostPerShare * $currentQty * ($fxRate ?? 1.0) : null;
        $unrealizedGain = ($currentValueEur !== null && $feeFreeBasicEur !== null)
            ? $currentValueEur - $feeFreeBasicEur
            : null;
        $unrealizedGainPct = ($feeFreeBasicEur > 0 && $unrealizedGain !== null)
            ? $unrealizedGain / $feeFreeBasicEur
            : null;

        // Price move since the previous close, at today's FX rate.
        $dayChangeEur = ($currentValueEur !== null && $previousClose !== null)
            ? ((float) $latestPrice->close - (float) $previousClose) * $currentQty * $fxRate
            : null;

        return [
            'instrument_id' => $instrument->id,
            'name' => $instrument->name,
            'isin' => $instrument->isin,
            'symbol' => $instrument->symbol,
            'sector' => $instrument->sector,
            'yahoo_symbol' => $instrument->yahoo_symbol,
            'quantity' => round($currentQty, 4),
            'price_currency' => $priceCurrency,
            'avg_cost_per_share' => $avgCostPerShare !== null ? round($avgCostPerShare, 4) : null,
            'cost_basis_eur' => round($runningEurCost, 2),
            'latest_price' => $latestPrice ? round((float) $latestPrice->close, 4) : null,
            'latest_price_currency' => $latestPrice?->currency,
            'latest_price_date' => $latestPrice?->date->toDateString(),
            'latest_price_updated_at' => $latestPrice?->updated_at?->toIso8601String(),
            'day_change_eur' => $dayChangeEur !== null ? round($dayChangeEur, 2) : null,
            'current_value_eur' => $currentValueEur !== null ? round($currentValueEur, 2) : null,
            'unrealized_gain_eur' => $unrealizedGain !== null ? round($unrealizedGain, 2) : null,
            'unrealized_gain_pct' => $unrealizedGainPct !== null ? round($unrealizedGainPct, 4) : null,
            'realized_gain_eur' => round($realizedGain, 2),
            'dividend_eur' => round($dividendEur, 2),
        ];
    }

    private function currentValueEur(float $qty, $latestPrice, Collection $fxRates): array
    {
        if (! $latestPrice) {
            return [null, null];
        }

        $currency = $latestPrice->currency;
        $fxRate = 1.0;

        if ($currency !== 'EUR') {
            $fx = $fxRates->get($currency);

            if (! $fx) {
                return [null, null];
            }

            $fxRate = round((float) $fx->rate_to_eur, 6);
        }

        return [$qty * (float) $latestPrice->close * $fxRate, $fxRate];
    }

    private function rawDividendRows(mixed $accountIds, array $instrumentIds): Collection
    {
        return CashMovement::whereIn('account_id', $accountIds)
            ->whereIn('type', ['dividend', 'withholding_tax'])
            ->whereNotNull('instrument_id')
            ->whereIn('instrument_id', $instrumentIds)
            ->select('instrument_id', 'amount', 'currency')
            ->get();
    }

    private function dividendsEurByInstrument(Collection $rows, Collection $fxRates): Collection
    {
        return $rows->groupBy('instrument_id')->map(function ($entries) use ($fxRates) {
            $total = 0.0;

            foreach ($entries as $entry) {
                $amount = (float) $entry->amount;

                if ($entry->currency === 'EUR') {
                    $total += $amount;
                } else {
                    $fx = $fxRates->get($entry->currency);
                    $total += $fx ? $amount * (float) $fx->rate_to_eur : 0.0;
                }
            }

            return round($total, 2);
        });
    }

    private function latestPricesFor(array $instrumentIds): Collection
    {
        return PriceHistory::whereIn('instrument_id', $instrumentIds)
            ->select(DB::raw('DISTINCT ON (instrument_id) instrument_id, date, close, currency, updated_at'))
            ->orderBy('instrument_id')
            ->orderByDesc('date')
            ->get()
            ->keyBy('instrument_id');
    }

    /**
     * The close of the trading day before the latest one, keyed by instrument.
     */
    private function previousClosesFor(array $instrumentIds): Collection
    {
        $ranked = PriceHistory::whereIn('instrument_id', $instrumentIds)
            ->select('instrument_id', 'close')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY instrument_id ORDER BY date DESC) AS recency');

        return DB::query()->fromSub($ranked, 'ranked')->where('recency', 2)->pluck('close', 'instrument_id');
    }

    private function latestFxRatesFor(Collection $currencies): Collection
    {
        if ($currencies->isEmpty()) {
            return collect();
        }

        return FxRate::whereIn('currency', $currencies)
            ->select(DB::raw('DISTINCT ON (currency) currency, rate_to_eur'))
            ->orderBy('currency')
            ->orderByDesc('date')
            ->get()
            ->keyBy('currency');
    }

    private function depositedEur(mixed $accountIds): float
    {
        return (float) CashMovement::whereIn('account_id', $accountIds)
            ->where('type', 'deposit')
            ->where('currency', 'EUR')
            ->where('amount', '>', 0)
            ->sum('amount');
    }

    private function feesEur(mixed $accountIds): float
    {
        // Broker fees net of any promo/rebate credits DEGIRO issued.
        // Withholding tax is already netted inside dividend_eur, excluded here.
        return (float) CashMovement::whereIn('account_id', $accountIds)
            ->whereIn('type', ['fee', 'promo'])
            ->where('currency', 'EUR')
            ->sum('amount');
    }

    private function summarise(array $positions, float $deposited, float $fees): array
    {
        $totalValue = array_sum(array_column($positions, 'current_value_eur'));
        $totalCost = array_sum(array_column($positions, 'cost_basis_eur'));
        $totalUnreal = array_sum(array_filter(array_column($positions, 'unrealized_gain_eur')));
        $totalRealized = array_sum(array_column($positions, 'realized_gain_eur'));
        $totalDividend = array_sum(array_column($positions, 'dividend_eur'));

        // Only positions priced on the most recent trading day: one whose exchange was
        // closed would otherwise add an older day's move to today's.
        $priceDate = max([null, ...array_column($positions, 'latest_price_date')]);
        $pricedToday = array_filter($positions, fn ($p) => $priceDate && ($p['latest_price_date'] ?? null) === $priceDate);
        $dayChange = array_sum(array_column($pricedToday, 'day_change_eur'));
        $previousValue = $totalValue - $dayChange;

        // Net gain = what the portfolio is actually worth minus what was deposited.
        // This is the single ground-truth number. The breakdown (unrealised + realised +
        // dividends) does not sum to it because broker fees on open positions are excluded
        // from the fee-free unrealised display.
        $netGain = $totalValue - $deposited;

        return [
            'total_value_eur' => round($totalValue, 2),
            'day_change_eur' => round($dayChange, 2),
            'day_change_pct' => $previousValue > 0 ? round($dayChange / $previousValue, 4) : null,
            'price_date' => $priceDate,
            'prices_updated_at' => max([null, ...array_column($pricedToday, 'latest_price_updated_at')]),
            'deposited_eur' => round($deposited, 2),
            'net_gain_eur' => round($netGain, 2),
            'net_gain_pct' => $deposited > 0 ? round($netGain / $deposited, 4) : null,
            'total_unrealized_gain_eur' => round($totalUnreal, 2),
            'total_unrealized_gain_pct' => $totalCost > 0 ? round($totalUnreal / $totalCost, 4) : null,
            'total_realized_gain_eur' => round($totalRealized, 2),
            'total_dividend_eur' => round($totalDividend, 2),
            'total_fees_eur' => round($fees, 2),
        ];
    }

    private function emptySummary(): array
    {
        return [
            'total_value_eur' => 0,
            'day_change_eur' => 0,
            'day_change_pct' => null,
            'price_date' => null,
            'prices_updated_at' => null,
            'deposited_eur' => 0,
            'net_gain_eur' => 0,
            'net_gain_pct' => null,
            'total_unrealized_gain_eur' => 0,
            'total_unrealized_gain_pct' => null,
            'total_realized_gain_eur' => 0,
            'total_dividend_eur' => 0,
            'total_fees_eur' => 0,
        ];
    }
}
