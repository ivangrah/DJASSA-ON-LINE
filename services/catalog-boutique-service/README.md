# Catalogue & Boutiques (`catalog-boutique-service`)

> Microservice autonome (Phase 4). Base dédiée, `vendor/` propre, aucun appel direct à un autre domaine (API interne signée + événements Redis).

## Responsabilité

Articles d'occasion (C2C) et neufs (B2C), boutiques Pro (/boutique/:slug), catégories et mur des souhaits.

## Base de données

Propriétaire exclusif : **`djassa_catalog_db`**. Aucun accès SQL direct à une autre base (règle « Database-per-Service »).

## Endpoints

Paths exacts du service (`routes/api.php`, préfixe public `/api/v1` servi par la gateway) :

Lecture publique :

- `GET    /api/v1/products — liste des articles`
- `GET    /api/v1/products/flash — variante flash de la liste`
- `GET    /api/v1/products/mine — articles de l'utilisateur connecté (X-User-Id)`
- `GET    /api/v1/products/{product} — détail article`
- `GET    /api/v1/boutiques — liste des boutiques`
- `GET    /api/v1/boutiques/{boutique:slug} — vitrine publique`
- `GET    /api/v1/souhaits — mur des souhaits`
- `GET    /api/v1/souhaits/mine — souhaits de l'utilisateur connecté`
- `GET    /api/v1/souhaits/{souhait} — détail d'un souhait`
- `GET    /api/v1/publicites — publicités actives (carrousel d'accueil)`

Écritures authentifiées (JWT validé par la gateway, `X-User-Id`/`X-User-Role` injectés) :

- `POST   /api/v1/products — création (neuf réservé à X-User-Role=vendeur_pro)`
- `PUT/DELETE /api/v1/products/{product} — mise à jour / suppression`
- `POST   /api/v1/boutiques — création réservée vendeur_pro`
- `PUT    /api/v1/boutiques/{boutique} — mise à jour de sa boutique`
- `GET    /api/v1/boutiques/me/dashboard — tableau de bord de sa boutique`
- `POST   /api/v1/souhaits — création d'un souhait`
- `DELETE /api/v1/souhaits/{souhait} — suppression d'un souhait`

Administration (middleware `admin.catalog`) :

- `GET/POST /api/v1/admin/catalog/boutiques — gestion des boutiques (admin)`
- `GET    /api/v1/admin/catalog/boutiques/finances — finances des boutiques`
- `GET/PUT/DELETE /api/v1/admin/catalog/boutiques/{id} — détail / mise à jour / suppression`
- `GET/POST /api/v1/admin/publicites — gestion des publicités (admin)`
- `GET/PUT/DELETE /api/v1/admin/publicites/{id} — détail / mise à jour / suppression`
- `POST   /api/v1/admin/publicites/{id}/toggle — activation/désactivation`

> Écart connu au 2026-12-05 : le JSON de déclaration gateway (`routes/api-gateway.routes.json`) ne couvre pas encore toutes les routes catalogue de base ci-dessus (il déclare notamment `mine`, `dashboard` et les publicités) ; les paths ci-dessus sont ceux réellement routés par le service.

## Événements

Publiés :
- `article.created`
- `article.updated`
- `boutique.verified`
- `souhait.created`

Consommés :
- `user.role_changed`
- `plan.expired (masquage des boutiques Pro)`

## Contrat d'API

Un article neuf exige boutique_id + X-User-Role=vendeur_pro. Les montants sont en FCFA (NUMERIC(12,2)). Les références vers auth-subscription-service sont des UUID logiques, jamais des FK inter-bases.

## Sécurité

Contrôle obligatoire de X-User-Role transmis par le gateway pour toute création d'article neuf ou de boutique (règle d'or n°2). Ne jamais faire confiance à un rôle envoyé par le client.

## Tests Feature attendus

- [ ] Création boutique refusée pour particulier
- [ ] Article neuf refusé sans boutique
- [ ] Slug unique
- [ ] Recherche FTS/TSVECTOR
