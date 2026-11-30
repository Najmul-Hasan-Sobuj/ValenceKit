<?php

use App\Mcp\Tools\Leads\CreateLead;
use App\Mcp\Tools\Leads\DeleteLead;
use App\Mcp\Tools\Leads\GetLead;
use App\Mcp\Tools\Leads\ListLeads;
use App\Mcp\Tools\Leads\UpdateLead;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\McpTool;
use App\Models\McpUsageLog;
use App\Models\Module;
use App\Notifications\AdminNotification;
use App\Services\AuditLogService;
use App\Services\McpToolSyncService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    app(McpToolSyncService::class)->sync();
    $this->admin = Admin::factory()->create(['must_change_password' => false]);
    $this->admin->assignRole('Super Admin');
    $this->createPersonalAccessClient();
    $this->token = $this->admin->createToken('MCP lead tests', ['mcp:use'])->accessToken;
});

/** @param array<string, mixed> $arguments */
function callLeadTool(string $name, array $arguments = [], ?string $token = null): TestResponse
{
    Once::flush();
    auth()->forgetGuards();

    return test()->withToken($token ?? test()->token)
        ->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp/valencekit', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ]);
}

/** @return array<string, mixed> */
function leadToolData(TestResponse $response): array
{
    $response->assertOk()->assertJsonPath('result.isError', false);

    return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
}

