# Investigation — frais GeniusPay (lecture seule, 25/11/2026)

## Parcours financier complet (valeurs exactes)

| Étape | Fichier | Méthode/ligne | Montant manipulé | Calcul / origine |
|---|---|---|---|---|
| 1. Initiation | `app/Http/Controllers/PaymentController.php` | `init()` L73 | `$montant` (= prix article ou montant soulte) | `$article['prix_actuel']` / `$offre['montant_contre_offre_fcfa']` |
| 2. Frais estimés | `app/Services/GeniusPayService.php` | `fraisEscrow()` L39-43 | `round($montant * config('services.geniuspay.frais_escrow_pct', 3) / 100, 2)` | config `services.php:9` : `'frais_escrow_pct' => (float) env('GENIUSPAY_FRAIS_ESCROW_PCT', 3)` |
| 3. Enregistrement | `app/Http/Controllers/PaymentController.php` | `Transaction::create()` L73-80 | `montant` + `frais_escrow` (stockés séparément) | `frais_escrow` figé à la création |
| 4. Réponse acheteur | `app/Http/Controllers/PaymentController.php` | `response()->json()` L88-95 | `'montant' => (string) $montant` | **sans frais** |
| 5. Payload GeniusPay | `app/Services/GeniusPayService.php` | `initiate()` L55 | `'amount' => (int) round($montant)` | montant brut, frais non inclus |
| 6. Webhook succès | `app/Http/Controllers/WebhookController.php` | `process()` | pas de lecture de frais (payload non consommé pour frais) | frais figés à la création |
| 7. Marquer held | `app/Services/EscrowService.php` | `marquerHeld()` | crée PIN, setArticle reserved, publish escrow.held | pas de mouvement de frais |
| 8. Libération | `app/Services/EscrowService.php` | `verifierPin()` | `releaseFunds(GeniusPay)` puis `creditWallet(vendeur, (float) $tx->montant)` | vendeur crédité du montant complet (pas montant - frais) |
| 9. Frais en base | `app/Models/Transaction.php` | L15 `frais_escrow` nullable decimal:2 | stocké mais jamais déduit | aucune déduction réelle |

## Exemple chiffré — produit 20 000 FCFA

- `montant` = 20 000 FCFA
- `fraisEscrow(20000)` = `round(20000 * 3 / 100, 2)` = **600 FCFA**
- `Transaction::create` : montant=20000, frais_escrow=600, escrow_status=initiated
- Réponse acheteur : `montant` = "20000" (sans frais)
- Payload GeniusPay : `amount` = 20000 (sans frais)
- Webhook : succès → held, PIN créé
- Vendeur crédité : 20 000 FCFA (montant complet, pas 19 400)
- **Frais encaissés auprès de l'acheteur : 0 FCFA** (jamais prélevés)
- **Risque : Djassa supporte indirectement les 600 FCFA** (jamais déduits ni facturés)

## Conclusion

**B — La règle « acheteur payeur unique » est documentée (SPEC §10) mais le code ne l'applique pas complètement.**

Le frais est calculé et stocké (`frais_escrow`) mais :
- jamais envoyé dans le payload GeniusPay (montant brut envoyé),
- jamais affiché à l'acheteur,
- jamais déduit du crédit vendeur (`creditWallet(vendeur, montant)` au lieu de `montant - frais`),
- jamais réellement encaissé.

Le taux 3 % par défaut (`GENIUSPAY_FRAIS_ESCROW_PCT=3`) correspond au tarif GeniusPay réellement appliqué (à confirmer selon contrat) ; il n'est pas aligné avec la spec v2 (50/50 acheteur/vendeur + OPT-OUT vendeur) qui n'est pas implémentée.

## Fichiers concernés par une future correction (lecture seule, pas d'implémentation ici)

- `app/Services/GeniusPayService.php` (`fraisEscrow`, `initiate`)
- `app/Http/Controllers/PaymentController.php` (`init`, L73)
- `app/Http/Controllers/InternalController.php` (`abonnement`, frais_escrow => 0)
- `app/Models/Transaction.php` (L15, cast decimal:2)
- `app/Http/Controllers/WebhookController.php` (`process`)
- `app/Services/EscrowService.php` (`verifierPin` → `creditWallet`)

## Décisions économiques encore nécessaires (marquées [À DÉCIDER] dans la SPEC)

- Délais, max tentatives de livraison, max missions par livreur.
- Qui paie les frais d'échec (acheteur absent → recommandation : acheteur supporte la livraison, livreur payé `L` prélevé sur `N`).
- Répartition frais GeniusPay/Mobile Money (tarif réel vs 3 %).
- Litiges partiels.
- Base de calcul des frais (montant encaissé vs montant brut), frais fixes éventuels, arrondi.
- OPT-OUT vendeur : à implémenter dans un chantier ultérieur.

