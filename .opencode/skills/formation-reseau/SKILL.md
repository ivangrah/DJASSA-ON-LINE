---
name: formation-reseau
description: Checklist préventive gateway nginx Djassa (auth_request JWT, X-User-Id/Role, routage, rate limiting, séparation interne/public) issue de la formation du 2026-12-05 — à charger avant tout lot touchant backend/gateway/nginx.conf ou routes/api-gateway.routes.json.
---

# Formation Réseau — checklist gateway Djassa

## Avant de toucher la gateway

1. **Vérité terrain** : `docker exec <service> php artisan route:list` pour chaque service concerné ; ne jamais déclarer une route absente de cette liste.
2. **Appelants réels** : grep des chemins dans `frontend/` et `services/` (hors `vendor/`, `node_modules/`, `dist/`) ; classer chaque hit : `/api/v1/...` public/admin, `/admin/...`, `/internal/...`. Un hit `/admin/catalog/...` ne justifie pas une location `/api/v1/catalog/...`.
3. **Diff triple** : `route:list` ↔ locations nginx ↔ `routes/api-gateway.routes.json`. Toute route livrée backend doit être routée **et** déclarée ; tout alias utilisé par le frontend aussi.
4. **Refonte = chasse au legacy** : lister les anciennes routes, greper, supprimer seulement si 0 appelant classé (preuve dans le rapport).

## Règles de routage

- `auth_request /_validate` sur toute route protégée, **y compris les GET** qui lisent `X-User-Id` (`/mine`, dashboard) ou sensibles au rôle. `GET` public ≠ sûr par défaut.
- Identité : `auth_request_set` depuis `$upstream_http_x_user_*`, puis écraser `X-User-Id`/`X-User-Role` vers l'upstream. Jamais `$http_x_user_*` du client.
- Locations publiques : supprimer les en-têtes client (`proxy_set_header X-User-Id "";` idem Role) — un rôle forgé ne doit rien ouvrir (ex. bypass maintenance).
- `/internal/*` : 403 sur le serveur public, proxy uniquement sur 8081 non publié, appels signés entre services.
- Webhook GeniusPay : location exacte sans JWT (HMAC vérifié par le service), jamais derrière le préfixe escrow authentifié.
- Corps et `auth_request` : `proxy_pass_request_body off` + `Content-Length ""` **dans `/_validate` uniquement** ; réponse auth ≠ 2xx/401/403 → nginx renvoie 500 (service d'auth = SPOF).
- Héritage nginx par remplacement : un `add_header`/`proxy_set_header` de location masque celui du serveur → répéter les en-têtes de sécurité et réglages de pool dans chaque location qui en définit.

## Validation (obligatoire, dans cet ordre)

1. `docker exec djassa-api-gateway-1 nginx -t` — reload interdit si échec.
2. Reload seulement si le montage du fichier du dépôt est prouvé (`docker inspect` Mounts).
3. Smoke positifs : `/healthz` 200, routes publiques 200.
4. **Tests négatifs** : sans JWT → 401 sur protégées ; `X-User-Role: admin` forgé en public → ignoré ; `/internal/*` public → 403 ; webhook sans signature → rejet HMAC du service (corps « Signature invalide »), pas un 401 JWT.
5. Lire les logs gateway après reload ; rapporter les codes HTTP exacts obtenus.

## Rate limiting & compression

- `limit_req` sur clé explicite (`$binary_remote_addr`) ; derrière Docker `publish`/LB, vérifier l'IP réellement vue avant de croire au zonage par IP. `burst` + `nodelay` explicites ; `limit_req_dry_run` pour mesurer avant de durcir ; `$limit_req_status` dans les logs.
- Compression : expliciter `gzip_proxied` (défaut `off`, décision selon `Via`) et vérifier `Content-Encoding` réel. Brotli : absent de l'image officielle → image custom à arbitrer par le chef de projet.
