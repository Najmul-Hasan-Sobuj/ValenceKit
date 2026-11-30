<?php

use App\Models\Admin;
use App\Models\Lead;
use App\Models\Module;
use App\Models\User;
use App\Services\LeadService;
use Database\Seeders\RoleAndPermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->createPersonalAccessClient();
    $this->admin = Admin::factory()->create();
    $this->admin->givePermissionTo(['leads.view', 'leads.import', 'leads.export', 'leads.delete']);
    $this->payload = ['source' => 'google_maps', 'source_id' => 'cid:1234', 'name' => 'Dhaka Dental', 'phone' => '01712345678'];
});

it('imports once and enriches a retry without replacing known contact details', function () {
    $token = $this->admin->createToken('Scout', ['leads:import'])->accessToken;
    $this->withToken($token)->postJson(route('api.leads.webhook'), $this->payload)
        ->assertCreated()->assertJsonPath('created', true);
    $this->withToken($token)->postJson(route('api.leads.webhook'), [...$this->payload, 'phone' => 'changed', 'email' => 'hello@example.com'])
        ->assertOk()->assertJsonPath('created', false);
    $this->assertDatabaseCount('leads', 1);
    $this->assertDatabaseHas('leads', ['phone' => '01712345678', 'email' => 'hello@example.com']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.imported', 'actor_id' => $this->admin->id]);
});

it('rejects untrusted payload fields and unsafe links', function () {
    $token = $this->admin->createToken('Scout', ['leads:import'])->accessToken;
    $this->withToken($token)->postJson(route('api.leads.webhook'), [...$this->payload,
        'website' => 'javascript:alert(1)', 'details' => ['unexpected' => 'value'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['website', 'details']);
    $this->assertDatabaseCount('leads', 0);
});

it('rejects invalid authorization for imports', function (string $condition) {
    $result = $this->admin->createToken('Scout', [$condition === 'scope' ? 'mcp:use' : 'leads:import']);
    match ($condition) {
        'permission' => $this->admin->revokePermissionTo('leads.import'),
        'inactive' => $this->admin->update(['is_active' => false]),
        'password' => $this->admin->update(['must_change_password' => true]),
        'expired' => $result->token->update(['expires_at' => now()->subMinute()]),
        default => null,
    };
    $this->withToken($result->accessToken)->postJson(route('api.leads.webhook'), $this->payload)->assertForbidden();
    $this->assertDatabaseCount('leads', 0);
})->with(['scope', 'permission', 'inactive', 'password', 'expired']);

it('rejects guests and revoked tokens', function () {
    $this->postJson(route('api.leads.webhook'), $this->payload)->assertUnauthorized();
    $result = $this->admin->createToken('Scout', ['leads:import']);
    $result->token->revoke();
    $this->withToken($result->accessToken)->postJson(route('api.leads.webhook'), $this->payload)->assertUnauthorized();
});

it('rejects user tokens even with a matching scope', function () {
    $this->createPersonalAccessClient('users');
    $user = User::factory()->create();
    $token = $user->createToken('Wrong provider', ['leads:import'])->accessToken;
    $this->withToken($token)->postJson(route('api.leads.webhook'), $this->payload)->assertUnauthorized();
});

it('lists and searches leads for authorized admins', function () {
    Lead::factory()->create(['name' => 'Dhaka Dental']);
    Lead::factory()->create(['name' => 'Chattogram Bakery']);
    $this->actingAs($this->admin, 'admin')->get(route('admin.leads.index', ['search' => 'Dental']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin/leads/Index')
        ->has('leads.data', 1)->where('leads.data.0.name', 'Dhaka Dental')->has('tokens', 0));
});

it('enforces granular permissions on admin operations', function () {
    $admin = Admin::factory()->create();
    $lead = Lead::factory()->create();
    $this->actingAs($admin, 'admin')->get(route('admin.leads.index'))->assertForbidden();
    $this->get(route('admin.leads.export'))->assertForbidden();
    $this->delete(route('admin.leads.destroy', $lead))->assertForbidden();
    $this->postJson(route('admin.leads.tokens.store'), ['name' => 'Scout'])->assertForbidden();
});

it('issues a scoped token without caching and revokes only owned lead tokens', function () {
    $response = $this->actingAs($this->admin, 'admin')->postJson(route('admin.leads.tokens.store'), ['name' => 'Scout'])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->json('token'))->toBeString();
    $token = $this->admin->tokens()->firstOrFail();
    expect($token->scopes)->toBe(['leads:import']);
    expect($token->expires_at->diffInDays(now(), true))->toBeBetween(29, 31);
    $other = Admin::factory()->create()->createToken('Other', ['leads:import'])->token;
    $mcp = $this->admin->createToken('MCP', ['mcp:use'])->token;
    $this->delete(route('admin.leads.tokens.destroy', $other->id))->assertNotFound();
    $this->delete(route('admin.leads.tokens.destroy', $mcp->id))->assertNotFound();
    $this->delete(route('admin.leads.tokens.destroy', $token->id))->assertRedirect();
    expect($token->fresh()->revoked)->toBeTrue();
});

it('exports safe CSV and audits deletion', function () {
    $lead = Lead::factory()->create(['name' => '=HYPERLINK("https://example.com")']);
    $response = $this->actingAs($this->admin, 'admin')->get(route('admin.leads.export'))->assertOk();
    expect($response->streamedContent())->toContain("'=HYPERLINK");
    $this->delete(route('admin.leads.destroy', $lead))->assertRedirect();
    $this->assertModelMissing($lead);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.deleted']);
});

it('creates manual leads through the admin form and audits the actor', function () {
    $this->admin->givePermissionTo('leads.create');
    $this->actingAs($this->admin, 'admin')->post(route('admin.leads.store'), [
        'name' => 'Manual Customer', 'email' => 'manual@example.test', 'phone' => '01234',
        'source' => 'google_maps', 'source_id' => 'injected',
    ])->assertRedirect()->assertSessionHas('success', 'Lead created.');
    $this->assertDatabaseHas('leads', ['name' => 'Manual Customer', 'source' => 'manual', 'email' => 'manual@example.test']);
    $this->assertDatabaseMissing('leads', ['source_id' => 'injected']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.created', 'actor_id' => $this->admin->id]);
});

it('updates contact information without changing imported source identifiers', function () {
    $this->admin->givePermissionTo('leads.manage');
    $lead = Lead::factory()->create(['source' => 'google_maps', 'source_id' => 'original', 'phone' => '01234']);
    $this->actingAs($this->admin, 'admin')->patch(route('admin.leads.update', $lead), [
        'name' => 'Edited Customer', 'email' => 'edited@example.test', 'stage' => 'qualified',
        'source' => 'manual', 'source_id' => 'injected',
    ])->assertRedirect()->assertSessionHas('success', 'Lead updated.');
    $this->assertDatabaseHas('leads', ['id' => $lead->id, 'name' => 'Edited Customer', 'email' => 'edited@example.test', 'phone' => '01234', 'stage' => 'qualified', 'source_id' => 'original']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'lead.updated', 'subject_id' => $lead->id]);
});

it('requires separate permissions for manual create edit and bulk delete', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo('leads.view');
    $lead = Lead::factory()->create();
    $this->actingAs($admin, 'admin')->post(route('admin.leads.store'), ['name' => 'Denied'])->assertForbidden();
    $this->patch(route('admin.leads.update', $lead), ['name' => 'Denied', 'stage' => 'new'])->assertForbidden();
    $this->post(route('admin.leads.bulk-destroy'), ['ids' => [$lead->id]])->assertForbidden();
    $this->assertModelExists($lead);
    $this->assertDatabaseMissing('leads', ['name' => 'Denied']);
});

it('deletes only selected leads and audits every deletion', function () {
    $selected = Lead::factory()->count(2)->create();
    $untouched = Lead::factory()->create();
    $this->actingAs($this->admin, 'admin')->post(route('admin.leads.bulk-destroy'), ['ids' => $selected->modelKeys()])
        ->assertRedirect()->assertSessionHas('success', 'Selected leads deleted.');
    foreach ($selected as $lead) {
        $this->assertModelMissing($lead);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead.deleted', 'subject_id' => $lead->id, 'actor_id' => $this->admin->id]);
    }
    $this->assertModelExists($untouched);
});

it('rejects invalid bulk selections without deleting valid records', function (string $condition) {
    $lead = Lead::factory()->create();
    $ids = match ($condition) {
        'empty' => [], 'missing' => [$lead->id, $lead->id + 100],
        'duplicate' => [$lead->id, $lead->id], 'too many' => range(1, 101),
    };
    $this->actingAs($this->admin, 'admin')->post(route('admin.leads.bulk-destroy'), ['ids' => $ids])->assertSessionHasErrors();
    $this->assertModelExists($lead);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'lead.deleted']);
})->with(['empty', 'missing', 'duplicate', 'too many']);

