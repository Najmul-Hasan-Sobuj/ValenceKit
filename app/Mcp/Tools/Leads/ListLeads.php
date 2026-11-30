<?php

namespace App\Mcp\Tools\Leads;

use App\Models\Lead;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Search leads by name, email, phone or category. Returns a paginated list; use GetLead for full details.')]
#[IsReadOnly]
class ListLeads extends BaseLeadTool
{
    public function handle(Request $request): Response
    {
        if ($denied = $this->denyUnlessAllowed($request, 'mcp:leads.read')) {
            return $denied;
        }

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'stage' => ['nullable', 'in:new,contacted,qualified,won,lost'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $search = $data['search'] ?? '';
        $leads = Lead::query()
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('category', 'like', '%'.$search.'%');
            }))
            ->when(isset($data['stage']), fn ($query) => $query->where('stage', $data['stage']))
            ->latest('id')->paginate($data['per_page'] ?? 15, ['id', 'name', 'phone', 'email', 'category', 'source', 'stage', 'assigned_to', 'next_follow_up_at'], 'page', $data['page'] ?? 1);

        return Response::json(['data' => $leads->items(), 'current_page' => $leads->currentPage(), 'last_page' => $leads->lastPage(), 'total' => $leads->total()]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Search name, email, phone or category.')->max(255),
            'stage' => $schema->string()->enum(['new', 'contacted', 'qualified', 'won', 'lost']),
            'page' => $schema->integer()->min(1),
            'per_page' => $schema->integer()->min(1)->max(50),
        ];
    }
}
