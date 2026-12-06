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

        if (is_string($this->input('commune_destination'))) {
            $this->merge(['commune_destination' => trim($this->input('commune_destination'))]);
        }
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['achat', 'troc_mixte'])],
            'article_id' => ['required_if:type,achat', 'nullable', 'uuid'],
            'offre_troc_id' => ['required_if:type,troc_mixte', 'nullable', 'uuid'],
            'operateur' => ['nullable', 'string', Rule::in(array_keys((array) config('services.frais.operateurs', [])))],
            'livraison_fcfa' => ['sometimes', 'integer', 'min:0'],
            'livreur_id' => ['sometimes', 'nullable', 'uuid'],
            // Lot 2 : plateforme (défaut) | livraison (COD direct vendeur).
            'mode_paiement' => ['sometimes', 'nullable', Rule::in(['plateforme', 'livraison'])],
            // Amendement Lot 2 : commune de destination pour le tarif livreur
            // forfaitaire publié (auth) ; absente = règle historique.
            'commune_destination' => [
                'nullable', 'string', 'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && trim($value) === '') {
                        $fail('La commune de destination ne peut pas être vide.');
                    }
                },
            ],
        ];
    }
}
