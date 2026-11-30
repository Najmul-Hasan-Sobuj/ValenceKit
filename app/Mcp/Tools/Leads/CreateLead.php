<?php

namespace App\Mcp\Tools\Leads;

use App\Http\Resources\Admin\LeadResource;
use App\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Create a manual lead. Provide a stable UUID request_id when retrying to avoid creating duplicates. Source and source_id are managed by the server.')]
#[IsDestructive(false)]
class CreateLead extends BaseLeadTool
{
    public function handle(Request $request): Response
    {
        if ($denied = $this->denyUnlessAllowed($request, 'mcp:leads.create')) {
            return $denied;
        }

        $data = $request->validate([
            ...LeadService::contactRules(),
            'request_id' => ['sometimes', 'uuid'],
        ]);
        $lead = app(LeadService::class)->create($data, $this->actor($request));

        return Response::json(['data' => (new LeadResource($lead))->resolve(), 'created' => $lead->wasRecentlyCreated]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->contactSchema($schema),
            'name' => $schema->string()->max(255)->required(),
            'request_id' => $schema->string()->description('Optional stable UUID for duplicate-safe retries.'),
        ];
    }
}
