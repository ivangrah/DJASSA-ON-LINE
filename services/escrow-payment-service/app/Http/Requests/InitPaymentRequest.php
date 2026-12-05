<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InitPaymentRequest extends FormRequest
{
    public function authorize(): bool { return true; } // JWT validé en amont par le gateway

    /** Opérateur normalisé (wave, orange, mtn, moov, carte…) avant validation. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('operateur'))) {
            $this->merge(['operateur' => strtolower(trim($this->input('operateur')))]);
        }
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['achat', 'troc_mixte'])],
            'article_id' => ['required_if:type,achat', 'nullable', 'uuid'],
            'offre_troc_id' => ['required_if:type,troc_mixte', 'nullable', 'uuid'],
            'operateur' => ['nullable', 'string', Rule::in(array_keys((array) config('services.frais.operateurs', [])))],
        ];
    }
}
