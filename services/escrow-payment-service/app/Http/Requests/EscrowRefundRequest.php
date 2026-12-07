<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation stricte d'un remboursement (admin ou appel interne signé).
 * L'Idempotency-Key est obligatoire : sans clé, un retry pourrait rembourser deux fois.
 */
class EscrowRefundRequest extends FormRequest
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
            'montant' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'motif' => ['required', 'string', 'max:255'],
            'imputabilite' => ['nullable', Rule::in(['vendeur', 'acheteur'])],
            'acteur_id' => ['nullable', 'uuid'],
            'idempotency_key' => ['required', 'string', 'max:191'],
        ];
    }
}
