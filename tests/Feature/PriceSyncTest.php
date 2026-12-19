<?php

namespace Tests\Feature;

use App\Jobs\SyncMarketDataJob;
use App\Models\Account;
use App\Models\FxRate;
use App\Models\Instrument;
use App\Models\PriceHistory;
use App\Models\Transaction;
use App\Services\MarketData\PriceSyncService;
use App\Services\MarketData\YahooFinanceAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sync_records_the_currency_the_listing_is_quoted_in(): void
    {
        $instrument = Instrument::factory()->create(['yahoo_symbol' => 'ASHR.L', 'quote_currency' => null]);

        Transaction::factory()->for(Account::factory())->for($instrument)
            ->create(['executed_at' => '2026-01-02', 'trade_currency' => 'EUR']);

        $this->mock(YahooFinanceAdapter::class, function ($mock) {
            $mock->shouldReceive('history')->once()->andReturn([
                ['date' => '2026-01-02', 'close' => 1290.0, 'currency' => 'GBp'],
                ['date' => '2026-01-05', 'close' => 1305.5, 'currency' => 'GBp'],
            ]);
        });

        $rows = app(PriceSyncService::class)->syncInstrument($instrument);

        // Pence normalised to pounds, so the currency the mismatch filter compares against
        // is the one the prices are actually stored in.
        $this->assertSame(2, $rows);
        $this->assertSame('GBP', $instrument->fresh()->quote_currency);
        $this->assertDatabaseHas('price_history', [
            'instrument_id' => $instrument->id,
            'date' => '2026-01-05',
            'close' => '13.05500000',
            'currency' => 'GBP',
        ]);
    }

    public function test_a_price_stored_mid_session_is_refreshed_by_the_next_sync(): void
    {
        $instrument = Instrument::factory()->create(['yahoo_symbol' => 'ASML.AS']);

        PriceHistory::create(['instrument_id' => $instrument->id, 'date' => '2026-01-05', 'close' => 100, 'currency' => 'EUR']);

        $this->mock(YahooFinanceAdapter::class, function ($mock) {
            $mock->shouldReceive('history')->once()->with('ASML.AS', '2026-01-05')->andReturn([
                ['date' => '2026-01-05', 'close' => 104.0, 'currency' => 'EUR'],
                ['date' => '2026-01-06', 'close' => 105.0, 'currency' => 'EUR'],
                ['date' => '2026-01-06', 'close' => 106.0, 'currency' => 'EUR'],
            ]);
        });

        app(PriceSyncService::class)->syncInstrument($instrument);

        $this->assertSame(
            ['104.00000000', '106.00000000'],
            PriceHistory::where('instrument_id', $instrument->id)->orderBy('date')->pluck('close')->all(),
        );
    }

    public function test_an_fx_rate_stored_mid_session_is_refreshed_by_the_next_sync(): void
    {
        FxRate::create(['date' => '2026-01-05', 'currency' => 'GBP', 'rate_to_eur' => 1.1]);

        $this->mock(YahooFinanceAdapter::class, function ($mock) {
            $mock->shouldReceive('fxHistory')->once()->with('GBP', '2026-01-05')->andReturn([
                ['date' => '2026-01-05', 'rate' => 1.2],
            ]);
        });

        app(PriceSyncService::class)->syncFxRate('GBP');

        $this->assertEqualsWithDelta(1.2, (float) FxRate::where('currency', 'GBP')->sole()->rate_to_eur, 0.0001);
    }

    public function test_the_intraday_run_only_fetches_prices(): void
    {
        $instrument = Instrument::factory()->create(['yahoo_symbol' => 'ASML.AS']);

        PriceHistory::create(['instrument_id' => $instrument->id, 'date' => '2026-01-05', 'close' => 100, 'currency' => 'EUR']);

        $this->mock(YahooFinanceAdapter::class, function ($mock) {
            $mock->shouldReceive('history')->once()->andReturn([
                ['date' => '2026-01-05', 'close' => 104.0, 'currency' => 'EUR'],
            ]);
            $mock->shouldNotReceive('dividends', 'analystData', 'dividendYield');
        });

        SyncMarketDataJob::dispatchSync(pricesOnly: true);

        $this->assertDatabaseHas('price_history', ['instrument_id' => $instrument->id, 'close' => '104.00000000']);
    }
}
