<?php

use App\Mcp\Tools\Categories\GetCategoriesForModuleTool;
use App\Mcp\Tools\Leads\CreateLead;
use App\Models\Admin;
use App\Models\McpTool;
use App\Models\McpUsageLog;
use App\Services\McpToolSyncService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->superAdmin = Admin::factory()->create();
    $this->superAdmin->assignRole('Super Admin');
});

it('can view the mcp settings page with tools', function () {
    McpTool::create([
        'name' => 'Test Tool',
        'class_name' => 'App\Mcp\Tools\TestTool',
        'description' => 'A test tool.',
        'is_active' => true,
    ]);

    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/settings/Mcp')
            ->has('mcpTools', 1)
        );
});

it('provides aggregated 7-day activity chart data on the mcp settings page', function () {
    McpUsageLog::create([
        'token_used' => 'test-token',
        'ip_address' => '127.0.0.1',
        'endpoint' => '/mcp/test',
        'auth_method' => 'oauth',
    ]);

    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/settings/Mcp')
            ->has('activityChart', 7)
            ->where('activityChart.6.requests', 1)
        );
});

it('can toggle the active status of an mcp tool', function () {
    $tool = McpTool::create([
        'name' => 'Toggle Tool',
        'class_name' => 'App\Mcp\Tools\ToggleTool',
        'description' => 'A tool to toggle.',
        'is_active' => true,
    ]);

    Cache::put('active_mcp_tools', ['App\Mcp\Tools\ToggleTool']);

    $this->actingAs($this->superAdmin, 'admin')
        ->patch(route('admin.mcp.tools.update', $tool), [
            'is_active' => false,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('mcp_tools', [
        'id' => $tool->id,
        'is_active' => false,
    ]);

    expect(Cache::has('active_mcp_tools'))->toBeFalse();
});

it('prevents non-admins from updating mcp tools', function () {
    $tool = McpTool::create([
        'name' => 'Restricted Tool',
        'class_name' => 'App\Mcp\Tools\RestrictedTool',
        'is_active' => true,
    ]);

    // Create an admin without the required permission
    $staffAdmin = Admin::factory()->create();

    // We assume staff has some permissions but we explicitly test lack of 'settings.mcp.edit' if needed,
    // or just a guest.
    $this->actingAs($staffAdmin, 'admin')
        ->patch(route('admin.mcp.tools.update', $tool), [
            'is_active' => false,
        ])
        ->assertForbidden();
});

it('can create a passport mcp personal access token', function () {
    $this->createPersonalAccessClient('admins');

    $response = $this->actingAs($this->superAdmin, 'admin')
        ->post(route('admin.mcp.tokens.store'), [
            'name' => 'Agent CLI Token',
        ]);

    $response->assertRedirect();
    $response->assertInertiaFlash('mcpToken');

    $this->assertDatabaseHas('oauth_access_tokens', [
        'name' => 'Agent CLI Token',
        'revoked' => false,
    ]);
});

it('can revoke an existing passport mcp token', function () {
    $this->createPersonalAccessClient('admins');

    $tokenResult = $this->superAdmin->createToken('Token To Revoke', ['mcp:use']);
    $tokenId = $tokenResult->token->id;

    $response = $this->actingAs($this->superAdmin, 'admin')
        ->delete(route('admin.mcp.tokens.destroy', ['tokenId' => $tokenId]));

    $response->assertRedirect();
    $response->assertSessionHas('success', 'Token revoked successfully.');

    $this->assertDatabaseMissing('oauth_access_tokens', [
        'id' => $tokenId,
    ]);
});

it('lists and counts only unexpired MCP tokens owned by the admin', function () {
    $this->createPersonalAccessClient();
    $this->superAdmin->createToken('MCP active', ['mcp:use']);
    $this->superAdmin->createToken('Lead importer', ['leads:import']);
    $expired = $this->superAdmin->createToken('MCP expired', ['mcp:use']);
    $expired->token->update(['expires_at' => now()->subMinute()]);
    $revoked = $this->superAdmin->createToken('MCP revoked', ['mcp:access']);
    $revoked->token->revoke();

    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.edit'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('tokens', 1)->where('tokens.0.name', 'MCP active')
            ->where('stats.activeTokensCount', 1));
});

it('does not revoke lead import tokens through MCP settings', function () {
    $this->createPersonalAccessClient();
    $token = $this->superAdmin->createToken('Lead importer', ['leads:import'])->token;
    $this->actingAs($this->superAdmin, 'admin')->delete(route('admin.mcp.tokens.destroy', ['tokenId' => $token->id]))->assertNotFound();
    expect($token->fresh()->revoked)->toBeFalse();
});

it('syncs lead tools into settings and keeps disabled tools disabled', function () {
    $this->actingAs($this->superAdmin, 'admin')->post(route('admin.mcp.tools.sync'))->assertRedirect();
    $tool = McpTool::where('class_name', CreateLead::class)->firstOrFail();
    $this->patch(route('admin.mcp.tools.update', $tool), ['is_active' => false])->assertRedirect();
    $this->post(route('admin.mcp.tools.sync'))->assertRedirect();
    $this->get(route('admin.mcp.edit'))->assertOk()->assertInertia(fn ($page) => $page->has('mcpTools', 9));
    expect($tool->refresh()->is_active)->toBeFalse()->and($tool->required_scope)->toBe('mcp:leads.create');
});

it('prevents viewers from creating tokens or synchronizing the registry', function () {
    $viewer = Admin::factory()->create();
    $viewer->givePermissionTo('settings.mcp.view');
    $this->actingAs($viewer, 'admin')->post(route('admin.mcp.tokens.store'), ['name' => 'Denied'])->assertForbidden();
    $this->post(route('admin.mcp.tools.sync'))->assertForbidden();
    $this->assertDatabaseMissing('oauth_access_tokens', ['name' => 'Denied']);
});

it('delivers a new token through one time Inertia flash rather than history props', function () {
    $this->createPersonalAccessClient();
    $this->actingAs($this->superAdmin, 'admin')->post(route('admin.mcp.tokens.store'), ['name' => 'One time token'])
        ->assertRedirect()->assertInertiaFlash('mcpToken');
    $first = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia\Inertia::getVersion()])->get(route('admin.mcp.edit'))->assertOk();
    expect($first->json('flash.mcpToken'))->toBeString();
    expect(data_get($first->json(), 'props.flash.token'))->toBeNull();
    $this->get(route('admin.mcp.edit'))->assertOk()->assertJsonMissingPath('flash.mcpToken');
});

it('preserves registry identity disabled state and settings when tools move into module folders', function () {
    $legacy = McpTool::create(['name' => 'CreateLead', 'class_name' => 'App\Mcp\Tools\CreateLead', 'is_active' => false, 'settings' => ['note' => 'Keep existing settings']]);
    app(McpToolSyncService::class)->sync();
    expect($legacy->refresh()->class_name)->toBe(CreateLead::class)
        ->and($legacy->is_active)->toBeFalse()->and($legacy->settings)->toBe(['note' => 'Keep existing settings']);
    expect(McpTool::where('name', 'CreateLead')->count())->toBe(1);
});

it('syncs the package resolved category description and keeps registry switches unchanged', function () {
    app(McpToolSyncService::class)->sync();
    $tool = McpTool::where('class_name', GetCategoriesForModuleTool::class)->firstOrFail();
    $tool->update(['is_active' => false]);
    app(McpToolSyncService::class)->sync();
    expect($tool->refresh()->description)->toBe('List all categories for a given module (e.g. finance, product)')
        ->and($tool->is_active)->toBeFalse();
});
