<?php

namespace App\Services;

/**
 * Tarification Djassa : frais GeniusPay (payés par l'acheteur) et commission
 * plateforme. Tous les montants sont en FCFA entiers, jamais en flottant.
 *
 * Notations (SPEC-SEQUESTRE-PIN §10) :
 *  - N : montant bloqué en séquestre ;
 *  - F : frais GeniusPay, à la charge de l'acheteur ;
 *  - T : total payé par l'acheteur, T = N + F ;
 *  - C : commission plateforme.
 */
class FraisService
{
    /**
     * Calcule les frais pour un montant bloqué N.
     *
     * Hypothèse : la passerelle prélève son pourcentage et le fixe sur le
     * montant encaissé T (et non sur N). On majore donc T pour garantir que
     * le net reçu après frais soit au moins N :
     *   F = taux × T + fixe   et   T = N + F
     *   => T = ceil((N + fixe) / (1 − taux)).
     *
     * @return array{frais_geniuspay: int, frais_operateur: int, operateur: ?string, taux_operateur: float, montant_total: int, montant_bloque: int}
     */
    public function calculer(int $montantBloque, ?string $operateur = null): array
    {
        $operateur = $operateur !== null && trim($operateur) !== '' ? strtolower(trim($operateur)) : null;
        $tauxOperateur = $this->tauxOperateur($operateur);
        $taux = ((float) config('services.frais.geniuspay_pct', 1) + $tauxOperateur) / 100;
        $fixe = max(0.0, (float) config('services.frais.geniuspay_fixe', 100));

        // Garde-fou : un taux cumulé proche ou supérieur à 100 % rendrait la majoration absurde.
        $taux = min(max(0.0, $taux), 0.99);

        $montantTotal = (int) ceil(($montantBloque + $fixe) / (1 - $taux));
        $fraisTotal = $montantTotal - $montantBloque;

        // Détail affichable : part opérateur arrondie, le reste est la part GeniusPay.
        $fraisOperateur = (int) round($montantTotal * $tauxOperateur / 100);

        return [
            'frais_geniuspay' => $fraisTotal - $fraisOperateur,
            'frais_operateur' => $fraisOperateur,
            'operateur' => $operateur,
            'taux_operateur' => $tauxOperateur,
            'montant_total' => $montantTotal,
            'montant_bloque' => $montantBloque,
        ];
    }

    /** Taux opérateur en pourcentage (0 si l'opérateur est inconnu ou absent). */
    public function tauxOperateur(?string $operateur): float
    {
        if ($operateur === null || $operateur === '') {
            return 0.0;
        }

        return (float) config('services.frais.operateurs.'.$operateur, 0);
    }

    /**
     * Commission plateforme : 0 pour un particulier, 5 % du prix (minimum
     * 100 FCFA) pour un vendeur Pro. Jamais plus que le prix de la vente.
     */
    public function commission(int $prix, bool $vendeurPro): int
    {
        if (! $vendeurPro || $prix <= 0) {
            return 0;
        }

        $pct = (float) config('services.frais.commission_pro_pct', 5);
        $minimum = (float) config('services.frais.commission_pro_min', 100);

        return (int) min($prix, max($minimum, round($prix * $pct / 100)));
    }

    /**
     * Répartition du montant de livraison L (FCFA entiers) : intégralement à
     * la charge de l'acheteur (La), rien au vendeur (Lv = 0). La part du
     * livreur est recalculée à la libération depuis La + Lv — elle n'est
     * figée ici que pour les anciennes lignes.
     *
     * @return array{acheteur: int, vendeur: int}
     */
    public function repartitionLivraison(int $montantLivraison): array
    {
        $montant = max(0, $montantLivraison);

        return ['acheteur' => $montant, 'vendeur' => 0];
    }

    /**
     * Invariant des fonds bloqués à la libération :
     * N = versé vendeur + versé livreur + commission + remboursé.
     */
    public function invariantRespecte(int $montantBloque, int $verseVendeur, int $verseLivreur, int $commission, int $rembourse): bool
    {
        return $montantBloque === $verseVendeur + $verseLivreur + $commission + $rembourse;
    }
}
