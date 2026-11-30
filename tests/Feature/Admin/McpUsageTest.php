<?php

use App\Models\Admin;
use App\Models\McpUsageLog;
use Database\Seeders\RoleAndPermissionSeeder;

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->superAdmin = Admin::factory()->create();
    $this->superAdmin->assignRole('Super Admin');
});

it('can render mcp usage logs index with default date range', function () {
    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('logs')
            ->has('activityChart')
            ->has('stats')
            ->where('filters.from', now()->startOfMonth()->toDateString())
            ->where('filters.to', now()->toDateString())
        );
});

it('can filter mcp usage logs by same-day date range without range error', function () {
    McpUsageLog::create([
        'token_used' => 'test-token',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'TestAgent',
        'endpoint' => 'test-tool',
        'created_at' => now(),
    ]);

    $today = now()->toDateString();

    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['from' => $today, 'to' => $today]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('activityChart', 1)
        );
});

it('properly filters data and returns correct chart length for all quick ranges', function ($from, $to, $expectedCount, $expectedInterval) {
    $fromDate = value($from);
    $toDate = value($to);
    $count = value($expectedCount);

    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['from' => $fromDate, 'to' => $toDate]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->where('filters.from', $fromDate)
            ->where('filters.to', $toDate)
            ->where('chartInterval', $expectedInterval)
            ->has('activityChart', $count)
            ->has('logs')
            ->has('stats')
        );
})->with([
    'Today' => [fn () => now()->toDateString(), fn () => now()->toDateString(), 1, 'day'],
    'Yesterday' => [fn () => now()->subDay()->toDateString(), fn () => now()->subDay()->toDateString(), 1, 'day'],
    'Last 7 days' => [fn () => now()->subDays(6)->toDateString(), fn () => now()->toDateString(), 7, 'day'],
    'Last 30 days' => [fn () => now()->subDays(29)->toDateString(), fn () => now()->toDateString(), 30, 'day'],
    'This month' => [fn () => now()->startOfMonth()->toDateString(), fn () => now()->toDateString(), fn () => (int) now()->startOfMonth()->diffInDays(now()->startOfDay()) + 1, 'day'],
    'Last month' => [fn () => now()->subMonth()->startOfMonth()->toDateString(), fn () => now()->subMonth()->endOfMonth()->toDateString(), fn () => (int) now()->subMonth()->startOfMonth()->diffInDays(now()->subMonth()->endOfMonth()->startOfDay()) + 1, 'day'],
    'This year' => [fn () => now()->startOfYear()->toDateString(), fn () => now()->toDateString(), fn () => (int) now()->startOfYear()->diffInMonths(now()->startOfMonth()) + 1, 'month'],
]);

it('gracefully falls back to default date range when invalid dates are provided', function () {
    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['from' => 'invalid-date', 'to' => 'malformed-date']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->where('filters.from', now()->startOfMonth()->toDateString())
            ->where('filters.to', now()->toDateString())
        );
});

it('keeps different endpoints separate for the same client', function () {
    $ip = '192.168.1.100';
    $token = 'test-client-token';

    McpUsageLog::create([
        'token_used' => $token,
        'ip_address' => $ip,
        'user_agent' => 'Agent 1',
        'endpoint' => '/mcp/tools/list',
        'created_at' => now()->subMinutes(10),
    ]);

    McpUsageLog::create([
        'token_used' => $token,
        'ip_address' => $ip,
        'user_agent' => 'Agent 1',
        'endpoint' => '/mcp/tools/call',
        'created_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['from' => now()->toDateString(), 'to' => now()->toDateString()]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('logs.data', 2)
            ->where('stats.totalRequests', 2)
            ->where('logs.total', 2)
            ->where('logs.data.0.endpoint', '/mcp/tools/call')
            ->where('logs.data.1.endpoint', '/mcp/tools/list')
        );
});

it('can filter mcp usage logs by search query across ip, endpoint, and token', function () {
    McpUsageLog::create([
        'token_used' => 'special-alpha-token',
        'ip_address' => '10.20.30.40',
        'user_agent' => 'SearchTester',
        'endpoint' => '/mcp/tools/unique_action',
        'created_at' => now(),
    ]);

    McpUsageLog::create([
        'token_used' => 'other-beta-token',
        'ip_address' => '192.168.99.1',
        'user_agent' => 'OtherAgent',
        'endpoint' => '/mcp/resources/read',
        'created_at' => now(),
    ]);

    // Search by endpoint
    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['search' => 'unique_action']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('logs.data', 1)
            ->where('logs.data.0.endpoint', '/mcp/tools/unique_action')
            ->where('filters.search', 'unique_action')
        );

    // Search by IP
    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['search' => '10.20.30.40']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('logs.data', 1)
            ->where('logs.data.0.ip_address', '10.20.30.40')
        );

    // Search by token
    $this->actingAs($this->superAdmin, 'admin')
        ->get(route('admin.mcp.usage.index', ['search' => 'special-alpha']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/McpUsage')
            ->has('logs.data', 1)
            ->where('logs.data.0.token_used', 'special-alpha-token')
        );
});

it('distinguishes method and tool calls on the same MCP endpoint and searches tool names', function () {
    McpUsageLog::create(['token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit', 'rpc_method' => 'tools/call', 'tool_name' => 'create-lead', 'admin_id' => $this->superAdmin->id, 'ip_address' => '127.0.0.1']);
    McpUsageLog::create(['token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit', 'rpc_method' => 'tools/list', 'admin_id' => $this->superAdmin->id, 'ip_address' => '127.0.0.1']);
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index', ['search' => 'create-lead']))
        ->assertOk()->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('logs.data.0.rpc_method', 'tools/call')->where('logs.data.0.tool_name', 'create-lead'));
    $this->get(route('admin.mcp.usage.index', ['search' => 'tools/list']))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('logs.data.0.rpc_method', 'tools/list'));
});

