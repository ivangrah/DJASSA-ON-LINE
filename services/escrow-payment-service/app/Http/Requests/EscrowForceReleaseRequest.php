<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation stricte d'une libération forcée par arbitrage admin
 * (disputed → released). Le motif et la clé d'idempotence sont obligatoires.
 *
 * Idempotence par état + clés wallet déterministes (escrow-release:{tx}:{role}) ;
 * la clé client est exigée mais NON persistée ni détectée en réemploi
 * cross-transaction — réserve d'audit tracée, stockage dédié en lot pré-prod
 * séparé. Un rejeu sur transaction déjà libérée répond 200 idempotent sans
 * second appel GeniusPay.
 */
class EscrowForceReleaseRequest extends FormRequest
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
            'motif' => ['required', 'string', 'min:3', 'max:255'],
            'acteur_id' => ['nullable', 'uuid'],
            'idempotency_key' => ['required', 'string', 'max:191'],
        ];
    }
}
