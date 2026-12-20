<?php

namespace App\Jobs;

use App\Models\Instrument;
use App\Services\MarketData\DividendSyncService;
use App\Services\MarketData\PriceSyncService;
use App\Services\MarketData\YahooFinanceAdapter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncMarketDataJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    /**
     * @param  bool  $pricesOnly  Skip dividends and analyst data, which don't move intraday.
     */
    public function __construct(public bool $pricesOnly = false) {}

    public function handle(PriceSyncService $sync, DividendSyncService $dividendSync, YahooFinanceAdapter $yahoo): void
    {
        $instruments = Instrument::whereNotNull('yahoo_symbol')->get();

        foreach ($instruments as $instrument) {
            try {
                $rows = $sync->syncInstrument($instrument);
                Log::info("SyncMarketData: {$instrument->yahoo_symbol} — {$rows} rows");
            } catch (\Throwable $e) {
                Log::error("SyncMarketData: {$instrument->yahoo_symbol} failed", [
                    'error' => $e->getMessage(),
                ]);
            }

            if ($this->pricesOnly) {
                continue;
            }

            try {
                $divRows = $dividendSync->syncInstrument($instrument);
                Log::info("SyncMarketData dividends: {$instrument->yahoo_symbol} — {$divRows} rows");
            } catch (\Throwable $e) {
                Log::error("SyncMarketData dividends: {$instrument->yahoo_symbol} failed", [
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $analyst = $yahoo->analystData($instrument->yahoo_symbol);
                $instrument->update([
                    'analyst_target_price' => $analyst['target_price'],
                    'analyst_rating' => $analyst['rating'],
                ]);
            } catch (\Throwable $e) {
                Log::error("SyncMarketData analyst: {$instrument->yahoo_symbol} failed", [
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $dividendYield = $yahoo->dividendYield($instrument->yahoo_symbol);

                // Only overwrite on a hit: a crumb hiccup returns null for every symbol and
                // would otherwise wipe the yield the whole dividend table is measured against.
                if ($dividendYield !== null) {
                    $instrument->update(['dividend_yield' => $dividendYield]);
                }
            } catch (\Throwable $e) {
                Log::error("SyncMarketData dividend yield: {$instrument->yahoo_symbol} failed", [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $fxResults = $sync->syncAllFxRates();

        foreach ($fxResults as $currency => $rows) {
            Log::info("SyncMarketData FX: {$currency}/EUR — {$rows} rows");
        }
    }
}
