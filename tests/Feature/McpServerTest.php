<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\EditProfile;
use App\Mcp\Servers\TallyServer;
use App\Mcp\Tools\GetDeposits;
use App\Mcp\Tools\GetDividends;
use App\Mcp\Tools\GetPortfolio;
use App\Models\Account;
use App\Models\CashMovement;
use App\Models\FxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private function movement(Account $account, string $type, string $date, float $amount, string $currency = 'EUR'): void
    {
        CashMovement::factory()->create([
            'account_id' => $account->id,
            'instrument_id' => null,
            'type' => $type,
            'occurred_at' => $date,
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    public function test_deposits_are_grouped_per_month_and_scoped_to_the_user(): void
    {
        $account = Account::factory()->create();
        $this->movement($account, 'deposit', '2025-01-05', 100.25);
        $this->movement($account, 'deposit', '2025-01-20', 50.25);
        $this->movement($account, 'deposit', '2025-03-01', 200.5);
        $this->movement($account, 'withdrawal', '2025-03-02', -80);
        $this->movement(Account::factory()->create(), 'deposit', '2025-01-05', 999.5);

        TallyServer::actingAs($account->user)->tool(GetDeposits::class)
            ->assertSee('{"months":[{"month":"2025-01","deposited_eur":150.5},{"month":"2025-03","deposited_eur":200.5}],"total_deposited_eur":351}');
    }

    public function test_dividends_received_per_year_are_net_of_tax_and_converted_to_eur(): void
    {
        FxRate::create(['date' => now()->subDay()->toDateString(), 'currency' => 'USD', 'rate_to_eur' => 0.5]);
        FxRate::create(['date' => now()->toDateString(), 'currency' => 'USD', 'rate_to_eur' => 0.9]);

        $account = Account::factory()->create();
        $this->movement($account, 'dividend', '2024-06-01', 10.5);
        $this->movement($account, 'dividend', '2025-06-01', 20, 'USD');
        $this->movement($account, 'withholding_tax', '2025-06-01', -3, 'USD');
        $this->movement(Account::factory()->create(), 'dividend', '2025-06-01', 500);

        TallyServer::actingAs($account->user)->tool(GetDividends::class)
            ->assertSee('"received_per_year":[{"year":2024,"received_eur":10.5},{"year":2025,"received_eur":15.3}]');
    }

    public function test_portfolio_tool_returns_the_summary(): void
    {
        TallyServer::actingAs(User::factory()->create())->tool(GetPortfolio::class)
            ->assertSee('"total_value_eur":0');
    }

    public function test_endpoint_requires_a_sanctum_token(): void
    {
        $listTools = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        $this->postJson('/mcp', $listTools)->assertUnauthorized();

        $token = User::factory()->create()->createToken('mcp')->plainTextToken;

        $this->withToken($token)->postJson('/mcp', $listTools)
            ->assertOk()
            ->assertSee('get-portfolio');
    }

    public function test_creating_a_token_revokes_the_previous_one(): void
    {
        $user = User::factory()->create();
        $oldTokenId = $user->createToken('mcp')->accessToken->id;
        $this->actingAs($user);

        Livewire::test(EditProfile::class)->callAction('createMcpToken');

        $this->assertSame(1, $user->tokens()->count());
        $this->assertNotSame($oldTokenId, $user->tokens()->first()->id);
    }
}
