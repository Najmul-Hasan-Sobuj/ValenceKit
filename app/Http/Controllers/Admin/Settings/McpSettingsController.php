<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Settings\UpdateMcpToolRequest;
use App\Models\McpTool;
use App\Models\McpUsageLog;
use App\Services\AuditLogService;
use App\Services\McpToolSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class McpSettingsController extends Controller
{
    /**
     * Display the MCP settings page with existing API tokens.
     */
    public function edit(Request $request): Response
    {
        abort_unless($request->user('admin')->can('settings.mcp.view'), 403);

        $admin = $request->user('admin');

        $driver = DB::connection()->getDriverName();
        $dateExpr = match ($driver) {
            'pgsql' => "to_char(created_at, 'YYYY-MM-DD')",
            'sqlite' => "strftime('%Y-%m-%d', created_at)",
            default => 'DATE(created_at)',
        };

        $dailyCounts = McpUsageLog::where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw("{$dateExpr} as date, count(*) as count")
            ->groupByRaw($dateExpr)
            ->pluck('count', 'date');

        $dates = collect(range(6, 0))->map(function ($daysAgo) use ($dailyCounts) {
            $date = now()->subDays($daysAgo);
            $dateKey = $date->format('Y-m-d');

            return [
                'day' => $date->format('D'),
                'date' => $date->format('M d'),
                'requests' => (int) ($dailyCounts[$dateKey] ?? 0),
            ];
        });

        $tokens = $admin->tokens()->where('revoked', false)
            ->where('expires_at', '>', now())
            ->where(fn ($query) => $query->whereJsonContains('scopes', 'mcp:use')->orWhereJsonContains('scopes', 'mcp:access'))
            ->latest('created_at')->get();

        return Inertia::render('admin/settings/Mcp', [
            'tokens' => $tokens->map(fn ($token) => [
                'id' => (string) $token->id,
                'name' => $token->name,
                'last_used_at' => $token->updated_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
            ]),
            'serverUrl' => url('/mcp/valencekit'),
            'oauthDiscoveryUrl' => url('/.well-known/oauth-protected-resource/mcp/valencekit'),
            'oauthScopes' => config('mcp.scopes', []),
            'activityChart' => $dates,
            'stats' => [
                'totalRequests' => McpUsageLog::count(),
                'uniqueClients' => McpUsageLog::distinct('ip_address')->count('ip_address'),
                'activeTokensCount' => $tokens->count(),
            ],
            'mcpTools' => McpTool::orderBy('name')->get(),
        ]);
    }

    /**
     * Create a new MCP API token.
     */
    public function store(Request $request, AuditLogService $auditLogService): RedirectResponse
    {
        abort_unless($request->user('admin')->can('settings.mcp.edit'), 403);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $admin = $request->user('admin');

        $tokenResult = $admin->createToken($request->name, ['mcp:use', 'mcp:access']);

        $auditLogService->record(
            'mcp.token.created',
            afterValues: ['name' => $request->name, 'abilities' => ['mcp:use', 'mcp:access']],
            description: 'An MCP personal access token was created.',
            actor: $admin,
        );

        Inertia::flash([
            'mcpToken' => $tokenResult->accessToken,
            'mcpTokenMessage' => 'Token created successfully. Copy it now; it is shown only once.',
        ]);

        return back();
    }

    /**
     * Revoke an existing API token.
     */
    public function destroy(Request $request, string $tokenId, AuditLogService $auditLogService): RedirectResponse
    {
        abort_unless($request->user('admin')->can('settings.mcp.edit'), 403);

        $admin = $request->user('admin');

        $token = $admin->tokens()->where('id', $tokenId)
            ->where(fn ($query) => $query->whereJsonContains('scopes', 'mcp:use')->orWhereJsonContains('scopes', 'mcp:access'))
            ->firstOrFail();
        $tokenName = $token->name;
        $token->revoke();
        $token->delete();

        $auditLogService->record(
            'mcp.token.revoked',
            beforeValues: ['name' => $tokenName, 'token_id' => $tokenId],
            description: 'An MCP token was revoked.',
            actor: $admin,
        );

        return back()->with('success', 'Token revoked successfully.');
    }

    /**
     * Update an MCP tool status/settings.
     */
    public function update(UpdateMcpToolRequest $request, McpTool $mcpTool, AuditLogService $auditLogService): RedirectResponse
    {
        abort_unless($request->user('admin')->can('settings.mcp.edit'), 403);

        $before = $mcpTool->only(['is_active', 'settings']);
        $mcpTool->update($request->validated());

        $auditLogService->record(
            'mcp.tool.updated',
            $mcpTool,
            beforeValues: $before,
            afterValues: $mcpTool->only(['is_active', 'settings']),
            description: "MCP tool {$mcpTool->name} was updated.",
            actor: $request->user('admin'),
        );

        Cache::forget('active_mcp_tools');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tool status updated.')]);

        return back();
    }

    /**
     * Synchronize MCP registry tools.
     */
    public function sync(Request $request, McpToolSyncService $syncService, AuditLogService $auditLogService): RedirectResponse
    {
        abort_unless($request->user('admin')->can('settings.mcp.edit'), 403);

        $syncService->sync();
        Cache::forget('active_mcp_tools');

        $auditLogService->record(
            'mcp.registry.synced',
            description: 'The MCP registry was synchronized.',
            actor: $request->user('admin'),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('MCP registry synchronized.')]);

        return back();
    }
}
