# escrow-payment-service

Microservice autonome du domaine **séquestre & paiement** (Phase 2 — Strangler Fig).

## Propriété exclusive

- Base : **`djassa_escrow_db`** (`transactions`, `webhooks_logs`).
- Aucun modèle Eloquent cross-domaine : `User`, `Article`, `OffreTroc`, `Message`, `Abonnement` ne sont **jamais** accédés directement.
- Les effets cross-domaines passent par `InternalApiClient` (HTTP signé `X-Djassa-Signature`) et `RedisStreamPublisher` (Redis Streams `payment.*`, `escrow.released`).
- Le code PIN 4 chiffres est généré, haché (bcrypt) et vérifié **uniquement ici** ; il n'est jamais publié ni sérialisé (`pin_visible: false`).

## Endpoints

| Chemin | Rôle |
|---|---|
| `POST /api/v1/escrow/checkout` | Initier un paiement |
| `GET /api/v1/escrow/transactions` | Liste |
| `GET /api/v1/escrow/transactions/{id}` | Détail |
| `POST /api/v1/escrow/transactions/{id}/verify-pin` | Libération des fonds |
| `GET /api/v1/escrow/transactions/{id}/receipt` | Reçu PDF |
| `POST /api/v1/escrow/webhooks/geniuspay` | Webhook HMAC + idempotence |
| `/internal/escrow/*` | Appels internes signés (Docker privé) |

Les anciens chemins `/payments/geniuspay/init` et `/transactions/*` restent des **alias de transition**.

## Réconciliation (Lot 6)

```bash
php artisan escrow:reconcilier              # lecture seule (dry-run par défaut)
php artisan escrow:reconcilier --corriger   # corrections sûres uniquement
php artisan escrow:reconcilier --jours=7    # fenêtre des transactions non terminales
```

Compare l'état local (transactions non terminales récentes, remboursements et reversements en attente) avec GeniusPay, écrit un rapport dans la table `reconciliations` (une ligne par élément, regroupée par `run_id`) et alerte en `log.error` structuré sur chaque divergence. Les lignes concordantes, en attente ou non vérifiables sont également tracées ; aucun PIN ni secret n'est jamais journalisé.

- Par défaut, **lecture seule** : seul le rapport est écrit, aucun état métier n'est modifié.
- `--corriger` n'applique que des alignements **sûrs**, sans mouvement d'argent :
  - paiement confirmé chez GeniusPay mais webhook manqué : `initiated → held` (PIN régénéré et envoyé à l'acheteur, jamais journalisé) ;
  - paiement échoué chez GeniusPay : `initiated → failed` ;
  - remboursement ou reversement définitivement réussi/échoué chez GeniusPay : statut local aligné (même règle de comptage que le webhook).
- Une divergence où l'argent a bougé chez GeniusPay (par exemple séquestre libéré alors que la transaction est encore `held`) n'est **jamais** corrigée automatiquement : elle est signalée en gravité `critique` avec l'action `verification_manuelle`.
- La consultation distante exige un gabarit d'URL par type (`GENIUSPAY_CONSULTATION_PAIEMENT`, `..._REMBOURSEMENT`, `..._REVERSEMENT`, contenant `{reference}`). Sans chemin configuré, l'élément est classé « non vérifiable » plutôt que de deviner un endpoint (TODO : renseigner dès que la documentation Marchand les confirme).
- La commande est idempotente : un second passage après correction ne rejoue rien.

Cron proposé (documentation uniquement — aucune infrastructure de production n'est modifiée par ce dépôt) :

```cron
# Lecture seule toutes les 15 minutes
*/15 * * * * cd /repo/services/escrow-payment-service && php artisan escrow:reconcilier >> storage/logs/reconciliation.log 2>&1
# Corrections sûres toutes les heures
0 * * * * cd /repo/services/escrow-payment-service && php artisan escrow:reconcilier --corriger >> storage/logs/reconciliation.log 2>&1
# Purge facultative du rapport au-delà de 90 jours (via votre accès base habituel)
# DELETE FROM reconciliations WHERE executee_le < now() - interval '90 days';
```

## Délais et litiges (Lot 9)

```bash
php artisan escrow:delais                  # lecture seule (dry-run par défaut)
php artisan escrow:delais --appliquer      # passe en litige les transactions échues
php artisan escrow:delais --litige=24 --appliquer
php artisan escrow:delais --remise=12 --confirmation=12 --litige=36 --appliquer
php artisan escrow:delais --limite=200 --appliquer
```

Une transaction `held` trop ancienne passe en **`disputed`**, jamais en `released` : aucune libération d'argent sans preuve de remise ni arbitrage.

| Règle | Motif | Défaut |
|---|---|---|
| Remise requise mais non confirmée | `remise_non_confirmee` | `ESCROW_DELAI_REMISE_HEURES=24` |
| Remise confirmée sans PIN saisi | `pin_non_saisi` | `ESCROW_DELAI_CONFIRMATION_HEURES=24` |
| Ni remise ni PIN | `delai_depasse` | `ESCROW_DELAI_LITIGE_HEURES=48` |

- Le PIN n'est jamais lu, journalisé ni modifié ; aucune transaction n'est libérée par cette commande.
- Les deux parties sont notifiées (Brevo) ; une notification impossible est journalisée sans annuler le litige.
- Idempotent : une transaction déjà `disputed` n'est plus examinée. `--limite` borne chaque passage (500 par défaut).
- `disputed_at` et `motif_litige` sont enregistrés pour l'arbitrage ; l'événement `escrow.disputed` est publié.

Cron proposé (documentation uniquement) :

```cron
# Passage horaire en litige des séquestres échus (la planification Laravel est déjà déclarée dans bootstrap/app.php)
0 * * * * cd /repo/services/escrow-payment-service && php artisan schedule:run >> storage/logs/schedule.log 2>&1
```

## Consultation admin

`GET /api/v1/escrow/transactions` et `GET /api/v1/escrow/transactions/{id}` : l'administration (`X-User-Role: admin`) voit toutes les transactions et peut filtrer (`escrow_status`, `acheteur_id`, `vendeur_id`, `per_page`), une partie ne voit que les siennes. Une dépendance indisponible renvoie **503** JSON, jamais 500.

## Développement

Le service possède son propre `vendor/` et son `composer.lock` (`composer install`). Aucune dépendance au monolithe.

```bash
php artisan migrate --force
php artisan test
```

Variables d'environnement : voir `.env.example`. En production, le boot échoue si une clé GeniusPay ou `DJASSA_INTERNAL_SIGNING_KEY` manque (B5).
