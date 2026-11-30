<?php

namespace App\Mcp\Tools\Leads;

use App\Http\Resources\Admin\LeadResource;
use App\Models\Lead;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Read the full details of one lead by its exact ID.')]
#[IsReadOnly]
class GetLead extends BaseLeadTool
{
    public function handle(Request $request): Response
    {
        if ($denied = $this->denyUnlessAllowed($request, 'mcp:leads.read')) {
            return $denied;
        }

        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $lead = Lead::query()->whereKey($data['id'])->first();
        if (! $lead) {
            return Response::error('Lead not found.');
        }

        return Response::json(['data' => (new LeadResource($lead))->resolve()]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Exact lead ID.')->min(1)->required(),
        ];
    }
}
