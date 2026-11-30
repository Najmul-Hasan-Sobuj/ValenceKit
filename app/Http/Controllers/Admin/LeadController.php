<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Lead\BulkDeleteLeadRequest;
use App\Http\Requests\Admin\Lead\StoreLeadRequest;
use App\Http\Requests\Admin\Lead\UpdateLeadRequest;
use App\Http\Resources\Admin\LeadResource;
use App\Models\Admin;
use App\Models\Lead;
use App\Services\ExportService;
use App\Services\LeadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function index(Request $request): Response
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->can('leads.view'), 403);
        $search = $request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? '';

        return Inertia::render('admin/leads/Index', [
            'leads' => LeadResource::collection(Lead::query()
                ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
                ->latest('id')->paginate(15)->withQueryString()),
            'filters' => ['search' => $search],
            'assignees' => $admin->can('leads.manage') ? Admin::permission('leads.view')->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'webhookUrl' => route('api.leads.webhook'),
            'tokens' => $admin->can('leads.import') ? $admin->tokens()->where('revoked', false)
                ->where('expires_at', '>', now())->get()->filter(fn ($token) => $token->scopes === ['leads:import'])
                ->map(fn ($token) => $token->only(['id', 'name', 'expires_at']))->values() : [],
        ]);
    }

    public function store(StoreLeadRequest $request, LeadService $leads): RedirectResponse
    {
        $leads->create($request->validated(), $request->user('admin'));

        return back()->with('success', 'Lead created.');
    }

    public function bulkDestroy(BulkDeleteLeadRequest $request, LeadService $leads): RedirectResponse
    {
        DB::transaction(function () use ($request, $leads): void {
            $records = Lead::query()->whereIn('id', $request->validated('ids'))->orderBy('id')->lockForUpdate()->get();
            abort_unless($records->count() === count($request->validated('ids')), 422, 'Some selected leads no longer exist. Refresh and try again.');
            foreach ($records as $lead) {
                $leads->delete($lead, $request->user('admin'));
            }
        });

        return back()->with('success', 'Selected leads deleted.');
    }

    public function export(Request $request, ExportService $export): StreamedResponse
    {
        abort_unless($request->user('admin')->can('leads.export'), 403);

        return $export->exportCsv(Lead::query()->orderBy('id'), 'leads.csv', $export->leadColumns());
    }

    public function destroy(Request $request, Lead $lead, LeadService $leads): RedirectResponse
    {
        abort_unless($request->user('admin')->can('leads.delete'), 403);
        $leads->delete($lead, $request->user('admin'));

        return back()->with('success', 'Lead deleted.');
    }

    public function update(UpdateLeadRequest $request, Lead $lead, LeadService $leads): RedirectResponse
    {
        $data = $request->validated();
        $leads->update($lead, $data, $request->user('admin'));

        return back()->with('success', 'Lead updated.');
    }
}
