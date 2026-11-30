<?php

namespace App\Http\Requests\Admin\Lead;

use Illuminate\Foundation\Http\FormRequest;

class BulkDeleteLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin')?->can('leads.delete') ?? false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct', 'exists:leads,id'],
        ];
    }
}
