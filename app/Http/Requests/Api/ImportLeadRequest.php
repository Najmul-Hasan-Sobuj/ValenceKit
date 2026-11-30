<?php

namespace App\Http\Requests\Api;

use App\Models\Admin;
use App\Services\LeadService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Laravel\Passport\AccessToken;

class ImportLeadRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $actor = $this->user('leads');
        $token = $actor instanceof Admin ? $actor->currentAccessToken() : null;

        return $actor instanceof Admin && $actor->is_active && ! $actor->must_change_password
            && $actor->can('leads.import') && $token instanceof AccessToken
            && $token->can('leads:import') && $token->expires_at?->isFuture();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', 'in:google_maps'],
            'source_id' => ['required', 'string', 'max:255'],
            ...LeadService::contactRules(),
        ];
    }
}