## Verdict

**B — Non conforme.** Attendre autorisation avant toute correction.

@205@<|end|><|start|>user<|message|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée, étape 8 corrections prévues. ÉCO v2 investigation (lecture seule) — résultats factuels :
- GeniusPayService::fraisEscrow (L39-43) : calcule frais Djassa (séquestre) = round(montant * config('services.geniuspay.frais_escrow_pct', 3) / 100, 2). config/services.php:9 : 'frais_escrow_pct' => (float) env('GENIUSPAY_FRAIS_ESCROW_PCT', 3).
- PaymentController::init (L73) : Transaction::create([montant, frais_escrow => $this->geniusPay->fraisEscrow($montant), escrow_status => INITIATED, idempotency_key]) — frais estimé localement, montant envoyé à GeniusPay = montant (pas frais inclus).
- InternalController : abonnement Pro — frais_escrow => 0 (mock).
- WebhookController::process : succès → EscrowService::marquerHeld → crée PIN, setArticle reserved, publish escrow.held ; échec → marquerEchec. AUCUNE lecture de frais depuis le webhook (payload pas consommé pour frais). Les frais sont figés à la création.
- EscrowService::verifierPin : releaseFunds(GeniusPay) puis creditWallet(vendeur, montant) — le vendeur est crédité du montant complet (pas montant - frais). Les frais restent dans la transaction en base (frais_escrow) mais ne sont pas déduits du crédit vendeur.
- Transaction model L15 : frais_escrow nullable decimal:2, cast decimal:2.
- Risque double déduction : actuellement aucune déduction réelle (frais_escrow juste stocké). À implémenter.
- Conformité spé éco v2 (50/50 + OPT-OUT vendeur) : non conforme actuellement (pas de logique de partage). Mission A/B à clarifier.
- Fichiers concernés future modif : app/Services/GeniusPayService.php (fraisEscrow), app/Http/Controllers/PaymentController.php (init), app/Http/Controllers/InternalController.php (abonnement), app/Models/Transaction.php, app/Http/Controllers/WebhookController.php, app/Services/EscrowService.php (release + creditWallet).

NEW TASK (user): préparer une conception technique pour l'intégration du partage des frais GeniusPay (lecture seule, pas d'implémentation). 4 étapes : 1) vérifier règle économique de référence (SPEC-SEQUESTRE-PIN.md §10 + sections liées + toute spec plus récente) ; 2) examiner architecture financière actuelle ; 3) proposer conception (fichiers, responsabilités, champs, moments calcul, répartition, OPT-OUT, remboursements, risques, tests) ; 4) vérifier contraintes financières (frais estimés vs réels, rapprochement/réconciliation si webhook ne donne pas les frais). Restrictions : lecture seule, aucune modif/migration/test/commit/push, pas de changement logique financière, pas d'implémentation. Terminer par plan technique + décisions économiques encore nécessaires. Attendre autorisation.

User also previously stated ( SPEC-SEQUESTRE-PIN.md v0.1, 14 sections): livraison = acheteur saisit PIN dans sa propre app ; main propre = acheteur dicte, seul vendeur saisit ; livreur ne valide jamais (403). PIN montré qu'à l'acheteur après blocage, lié à transaction dans hachage. 5 erreurs → litige (pas blocage). Aucune libération automatique sans preuve de remise. Troc = double confirmation. 12 critères d'acceptation. Values [À DÉCIDER] : délais, max tentatives livraison, qui paie frais échec, répartition frais GeniusPay/Mobile Money, litiges partiels, max missions par livreur. Plus : fees v2 50/50 acheteur/vendeur + OPT-OUT vendeur (user added). Conception à préparer. Audit secrets : .env ignoré, PIN_PEPPER local 64 hex, .env.example tracké avec GENIUSPAY_API_SECRET vide, git log -p -S shows only empty value commit. Étape 8 corrections autorisées (pepper fix, .env.example PIN_PEPPER, retirement .env git, scripts/gen-env.sh, contrôle démarrage DJASSA_INTERNAL_SIGNING_KEY + GENIUSPAY_WEBHOOK_SECRET ≥32, index UNIQUE partiel, env_file Docker, correction E1 .env l.9=DB_DATABASE) — à exécuter. FIN : phase 8 clôturable non-bloquant, attente feu vert phase 9.

FIND SPEC-SEQUESTRE-PIN.md : find /home/aizen -name 'SPEC-SEQUESTRE*' returned no results (file doesn't exist in repo). User said it's in /home/aizen/Téléchargements/SPEC-SEQUESTRE-PIN.md and .env.


@b46@