it('creates a manual lead and audits it once for retried request ids', function () {
    $data = ['name' => 'MCP Customer', 'email' => 'client@example.test', 'request_id' => (string) Str::uuid()];
    $first = leadToolData(callLeadTool('create-lead', $data));
    $second = leadToolData(callLeadTool('create-lead', $data));
    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and($second['data']['id'])->toBe($first['data']['id']);
    $this->assertDatabaseCount('leads', 1);
    $this->assertDatabaseHas('leads', ['name' => 'MCP Customer', 'source' => 'manual']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.created', 'actor_id' => $this->admin->id, 'actor_type' => Admin::class]);
    expect(AuditLog::where('action', 'lead.created')->count())->toBe(1);
});

it('ignores server owned fields and never changes a lead source through updates', function () {
    $created = leadToolData(callLeadTool('create-lead', ['name' => 'Manual', 'source' => 'google_maps', 'source_id' => 'injected', 'assigned_to' => $this->admin->id]));
    $lead = Lead::findOrFail($created['data']['id']);
    expect($lead->source)->toBe('manual')->and($lead->source_id)->not->toBe('injected')->and($lead->assigned_to)->toBeNull();
    leadToolData(callLeadTool('update-lead', ['id' => $lead->id, 'name' => 'Updated', 'source' => 'google_maps', 'source_id' => 'injected']));
    expect($lead->refresh()->source)->toBe('manual')->and($lead->source_id)->toBe($created['data']['source_id']);
});

it('searches contact fields and paginates with a stage filter', function () {
    Lead::factory()->count(3)->create(['name' => 'Match', 'stage' => 'qualified']);
    Lead::factory()->create(['name' => 'Match', 'stage' => 'lost']);
    $page = leadToolData(callLeadTool('list-leads', ['search' => 'Match', 'stage' => 'qualified', 'per_page' => 2, 'page' => 2]));
    expect($page['total'])->toBe(3)->and($page['current_page'])->toBe(2)->and($page['data'])->toHaveCount(1);
    $lead = Lead::factory()->create(['name' => 'Other', 'email' => 'unique@example.test']);
    $page = leadToolData(callLeadTool('list-leads', ['search' => 'unique@example.test']));
    expect($page['data'][0]['id'])->toBe($lead->id)->and($page['total'])->toBe(1);
});

it('reads one lead with its details', function () {
    $lead = Lead::factory()->create(['details' => ['description' => 'Full lead details']]);
    $data = leadToolData(callLeadTool('get-lead', ['id' => $lead->id]));
    expect($data['data']['id'])->toBe($lead->id)->and($data['data']['details']['description'])->toBe('Full lead details');
});

it('updates only supplied fields and audits changed contact information', function () {
    $lead = Lead::factory()->create(['name' => 'Original', 'phone' => '01234', 'email' => 'old@example.test']);
    leadToolData(callLeadTool('update-lead', ['id' => $lead->id, 'email' => 'new@example.test', 'phone' => null]));
    $this->assertDatabaseHas('leads', ['id' => $lead->id, 'name' => 'Original', 'email' => 'new@example.test', 'phone' => null]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.updated', 'subject_id' => $lead->id, 'actor_id' => $this->admin->id]);
});

it('preserves assignment notifications and clears follow ups when closing leads', function () {
    Notification::fake();
    $assignee = Admin::factory()->create();
    $assignee->givePermissionTo('leads.view');
    $lead = Lead::factory()->create(['next_follow_up_at' => now()->addDay(), 'follow_up_notified_at' => now()]);
    leadToolData(callLeadTool('update-lead', ['id' => $lead->id, 'assigned_to' => $assignee->id, 'stage' => 'contacted']));
    Notification::assertSentTo($assignee, AdminNotification::class);
    expect($lead->refresh()->follow_up_notified_at)->toBeNull();
    leadToolData(callLeadTool('update-lead', ['id' => $lead->id, 'stage' => 'won']));
    expect($lead->refresh()->next_follow_up_at)->toBeNull();
    leadToolData(callLeadTool('update-lead', ['id' => $lead->id, 'next_follow_up_at' => now()->addWeek()->toIso8601String(), 'assigned_to' => null]));
    expect($lead->refresh()->next_follow_up_at)->toBeNull()->and($lead->assigned_to)->toBeNull();
});

it('rejects assignment to accounts without leads access', function () {
    $lead = Lead::factory()->create();
    $admin = Admin::factory()->create();
    callLeadTool('update-lead', ['id' => $lead->id, 'assigned_to' => $admin->id])->assertOk()->assertJsonPath('result.isError', true);
    expect($lead->refresh()->assigned_to)->toBeNull();
    $this->assertDatabaseMissing('audit_logs', ['action' => 'lead.updated']);
});

it('deletes exactly one lead and records the actor', function () {
    $lead = Lead::factory()->create();
    $other = Lead::factory()->create();
    $data = leadToolData(callLeadTool('delete-lead', ['id' => $lead->id]));
    expect($data['deleted'])->toBeTrue();
    $this->assertModelMissing($lead);
    $this->assertModelExists($other);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.deleted', 'subject_id' => $lead->id, 'actor_id' => $this->admin->id]);
});

it('rejects invalid lead input without writing data', function (string $tool, array $arguments) {
    callLeadTool($tool, $arguments)->assertOk()->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('leads', 0);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'lead.created']);
})->with([
    'missing name' => ['create-lead', []],
    'invalid email' => ['create-lead', ['name' => 'Test', 'email' => 'invalid']],
    'unsafe URL' => ['create-lead', ['name' => 'Test', 'website' => 'javascript:alert(1)']],
    'unsafe nested URL' => ['create-lead', ['name' => 'Test', 'details' => ['images' => ['javascript:alert(1)']]]],
    'invalid rating' => ['create-lead', ['name' => 'Test', 'rating' => 6]],
    'invalid retry UUID' => ['create-lead', ['name' => 'Test', 'request_id' => 'not-a-uuid']],
    'unsafe page size' => ['list-leads', ['per_page' => 1000]],
    'invalid stage' => ['update-lead', ['id' => 1, 'stage' => 'invalid']],
    'missing delete id' => ['delete-lead', []],
]);

it('returns tool errors for missing lead ids', function (string $tool) {
    callLeadTool($tool, ['id' => 999, 'name' => 'Missing'])->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Lead not found.');
})->with(['get-lead', 'update-lead', 'delete-lead']);

