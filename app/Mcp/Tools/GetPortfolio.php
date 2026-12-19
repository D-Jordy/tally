<?php

namespace App\Mcp\Tools;

use App\Actions\ComputePortfolio;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Current portfolio: total value, change on the latest trading day, when prices were last refreshed, total deposited, gains, fees, and every open position (stock or ETF) with quantity, average cost, cost basis, latest price, current value and dividends received. Closed positions are included separately.')]
class GetPortfolio extends Tool
{
    public function handle(Request $request, ComputePortfolio $portfolio): Response
    {
        return Response::json($portfolio->forUser($request->user()));
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
