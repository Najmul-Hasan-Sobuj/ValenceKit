<?php

namespace App\Http\Requests\Admin\Lead;

use App\Services\LeadService;
use Illuminate\Foundation\Http\FormRequest;

class StoreLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->can('leads.create') ?? false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return LeadService::contactRules();
    }
}