it('requires the current mapped permission for every lead tool', function (string $tool, string $permission) {
    $admin = Admin::factory()->create(['must_change_password' => false]);
    $token = $admin->createToken('Limited agent', ['mcp:use'])->accessToken;
    callLeadTool($tool, [], $token)->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'This MCP token does not have the required scope.');
    $admin->givePermissionTo($permission);
    $arguments = match ($tool) {
        'create-lead' => ['name' => 'Allowed'],
        'get-lead', 'delete-lead' => ['id' => Lead::factory()->create()->id],
        'update-lead' => ['id' => Lead::factory()->create()->id, 'name' => 'Allowed'],
        default => [],
    };
    leadToolData(callLeadTool($tool, $arguments, $token));
    $admin->revokePermissionTo($permission);
    callLeadTool($tool, [], $token)->assertOk()->assertJsonPath('result.isError', true);
})->with([
    ['list-leads', 'leads.view'], ['get-lead', 'leads.view'], ['create-lead', 'leads.create'],
    ['update-lead', 'leads.manage'], ['delete-lead', 'leads.delete'],
]);

it('blocks all lead operations when either module is disabled', function (string $module) {
    Module::create(['key' => $module, 'enabled' => false]);
    $response = callLeadTool('create-lead', ['name' => 'Blocked']);
    if ($module === 'mcp') {
        $response->assertNotFound();
    } else {
        $response->assertBadRequest()->assertJsonPath('error.code', -32602);
    }
    $this->assertDatabaseCount('leads', 0);
})->with(['mcp', 'leads']);

it('uses settings switches to hide and block tools and preserves the switch after sync', function () {
    $tool = McpTool::where('class_name', CreateLead::class)->firstOrFail();
    Cache::put('active_mcp_tools', [CreateLead::class]);
    $this->actingAs($this->admin, 'admin')->patch(route('admin.mcp.tools.update', $tool), ['is_active' => false])->assertRedirect();
    app(McpToolSyncService::class)->sync();
    expect($tool->refresh()->is_active)->toBeFalse()->and(Cache::has('active_mcp_tools'))->toBeFalse();
    $response = callLeadTool('create-lead', ['name' => 'Blocked']);
    $response->assertBadRequest()->assertJsonPath('error.code', -32602);
    $this->assertDatabaseCount('leads', 0);
    $this->actingAs($this->admin, 'admin')->patch(route('admin.mcp.tools.update', $tool), ['is_active' => true])->assertRedirect();
    leadToolData(callLeadTool('create-lead', ['name' => 'Restored']));
});

it('does not accept revoked MCP tokens or lead import tokens', function () {
    $result = $this->admin->createToken('Revoked', ['mcp:use']);
    $result->token->revoke();
    callLeadTool('list-leads', [], $result->accessToken)->assertUnauthorized();
    $importToken = $this->admin->createToken('Importer', ['leads:import'])->accessToken;
    callLeadTool('list-leads', [], $importToken)->assertUnauthorized();
});

it('rejects agents whose admin must change their password', function () {
    $this->admin->update(['must_change_password' => true]);
    callLeadTool('create-lead', ['name' => 'Blocked'])->assertUnauthorized();
    $this->assertDatabaseCount('leads', 0);
});

it('registers lead schemas and destructive hints for clients', function () {
    foreach ([ListLeads::class, GetLead::class, CreateLead::class, UpdateLead::class, DeleteLead::class] as $class) {
        expect((new $class)->toArray()['inputSchema']['properties'])->not->toBeEmpty();
    }
    expect((new DeleteLead)->toArray()['annotations']['destructiveHint'])->toBeTrue()
        ->and((new ListLeads)->toArray()['annotations']['readOnlyHint'])->toBeTrue();
});

it('rejects an empty update without recording a mutation', function () {
    $lead = Lead::factory()->create();
    callLeadTool('update-lead', ['id' => $lead->id])->assertOk()->assertJsonPath('result.isError', true);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'lead.updated']);
});

