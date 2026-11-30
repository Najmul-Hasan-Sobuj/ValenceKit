<?php

namespace App\Mcp\Tools\Leads;

use App\Http\Resources\Admin\LeadResource;
use App\Models\Lead;
use App\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Update only supplied fields of an existing lead. Null clears optional fields. Source identifiers cannot be changed. Closed leads have no pending follow-up. Setting details replaces the details object.')]
#[IsDestructive]
class UpdateLead extends BaseLeadTool
{
    public function handle(Request $request): Response
    {
        if ($denied = $this->denyUnlessAllowed($request, 'mcp:leads.update')) {
            return $denied;
        }

        $rules = LeadService::contactRules();
        $rules['name'] = ['sometimes', 'required', 'string', 'max:255'];
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            ...$rules,
            ...LeadService::workflowRules(partial: true),
        ]);
        $lead = Lead::query()->whereKey($data['id'])->first();
        if (! $lead) {
            return Response::error('Lead not found.');
        }
        unset($data['id']);
        if ($data === []) {
            return Response::error('Supply at least one field to update.');
        }
        $lead = app(LeadService::class)->update($lead, $data, $this->actor($request));

        return Response::json(['data' => (new LeadResource($lead))->resolve()]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Exact lead ID.')->min(1)->required(),
            ...$this->contactSchema($schema),
            'assigned_to' => $schema->integer()->nullable()->description('Active admin ID with leads access; null unassigns.')->min(1),
            'stage' => $schema->string()->enum(['new', 'contacted', 'qualified', 'won', 'lost']),
            'next_follow_up_at' => $schema->string()->nullable()->description('Follow-up date/time; null clears it.'),
        ];
    }
}
