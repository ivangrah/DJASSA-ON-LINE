# Auth Service (`auth-subscription-service`)

> Microservice autonome (Phase 4). Base dédiée, `vendor/` propre, aucun appel direct à un autre domaine (API interne signée + événements Redis).

## Responsabilité

Identités, authentification Sanctum/Google OAuth, choix d'offre (gratuit/pro) et RBAC (particulier / vendeur_pro / admin).

## Base de données

Propriétaire exclusif : **`djassa_auth_db`**. Aucun accès SQL direct à une autre base (règle « Database-per-Service »).

## Endpoints

- `POST /api/v1/auth/register — inscription (crée toujours un particulier sans plan)`
- `POST /api/v1/auth/google — connexion Google OAuth`
- `POST /api/v1/auth/login — délivrance du token Sanctum`
- `POST /api/v1/auth/select-plan — CHOIX INITIAL UNIQUEMENT (gratuit | pro)`
- `GET  /api/v1/auth/me — profil + rôle + plan + has_active_pro_plan`
- `GET  /internal/jwt/validate — validation interne pour le gateway (auth_request)`

## Missions livreur (V1.3)

- **3 missions actives maximum par livreur** (`proposee`, `acceptee`, `en_cours`) à l'attribution admin : au-delà, `409`. Une mission `echec` n'est pas comptée (elle attend reprise ou annulation) ; les missions terminales (`livree`, `refusee`, `annulee`) libèrent la place.
- **Refus d'une mission** : `POST /api/v1/livreur/missions/{id}/refuse` avec `motif` optionnel (≤ 500 caractères) : `proposee → refusee`. La mission refusée reste consultable (historique) et n'a aucune transition sortante : l'admin réattribue via `POST /api/v1/admin/livreur/missions`, qui crée une nouvelle mission `proposee` pour la même transaction (index UNIQUE partiel hors `refusee`/`annulee`).
- **3 tentatives de livraison maximum** par mission (démarrage = 1ʳᵉ tentative, chaque reprise `echec → en_cours` incrémente). La 4ᵉ reprise est refusée (`409`) et la mission est **annulée** avec le motif « Nombre maximal de tentatives de livraison atteint (3) ».
- Aucune donnée escrow (PIN, montant, coordonnées) ne transite par la mission.

## Événements

Publiés :
- `user.registered`
- `plan.chosen`
- `plan.expired`
- `user.role_changed`

Consommés :
- `payment.succeeded (pour activer le plan Pro après paiement vérifié)`

## Contrat d'API

Réponse /me : { id (UUID), role, plan_abonnement, abonnement_actif_jusqu_au, has_active_pro_plan }. Les rôles sont exactement particulier | vendeur_pro | admin ; les formules gratuit | pro.

## Sécurité

Le endpoint select-plan ne doit JAMAIS accorder d'entitlement Pro : il enregistre une intention et renvoie redirect_to vers escrow-payment-service. L'activation réelle se fait uniquement sur payment.succeeded vérifié. Voir AUDIT_APPLICATION.md finding B1.

## Tests Feature attendus

- [ ] Un utilisateur gratuit ne peut pas obtenir vendeur_pro sans paiement
- [ ] select-plan est refusé si le plan est déjà choisi (422)
- [ ] admin ne peut pas être rétrogradé
- [ ] Google id_token vérifié (audience + expiry, jamais en query string)
