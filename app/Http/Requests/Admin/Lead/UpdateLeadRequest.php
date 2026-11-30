<?php

namespace App\Http\Requests\Admin\Lead;

use App\Services\LeadService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->can('leads.manage') ?? false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $rules = LeadService::contactRules();
        $rules['name'] = ['required_without:stage', 'string', 'max:255'];

        return [...$rules, ...LeadService::workflowRules()];
    }
}