it('applies the same tool filter to the table chart and statistics', function () {
    McpUsageLog::create(['token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit', 'rpc_method' => 'tools/call', 'tool_name' => 'create-lead', 'ip_address' => '127.0.0.1']);
    McpUsageLog::create(['token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit', 'rpc_method' => 'tools/call', 'tool_name' => 'list-leads', 'ip_address' => '127.0.0.2']);
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index', ['search' => 'create-lead', 'from' => today()->toDateString(), 'to' => today()->toDateString()]))
        ->assertOk()->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('activityChart.0.requests', 1)
        ->where('stats.totalRequests', 1)->where('stats.uniqueClients', 1)->where('stats.todayRequests', 1));
});

it('shows identical activity once with its latest time and request metadata', function () {
    $this->travelTo(now()->startOfDay()->addHours(12));
    $attributes = [
        'admin_id' => $this->superAdmin->id, 'token_used' => 'passport_token',
        'rpc_method' => 'tools/call', 'tool_name' => 'list-leads', 'endpoint' => '/mcp/valencekit',
        'response_status' => 200, 'ip_address' => '127.0.0.1',
    ];
    McpUsageLog::create([...$attributes, 'duration_ms' => 10])->forceFill(['created_at' => now()->subMinutes(10)])->save();
    $latest = McpUsageLog::create([...$attributes, 'duration_ms' => 14, 'request_id' => '719585bf-81f3-465e-9c16-e12523344348']);
    $latest->forceFill(['created_at' => now()->subMinute()])->save();
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('logs.total', 1)
            ->where('logs.data.0.id', $latest->id)->where('logs.data.0.created_at', $latest->created_at->toISOString())
            ->where('logs.data.0.duration_ms', 14)->where('logs.data.0.request_id', $latest->request_id)
            ->where('stats.totalRequests', 2)->where('stats.todayRequests', 2));
});

it('does not combine different users tokens methods tools results ips or endpoints', function (array $change) {
    $attributes = [
        'admin_id' => $this->superAdmin->id, 'token_used' => 'passport_token',
        'rpc_method' => 'tools/call', 'tool_name' => 'list-leads', 'endpoint' => '/mcp/valencekit',
        'response_status' => 200, 'ip_address' => '127.0.0.1',
    ];
    McpUsageLog::create($attributes);
    McpUsageLog::create([...$attributes, ...$change]);
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 2)->where('logs.total', 2));
})->with([
    'actor' => [['admin_id' => null]],
    'token' => [['token_used' => 'oauth_token']],
    'method' => [['rpc_method' => 'tools/list']],
    'tool' => [['tool_name' => 'get-lead']],
    'result' => [['response_status' => 400]],
    'IP' => [['ip_address' => '127.0.0.2']],
    'endpoint' => [['endpoint' => '/mcp/other']],
]);

it('groups before paginating so duplicate requests do not consume table rows', function () {
    foreach (range(1, 25) as $number) {
        foreach (range(1, 2) as $request) {
            McpUsageLog::create([
                'token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit',
                'rpc_method' => 'tools/call', 'tool_name' => 'tool-'.$number, 'response_status' => 200,
                'ip_address' => '127.0.0.1',
            ]);
        }
    }
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index', ['page' => 2]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 5)->where('logs.total', 25)->where('stats.totalRequests', 50));
});

it('chooses the latest matching activity within the selected date range', function () {
    $this->travelTo(now()->startOfDay()->addHours(12));
    $attributes = ['token_used' => 'passport_token', 'endpoint' => '/mcp/valencekit', 'tool_name' => 'list-leads', 'rpc_method' => 'tools/call', 'response_status' => 200, 'ip_address' => '127.0.0.1'];
    $yesterday = McpUsageLog::create($attributes);
    $yesterday->forceFill(['created_at' => now()->subDay()])->save();
    McpUsageLog::create($attributes);
    $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index', ['from' => now()->subDay()->toDateString(), 'to' => now()->subDay()->toDateString()]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('logs.data.0.id', $yesterday->id)->where('stats.totalRequests', 1));
});

it('keeps successful failed and unrecorded MCP outcomes separate even when HTTP status matches', function () {
    $base = ['token_used' => 'passport_token', 'rpc_method' => 'tools/call', 'tool_name' => 'create-lead', 'endpoint' => '/mcp/valencekit', 'response_status' => 200, 'ip_address' => '127.0.0.1'];
    McpUsageLog::create([...$base, 'mcp_is_error' => false]);
    McpUsageLog::create([...$base, 'mcp_is_error' => true]);
    McpUsageLog::create([...$base, 'mcp_is_error' => true]);
    McpUsageLog::create($base);
    $response = $this->actingAs($this->superAdmin, 'admin')->get(route('admin.mcp.usage.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('logs.data', 3)->where('logs.total', 3)->where('stats.totalRequests', 4));
    $outcomes = collect($response->viewData('page')['props']['logs']['data'])->pluck('mcp_is_error')->all();
    expect($outcomes)->toContain(true, false, null);
});

it('rejects invalid usage search values with validation errors', function (mixed $search) {
    $this->actingAs($this->superAdmin, 'admin')
        ->getJson(route('admin.mcp.usage.index', ['search' => $search]))
        ->assertUnprocessable()->assertJsonValidationErrors('search');
})->with([
    'array' => [['value']],
    'oversized string' => [str_repeat('a', 256)],
]);
