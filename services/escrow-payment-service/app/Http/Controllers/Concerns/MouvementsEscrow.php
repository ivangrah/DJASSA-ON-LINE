<?php

namespace App\Http\Controllers\Concerns;

/**
 * Réponses communes aux mouvements d'argent du séquestre, partagées entre
 * l'administration (rôle admin) et les appels internes signés.
 */
trait MouvementsEscrow
{
    /** @param array<int, array{role: string, operateur: string, numero: string, titulaire?: ?string}> $beneficiaires */
    private function recipients(array $beneficiaires): array
    {
        $recipients = [];
        foreach ($beneficiaires as $b) {
            $recipients[$b['role']] = [
                'operateur' => $b['operateur'],
                'numero' => $b['numero'],
                'titulaire' => $b['titulaire'] ?? null,
            ];
        }

        return $recipients;
    }

    private function statutHttp(string $statut): int
    {
        return match ($statut) {
            'reussi' => 200,
            // Mouvement en cours ou d'état incertain : jamais présenté comme un échec définitif.
            'demande', 'inconnu' => 503,
            default => 422,
        };
    }
}
