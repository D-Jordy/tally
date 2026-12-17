<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\GetDeposits;
use App\Mcp\Tools\GetDividends;
use App\Mcp\Tools\GetPortfolio;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Tally')]
#[Version('1.0.0')]
#[Instructions('Read-only access to the authenticated user\'s portfolio. All amounts are in EUR unless a field names another currency; percentages and yields are fractions (0.035 = 3.5%).')]
class TallyServer extends Server
{
    protected array $tools = [
        GetPortfolio::class,
        GetDeposits::class,
        GetDividends::class,
    ];
}