it('validates contact data for manual create and edit', function () {
    $this->admin->givePermissionTo(['leads.create', 'leads.manage']);
    $this->actingAs($this->admin, 'admin')->post(route('admin.leads.store'), [
        'name' => '', 'email' => 'invalid', 'website' => 'javascript:alert(1)',
    ])->assertSessionHasErrors(['name', 'email', 'website']);
    $this->assertDatabaseCount('leads', 0);
    $lead = Lead::factory()->create();
    $this->patch(route('admin.leads.update', $lead), ['name' => '', 'stage' => 'invalid'])->assertSessionHasErrors(['name', 'stage']);
});

it('blocks new lead entry points while the module is disabled', function () {
    Module::create(['key' => 'leads', 'enabled' => false]);
    $this->admin->givePermissionTo('leads.create');
    $this->actingAs($this->admin, 'admin')->post(route('admin.leads.store'), ['name' => 'Blocked'])->assertNotFound();
    $this->post(route('admin.leads.bulk-destroy'), ['ids' => [1]])->assertNotFound();
    $this->assertDatabaseCount('leads', 0);
});

it('saves contact changes without reverting a stage changed after the form was opened', function () {
    $this->admin->givePermissionTo('leads.manage');
    $lead = Lead::factory()->create(['name' => 'Original contact', 'stage' => 'new']);
    app(LeadService::class)->update($lead, ['stage' => 'won'], $this->admin);
    $this->actingAs($this->admin, 'admin')->patch(route('admin.leads.update', $lead), [
        'name' => 'Edited contact', 'email' => 'edited@example.test',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('leads', ['id' => $lead->id, 'name' => 'Edited contact', 'stage' => 'won', 'email' => 'edited@example.test']);
});

it('rejects empty updates while preserving the existing workflow form', function () {
    $this->admin->givePermissionTo('leads.manage');
    $lead = Lead::factory()->create();
    $this->actingAs($this->admin, 'admin')->patch(route('admin.leads.update', $lead), [])->assertSessionHasErrors('name');
    $this->patch(route('admin.leads.update', $lead), ['stage' => 'contacted'])->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('leads', ['id' => $lead->id, 'stage' => 'contacted']);
});