it('denies an expired real token and an inactive admin', function (string $condition) {
    $result = $this->admin->createToken('Expired or inactive', ['mcp:use']);
    if ($condition === 'expired') {
        $result->token->update(['expires_at' => now()->subMinute()]);
    } else {
        $this->admin->update(['is_active' => false]);
    }
    callLeadTool('create-lead', ['name' => 'Blocked'], $result->accessToken)->assertUnauthorized();
    $this->assertDatabaseCount('leads', 0);
})->with(['expired', 'inactive']);

it('hides disabled lead tools from discovery', function () {
    $tool = McpTool::where('class_name', DeleteLead::class)->firstOrFail();
    $tool->update(['is_active' => false]);
    Cache::forget('active_mcp_tools');
    Once::flush();
    auth()->forgetGuards();
    $response = $this->withToken($this->token)->withHeader('Accept', 'application/json, text/event-stream')
        ->postJson('/mcp/valencekit', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass])
        ->assertOk();
    expect(collect($response->json('result.tools'))->pluck('name')->all())->toContain('create-lead')->not->toContain('delete-lead');
});

it('routes lead mutations through the write rate limiter', function (string $name) {
    $request = Request::create('/mcp/valencekit', 'POST', ['method' => 'tools/call', 'params' => ['name' => $name]]);
    $limit = RateLimiter::limiter('mcp')($request);
    expect($limit->maxAttempts)->toBe(20);
})->with(['create-lead', 'update-lead', 'delete-lead']);

it('records the tool name without storing its arguments in usage logs', function () {
    leadToolData(callLeadTool('create-lead', ['name' => 'Log verification', 'email' => 'private@example.test']));
    $this->assertDatabaseHas('mcp_usage_logs', ['rpc_method' => 'tools/call', 'tool_name' => 'create-lead', 'endpoint' => '/mcp/valencekit', 'admin_id' => $this->admin->id]);
    $log = McpUsageLog::where('tool_name', 'create-lead')->firstOrFail();
    expect(json_encode($log->toArray()))->not->toContain('private@example.test');
});

it('isolates create retry keys between admins without granting access to another admins lead', function () {
    $requestId = (string) Str::uuid();
    $first = leadToolData(callLeadTool('create-lead', ['name' => 'First admin lead', 'email' => 'first@example.test', 'request_id' => $requestId]));
    $other = Admin::factory()->create(['must_change_password' => false]);
    $other->givePermissionTo('leads.create');
    $otherToken = $other->createToken('Create only', ['mcp:use'])->accessToken;
    $second = leadToolData(callLeadTool('create-lead', ['name' => 'Second admin lead', 'request_id' => $requestId], $otherToken));
    expect($other->can('leads.view'))->toBeFalse();
    expect($second['created'])->toBeTrue()->and($second['data']['id'])->not->toBe($first['data']['id'])
        ->and($second['data']['name'])->toBe('Second admin lead')->and($second['data']['email'])->toBeNull();
    $this->assertDatabaseCount('leads', 2);
});

it('rejects changed payloads for an existing create retry key', function () {
    $requestId = (string) Str::uuid();
    leadToolData(callLeadTool('create-lead', ['name' => 'Original request', 'request_id' => $requestId]));
    callLeadTool('create-lead', ['name' => 'Changed request', 'request_id' => $requestId])
        ->assertOk()->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('leads', 1);
    $this->assertDatabaseHas('leads', ['name' => 'Original request']);
    $this->assertDatabaseMissing('leads', ['name' => 'Changed request']);
});

it('retains legacy retry keys only for the admin who created the original lead', function () {
    $requestId = (string) Str::uuid();
    $legacy = Lead::factory()->create(['source' => 'manual', 'source_id' => $requestId, 'name' => 'Legacy lead']);
    app(AuditLogService::class)->created('lead.created', $legacy, actor: $this->admin);
    $retry = leadToolData(callLeadTool('create-lead', ['name' => 'Legacy lead', 'request_id' => $requestId]));
    expect($retry['created'])->toBeFalse()->and($retry['data']['id'])->toBe($legacy->id);
    $other = Admin::factory()->create(['must_change_password' => false]);
    $other->givePermissionTo('leads.create');
    $otherToken = $other->createToken('Create only', ['mcp:use'])->accessToken;
    $created = leadToolData(callLeadTool('create-lead', ['name' => 'Other admin lead', 'request_id' => $requestId], $otherToken));
    expect($created['created'])->toBeTrue()->and($created['data']['id'])->not->toBe($legacy->id);
});

