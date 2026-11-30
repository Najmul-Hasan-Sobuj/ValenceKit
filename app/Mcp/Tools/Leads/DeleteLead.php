<?php

namespace App\Mcp\Tools\Leads;

use App\Models\Lead;
use App\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Permanently delete exactly one lead by ID. Confirm the intended lead with the user before calling this destructive tool.')]
#[IsDestructive]
class DeleteLead extends BaseLeadTool
{
    public function handle(Request $request): Response
    {
        if ($denied = $this->denyUnlessAllowed($request, 'mcp:leads.delete')) {
            return $denied;
        }

        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $lead = Lead::query()->whereKey($data['id'])->first();
        if (! $lead) {
            return Response::error('Lead not found.');
        }
        app(LeadService::class)->delete($lead, $this->actor($request));

        return Response::json(['deleted' => true, 'id' => $data['id']]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Exact ID of the lead to permanently delete.')->min(1)->required(),
        ];
    }
}
