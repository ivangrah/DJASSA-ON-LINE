# Remédiation gateway — boucles round 1 (2026-12-05)

Source : `audits/diagnostic/reseau-2026-12-05.md`. Périmètre respecté : `backend/gateway/nginx.conf` + `routes/api-gateway.routes.json` uniquement (lecture seule troc/frontend) ; aucun service touché ; aucun commit/push. Glossaire cherché avant chaque boucle (requête remédiation, Djassa/reseau : aucun résultat) ; entrée ajoutée après livraison.

## Boucle 1 — corrections chef

**Diffs résumés**
- JSON troc aligné sur `route:list` troc (GET/POST `/barter-offers` + `/{offre}` + `PATCH…/respond`, alias `/trocs` idem, 8 entrées) ; suppression de `POST /troc/offres` (inexistant service et nginx). Appelants frontend réels : `/barter-offers` GET/POST/PATCH (web+mobile).
- Upstreams : `zone … 256k;` + `resolver 127.0.0.11 valid=30s ipv6=off;` + `server <svc>:8080 resolve;` + `keepalive 16; keepalive_timeout 10s;` sur les 5 upstreams (syntaxe `resolve` acceptée par nginx 1.27.5, validée par `nginx -t` avant tout le reste).
- Serveurs : `proxy_http_version 1.1;` (public + interne) ; `proxy_set_header Connection "";` insérée après **chaque** `proxy_pass` (30/30, héritage par remplacement oblige).
- En-têtes : `X-Content-Type-Options: nosniff` au niveau serveur public + répétition `X-Frame-Options`/`CSP frame-ancestors`/`nosniff` dans `/uploads/` et la regex assets (seules locations à `add_header` propre).
- `client_max_body_size 10m;` au serveur public ; timeouts `/_validate` : connect/send 3 s, read 5 s.
- `limit_req` : zone `gateway_webhook` (600 r/m) créée, appliquée burst 100 aux deux webhooks exacts ; `djassa_api burst=30` sur `/products/mine`, `/souhaits/mine`, `/boutiques/me/dashboard` et `/uploads/`.

**Preuves** : `json.tool` OK ; `nginx -t` OK avant reload ; reload exit 0 ; curls — `/healthz` 200, `/internal` public 403, `/escrow/transactions` sans JWT 401, `/barter-offers` sans JWT **401** (routage OK), `/trocs` sans JWT 401, ancien `/troc/offres` **404** ; en-têtes présents sur asset 404 (`X-Frame-Options`, `CSP`, `nosniff`) et sur `/products` 200.

## Boucle 2 — diagnostic grep + résiduels sûrs

Diagnostic : `resolver`=5, `resolve`=5, `keepalive`=5, `Connection`=30/30, `body_size`=1, `nosniff`=3, timeouts=3 (seul `/_validate`), JSON troc aligné (`troc/offres present: False`). Résiduels corrigeables traités :
- Timeouts généraux au serveur public : `proxy_connect_timeout 5s; proxy_send_timeout 30s; proxy_read_timeout 30s;` (`/_validate` garde ses valeurs plus courtes).
- `gzip_proxied any;` + `gzip_vary on;` ; `server_tokens off;`.

**Preuves** : `nginx -t` OK, reload exit 0 ; curls inchangés (200/403/401/401) ; test gzip avec `Via: 1.1 diagnostic` + `Accept-Encoding: gzip` sur `/products?per_page=20` → `Content-Encoding: gzip`, `Vary: Accept-Encoding` ; en-tête `Server: nginx` (sans version) sur `/healthz`.

## Boucle 3 — diagnostic final (aucune édition requise)

Grep : `resolver`=5 `resolve`=5 `keepalive`=5 `Connection`=30/30 `body`=1 `nosniff`=3 `webhookzone`=3 `gzip_proxied`=1 `server_tokens`=1 `timeouts`=6. Curls : `healthz`=200, `internal`=403, `escrow401`=401, `barter401`=401. `nginx -t` final : `syntax is ok` / `test is successful`. Le résiduel restant est soit hors décisions round 1, soit non corrigeable sans arbitrage (ci-dessous) : boucle close à 3.

## Résiduels motivés (non corrigés ce round)

- **TLS absent + ports publiés** (décision chef : documenter seulement) : procédure recommandée — edge HTTPS (terminaison TLS devant la gateway ou vhost `listen 443 ssl; http2 on;` dans nginx, module présent), redirection 301 HTTP→HTTPS sans HSTS sur le tronçon HTTP, HSTS seulement en HTTPS stabilisé, jamais `preload` sans décision ; ports PostgreSQL/Redis/PgBouncer (5433/6380/6432) à restreindre à `127.0.0.1:` dans l'override prod (lot 6 du plan), pas dans le compose dev.
- **SPOF auth atténué, pas supprimé** : les timeouts courts bornent l'attente, mais un auth down reste un 500 pour les protégées (pas de cache de validation ni de disjonction — arbitrage sécurité/rapidité, voir formation P4) ; keepalive vers `php artisan serve` mono-thread en dev : `keepalive_timeout 10s` limite l'occupation, comportement à revalider sous PHP-FPM en prod.
- **En-têtes complémentaires non ajoutés** (`Referrer-Policy`, `Permissions-Policy`) : hors périmètre headers fixé au round 1 (répéter l'existant + `nosniff`) ; valeur faible sur une API JSON, à grouper avec le durcissement complet (formation P1).
- **Observabilité/tests** : logs toujours au format par défaut (pas de `$upstream_response_time`/`$limit_req_status`, rotation compose par défaut), aucun test gateway automatisé (`goss`/script) — propositions P4/P5 de la formation, fichiers hors périmètre ce round.
- **Contrat JSON encore sélectif hors troc** : routes routées non déclarées (`/maintenance`, `/offres`, `/abonnements/*`, admin users/offres, alias admin finances/boutiques, catalogue direct hors mine) et `throttle` register/login déclaré 10/min ≠ zone nginx réelle — lot contrat dédié.
- **Divers** : `immutable` 1 an sur `/uploads/` conservé (décision produit) ; `client_max_body_size` non porté au serveur interne 8081 (appels signés petits JSON) ; clé `limit_req` par IP vue derrière `publish` à revalider derrière un futur LB (`set_real_ip_from` seulement depuis un proxy de confiance).
