<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeadService
{
    public function __construct(private AuditLogService $audit, private WorkflowNotifier $notifier) {}

    /** @return array<string, array<mixed>> */
    public static function contactRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:254'],
            'address' => ['nullable', 'string', 'max:1000'],
            'website' => ['nullable', 'url:http,https', 'max:2048'],
            'maps_url' => ['nullable', 'url:http,https', 'max:2048'],
            'category' => ['nullable', 'string', 'max:255'],
            'rating' => ['nullable', 'numeric', 'between:0,5'],
            'review_count' => ['nullable', 'integer', 'between:0,2147483647'],
            'query' => ['nullable', 'string', 'max:255'],
            'details' => ['nullable', 'array:description,hours,images,socials,latitude,longitude'],
            'details.description' => ['nullable', 'string', 'max:5000'],
            'details.hours' => ['sometimes', 'array', 'max:14'],
            'details.hours.*' => ['string', 'max:500'],
            'details.images' => ['sometimes', 'array', 'max:10'],
            'details.images.*' => ['url:http,https', 'max:2048'],
            'details.socials' => ['sometimes', 'array:facebook,instagram,linkedin,twitter,youtube,tiktok'],
            'details.socials.*' => ['url:http,https', 'max:2048'],
            'details.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'details.longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /** @return array<string, array<mixed>> */
    public static function workflowRules(): array
    {
        return [
            'assigned_to' => ['nullable', 'integer', Rule::exists('admins', 'id')->where('is_active', true)],
            'stage' => ['sometimes', Rule::in(['new', 'contacted', 'qualified', 'won', 'lost'])],
            'next_follow_up_at' => ['nullable', 'date'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, Admin $actor): Lead
    {
        return DB::transaction(function () use ($data, $actor): Lead {
            $requestId = strtolower($data['request_id'] ?? (string) Str::uuid());
            unset($data['request_id']);
            $sourceId = $actor->getKey().':'.$requestId;
            $legacy = Lead::query()->where('source', 'manual')->where('source_id', $requestId)->first();
            if ($legacy && AuditLog::query()->where([
                'action' => 'lead.created', 'actor_type' => $actor->getMorphClass(), 'actor_id' => $actor->getKey(),
                'subject_type' => $legacy->getMorphClass(), 'subject_id' => $legacy->getKey(),
            ])->exists()) {
                $sourceId = $requestId;
            }
            $lead = Lead::firstOrCreate(['source' => 'manual', 'source_id' => $sourceId], $data);
            if (! $lead->wasRecentlyCreated) {
                $original = AuditLog::query()->where([
                    'action' => 'lead.created', 'actor_type' => $actor->getMorphClass(), 'actor_id' => $actor->getKey(),
                    'subject_type' => $lead->getMorphClass(), 'subject_id' => $lead->getKey(),
                ])->oldest('id')->first()?->after_values;
                $snapshot = (new Lead)->forceFill($this->normalizeKeys($original ?? []))->syncOriginal();
                if ($original === null || $snapshot->fill($this->normalizeKeys($data))->isDirty()) {
                    throw ValidationException::withMessages(['request_id' => 'This request ID has already been used with different lead data.']);
                }
            }
            if ($lead->wasRecentlyCreated) {
                $this->audit->created('lead.created', $lead, actor: $actor);
            }

            return $lead;
        });
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed>
     */
    private function normalizeKeys(array $values): array
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = $this->normalizeKeys($value);
            }
        }
        if (! array_is_list($values)) {
            ksort($values);
        }

        return $values;
    }

    /** @param array<string, mixed> $data */
    public function update(Lead $lead, array $data, Admin $actor): Lead
    {
        return DB::transaction(function () use ($lead, $data, $actor): Lead {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $assigneeId = array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $lead->assigned_to;
            $assignee = $assigneeId ? Admin::query()->whereKey($assigneeId)->first() : null;
            if (array_key_exists('assigned_to', $data) && $assigneeId && (! $assignee || ! $assignee->is_active || ! $assignee->can('leads.view'))) {
                throw ValidationException::withMessages(['assigned_to' => 'Choose an active account with leads access.']);
            }
            $before = $lead->auditLogValues();
            $previousOwner = $lead->assigned_to;
            if (in_array($data['stage'] ?? $lead->stage, ['won', 'lost'], true)) {
                $data['next_follow_up_at'] = null;
            }
            $lead->fill($data);
            if ($lead->isDirty(['next_follow_up_at', 'assigned_to', 'stage'])) {
                $lead->follow_up_notified_at = null;
            }
            $lead->save();
            $this->audit->updated('lead.updated', $lead, $before, actor: $actor);
            if ($assignee && $previousOwner !== $assignee->id) {
                $this->notifier->account($assignee, 'leads.view', 'Lead assigned', $lead->name.' was assigned to you.', 'admin.leads.index', ['search' => $lead->name]);
            }

            return $lead;
        });
    }

    public function delete(Lead $lead, Admin $actor): void
    {
        DB::transaction(function () use ($lead, $actor): void {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $before = $lead->auditLogValues();
            $lead->delete();
            $this->audit->deleted('lead.deleted', $lead, $before, actor: $actor);
        });
    }
}
