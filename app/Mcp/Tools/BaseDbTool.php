<?php

namespace App\Mcp\Tools;

use App\Models\Admin;
use App\Models\McpTool;
use App\Models\Module;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

abstract class BaseDbTool extends Tool
{
    /**
     * Determine whether the authenticated MCP admin has the required scope.
     */
    protected function allows(Request $request, string $scope): bool
    {
        if (! Module::enabled('mcp') || (str_starts_with($scope, 'mcp:finance.') && ! Module::enabled('finance'))) {
            return false;
        }

        $admin = rescue(static fn () => $request->user('mcp'), null, false);

        if (! $admin instanceof Admin || ! $admin->is_active || $admin->getAttribute('must_change_password')) {
            return false;
        }

        $token = $admin->currentAccessToken();

        if (! $token) {
            return false;
        }

        return ($token->can($scope) || $token->can('mcp:use') || $token->can('mcp:access'))
            && $admin->can($this->permissionFor($scope));
    }

    protected function denyUnlessAllowed(Request $request, string $scope): ?Response
    {
        if ($this->allows($request, $scope)) {
            return null;
        }

        return Response::error('This MCP token does not have the required scope.');
    }

    protected function permissionFor(string $scope): string
    {
        return match ($scope) {
            'mcp:leads.read' => 'leads.view',
            'mcp:leads.create' => 'leads.create',
            'mcp:leads.update' => 'leads.manage',
            'mcp:leads.delete' => 'leads.delete',
            'mcp:finance.read' => 'finance.view',
            'mcp:finance.write' => 'finance.create',
            'mcp:users.read' => 'users.view',
            default => 'settings.mcp.view',
        };
    }

    public function shouldRegister(): bool
    {
        $activeClasses = Cache::rememberForever('active_mcp_tools', function () {
            return McpTool::where('is_active', true)->pluck('class_name')->toArray();
        });

        return in_array(static::class, $activeClasses);
    }
}
