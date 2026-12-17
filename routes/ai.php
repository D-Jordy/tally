<?php

use App\Mcp\Servers\TallyServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', TallyServer::class)->middleware('auth:sanctum');
