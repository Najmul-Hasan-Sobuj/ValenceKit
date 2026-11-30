<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Authorization\GetUserRoles;
use App\Mcp\Tools\Categories\GetCategoriesForModuleTool;
use App\Mcp\Tools\Finance\GetFinancialSummaryTool;
use App\Mcp\Tools\Finance\RecordTransactionTool;
use App\Mcp\Tools\Leads\CreateLead;
use App\Mcp\Tools\Leads\DeleteLead;
use App\Mcp\Tools\Leads\GetLead;
use App\Mcp\Tools\Leads\ListLeads;
use App\Mcp\Tools\Leads\UpdateLead;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Valence Kit Server')]
#[Version('0.0.1')]
#[Instructions('Instructions describing how to use the server and its features.')]
class ValenceKitServer extends Server
{
    protected array $tools = [
        ListLeads::class,
        GetLead::class,
        CreateLead::class,
        UpdateLead::class,
        DeleteLead::class,
        GetUserRoles::class,
        RecordTransactionTool::class,
        GetFinancialSummaryTool::class,
        GetCategoriesForModuleTool::class,
    ];

    protected array $resources = [];

    protected array $prompts = [
        //
    ];
}