it('records MCP success and validation failure separately from HTTP transport status', function () {
    leadToolData(callLeadTool('create-lead', ['name' => 'Successful request']));
    $success = McpUsageLog::latest('id')->firstOrFail();
    expect($success->response_status)->toBe(200)->and($success->mcp_is_error)->toBeFalse();
    callLeadTool('create-lead', ['name' => 'Invalid request', 'email' => 'invalid'])->assertOk()->assertJsonPath('result.isError', true);
    $failure = McpUsageLog::latest('id')->firstOrFail();
    expect($failure->response_status)->toBe(200)->and($failure->mcp_is_error)->toBeTrue();
});

it('accepts a create retry with reordered object keys without undoing later edits', function () {
    $data = [
        'name' => 'Original name', 'request_id' => (string) Str::uuid(),
        'details' => ['latitude' => 23.8, 'longitude' => 90.4, 'socials' => [
            'facebook' => 'https://facebook.com/example', 'instagram' => 'https://instagram.com/example',
        ]],
    ];
    $created = leadToolData(callLeadTool('create-lead', $data));
    leadToolData(callLeadTool('update-lead', ['id' => $created['data']['id'], 'name' => 'Edited name']));
    $data['details'] = ['socials' => [
        'instagram' => 'https://instagram.com/example', 'facebook' => 'https://facebook.com/example',
    ], 'longitude' => 90.4, 'latitude' => 23.8];

    $retry = leadToolData(callLeadTool('create-lead', $data));

    expect($retry['created'])->toBeFalse()->and($retry['data']['id'])->toBe($created['data']['id'])
        ->and($retry['data']['name'])->toBe('Edited name');
    $this->assertDatabaseCount('leads', 1);
    expect(AuditLog::where('action', 'lead.created')->count())->toBe(1);
});

it('rejects create retries that change list order', function () {
    $data = ['name' => 'Hours', 'request_id' => (string) Str::uuid(), 'details' => ['hours' => ['Monday 9-5', 'Tuesday 10-6']]];
    leadToolData(callLeadTool('create-lead', $data));
    $data['details']['hours'] = ['Tuesday 10-6', 'Monday 9-5'];

    callLeadTool('create-lead', $data)->assertOk()->assertJsonPath('result.isError', true);

    expect(Lead::firstOrFail()->details['hours'])->toBe(['Monday 9-5', 'Tuesday 10-6']);
    $this->assertDatabaseCount('leads', 1);
});

it('rejects retries when the original creation snapshot is unavailable', function () {
    $requestId = (string) Str::uuid();
    Lead::factory()->create(['source' => 'manual', 'source_id' => $this->admin->id.':'.$requestId, 'name' => 'Existing lead']);

    callLeadTool('create-lead', ['name' => 'Existing lead', 'request_id' => $requestId])
        ->assertOk()->assertJsonPath('result.isError', true);

    $this->assertDatabaseCount('leads', 1);
});

it('blocks finance writes at the MCP endpoint until the password change is complete', function () {
    $this->admin->update(['must_change_password' => true]);
    $data = ['type' => 'income', 'amount' => 100, 'description' => 'Password guard', 'category' => 'client_retainer'];

    callLeadTool('record-transaction-tool', $data)->assertUnauthorized();
    $this->assertDatabaseMissing('finance_transactions', ['description' => 'Password guard']);

    $this->admin->update(['must_change_password' => false]);
    callLeadTool('record-transaction-tool', $data)->assertOk()->assertJsonPath('result.isError', false);
    $this->assertDatabaseHas('finance_transactions', ['description' => 'Password guard']);
});
