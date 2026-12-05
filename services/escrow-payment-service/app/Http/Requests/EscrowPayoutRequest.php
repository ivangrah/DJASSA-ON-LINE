<?php

namespace App\Http\Requests;

use App\Rules\MobileMoneyIvoirien;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation stricte d'un reversement Mobile Money (admin ou appel interne signé).
 * Le montant n'est jamais fourni par l'appelant : il est calculé depuis la
 * répartition effective de la transaction, jamais depuis le corps de la requête.
 */
class EscrowPayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Le gateway valide le JWT et injecte X-User-Role : jamais fourni par le client.
        return (string) $this->header('X-User-Role') === 'admin';
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing(['idempotency_key' => (string) $this->header('Idempotency-Key', '')]);
    }

    public function rules(): array
    {
        return [
            'beneficiaires' => ['required', 'array', 'min:1'],
            'beneficiaires.*.role' => ['required', Rule::in(['vendeur', 'livreur']), 'distinct'],
            'beneficiaires.*.operateur' => ['required', Rule::in(['wave', 'orange', 'mtn', 'moov'])],
            'beneficiaires.*.numero' => ['required', 'string', new MobileMoneyIvoirien()],
            'beneficiaires.*.titulaire' => ['nullable', 'string', 'max:120'],
            'acteur_id' => ['nullable', 'uuid'],
            'idempotency_key' => ['required', 'string', 'max:191'],
        ];
    }
}
