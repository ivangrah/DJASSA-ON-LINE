# Seed Djassa — entrées réelles proposées au glossaire

Résumé : 16 entrées factuelles proposées par le secrétaire, relues puis
saisies via la CLI (`python3 glossaire-interdimensionnel/glossaire.py add ...`)
par le chef de projet le 2026-12-05 — projet `djassa-online`, vérifiées par
`verify` (16 lignes valides). Ne pas les ressaisir : `add` refusera les
doublons (exit 3) ; une évolution passe par une entrée `correctif`.
Chaque entrée ne reprend que des faits présents dans `AGENTS.md`
(ou `README.md` racine quand indiqué) ; la source est donnée en
`fichier:ligne` pour le champ `--source`.

Modèle de saisie (adapter les valeurs de chaque entrée ci-dessous) :

```bash
python3 glossaire.py add \
  --projet "Djassa Online" \
  --domaine backend \
  --type connaissance \
  --titre "<titre>" \
  --contenu "<contenu>" \
  --tags "<tags>" \
  --agent secretaire \
  --source "AGENTS.md:<ligne>"
```

Répartition proposée : backend 3, securite 3, reseau 1, dba 2,
frontend 3, deploiement 1, fullstack 1, docs (type `terme`) 2 — soit
16 entrées.

## backend

### 1. Architecture 100 % microservices, monolithe retiré

- **Domaine** : backend
- **Type** : connaissance
- **Titre** : Architecture 100 % microservices, monolithe retiré
- **Contenu** : L'architecture est 100 % microservices (Phase 4 terminée) et
  le monolithe `backend-laravel/` a été retiré. Le dépôt compte 5
  microservices Laravel autonomes sous `services/`, chacun avec son
  `vendor/`, son `composer.lock` et sa base PostgreSQL dédiée. Le point
  d'entrée unique est `backend/gateway/` (nginx).
- **Tags** : architecture, microservices, gateway
- **Source** : `AGENTS.md:9`

### 2. Database-per-Service, zéro SQL cross-service

- **Domaine** : backend
- **Type** : decision
- **Titre** : Database-per-Service : une base par service, zéro SQL cross-service
- **Contenu** : Chaque service possède sa base PostgreSQL (`djassa_auth_db`,
  `djassa_catalog_db`, `djassa_troc_db`, `djassa_escrow_db`,
  `djassa_chat_db`) et un rôle par base. Aucun modèle n'a de relation
  cross-base : les références croisées sont des UUID logiques, la
  communication passe par API interne signée (`X-Djassa-Signature`) ou
  événements Redis Streams.
- **Tags** : database-per-service, postgresql, uuid, redis, signature
- **Source** : `AGENTS.md:44`

### 3. Pagination, cache Redis et queues : règles backend 14-19

- **Domaine** : backend
- **Type** : connaissance
- **Titre** : Backend : paginer toujours, cacher le chaud, passer le lent en queue
- **Contenu** : Pagination systématique (`paginate(20)` ou curseur, jamais
  `Model::all()`), appels indépendants en parallèle (`Http::pool()`), cache
  Redis des données chaudes invalidé par événements (`article.created`,
  `article.updated`). Tout travail lent (e-mails/SMS Brevo, PDF, compression
  d'images, matching souhaits) passe en files de jobs Redis, avec timeouts
  stricts (`connectTimeout(3)` / `timeout(8)`) sur les API externes.
- **Tags** : pagination, cache-redis, queues, timeouts, performance
- **Source** : `AGENTS.md:131`

## securite

### 4. Séquestre GeniusPay et chaîne d'états autorisée

- **Domaine** : securite
- **Type** : connaissance
- **Titre** : Séquestre GeniusPay : chaîne d'états fermée et verrouillée
- **Contenu** : La confiance repose sur le séquestre Mobile Money via
  GeniusPay, avec un PIN à 4 chiffres validé à la remise. La chaîne
  autorisée est `initiated → held`, `held → released | refunded | disputed`,
  `initiated → failed`, `disputed → released | refunded`. Les transitions
  interdites sont refusées côté application et par contrainte en base, avec
  verrous transactionnels contre la double libération.
- **Tags** : escrow, geniuspay, etats, held, released
- **Source** : `AGENTS.md:56`

### 5. PIN bcrypt + pepper, 5 tentatives, jamais en clair

- **Domaine** : securite
- **Type** : connaissance
- **Titre** : PIN à 4 chiffres : bcrypt + pepper, 5 tentatives max, jamais stocké en clair
- **Contenu** : Le PIN n'est jamais stocké en clair ni renvoyé après sa
  création : hachage bcrypt plus secret serveur (pepper), variables
  d'environnement uniquement. Maximum 5 tentatives par transaction et par
  IP, verrouillage après 5 essais, tentatives journalisées. Le détenteur du
  PIN est l'acheteur ; le vendeur ne le saisit qu'après remise de l'objet.
  Aucun PIN réel ne doit figurer dans le glossaire.
- **Tags** : pin, bcrypt, pepper, secrets, escrow
- **Source** : `AGENTS.md:54`

### 6. Webhooks : HMAC vérifié avant traitement, idempotence

- **Domaine** : securite
- **Type** : connaissance
- **Titre** : Webhooks vérifiés (HMAC-SHA256) avant tout traitement, et idempotents
- **Contenu** : Les webhooks sont vérifiés par HMAC-SHA256 sur le corps brut
  avec comparaison à temps constant, avant tout traitement, et rejetés si la
  signature est absente. Ils sont idempotents (clé d'événement unique) et le
  montant et la devise sont comparés à la transaction. Aucune clé HMAC ne
  doit figurer dans le glossaire.
- **Tags** : webhooks, hmac, idempotence, geniuspay
- **Source** : `AGENTS.md:55`

## reseau

### 7. Gateway : JWT auth_request, en-têtes vérifiés injectés

- **Domaine** : reseau
- **Type** : connaissance
- **Titre** : Gateway nginx : JWT vérifié en auth_request, X-User-Id/Role injectés
- **Contenu** : `backend/gateway/` est le point d'entrée unique (nginx, JWT
  `auth_request`, rate limiting, Gzip). Le gateway valide le JWT puis injecte
  les en-têtes `X-User-Id` / `X-User-Role` vérifiés — jamais ceux envoyés par
  le client. Tout champ échangé est défini dans `models/schemas/` et déclaré
  dans `routes/api-gateway.routes.json`.
- **Tags** : gateway, nginx, jwt, auth_request, x-user-id
- **Source** : `AGENTS.md:11`

## dba

### 8. Montants en NUMERIC(12,2), jamais en flottants

- **Domaine** : dba
- **Type** : connaissance
- **Titre** : Montants FCFA en NUMERIC(12,2), jamais en flottants
- **Contenu** : Les montants sont en `NUMERIC(12,2)` en PostgreSQL, jamais en
  flottants. L'interface est en français et les montants y sont en FCFA. Cette
  règle s'applique aussi aux montants comparés lors des webhooks.
- **Tags** : numeric, fcfa, montants, postgresql
- **Source** : `AGENTS.md:59`

### 9. Piège : N+1 et SELECT * interdits

- **Domaine** : dba
- **Type** : erreur
- **Titre** : Piège : N+1 et SELECT * sur les requêtes du même domaine
- **Contenu** : Erreur à éviter : charger les relations en lazy loading
  (N+1) ou sélectionner toutes les colonnes. La règle impose une sélection
  explicite des colonnes (`select([...])`, jamais `SELECT *`), `with()` sur
  les relations du même domaine et `preventLazyLoading()` en dev. Les index
  ciblés couvrent les FK et les colonnes de filtre et de tri.
- **Tags** : n-plus-1, select, index, postgresql, performance
- **Source** : `AGENTS.md:140`

## frontend

### 10. Charte : accent #780000, Space Grotesk + DM Sans, tokens

- **Domaine** : frontend
- **Type** : connaissance
- **Titre** : Charte active : #780000, Space Grotesk/DM Sans, tokens obligatoires
- **Contenu** : Le code actif utilise l'accent `#780000`, l'encre `#121212`,
  Space Grotesk (titres) et DM Sans (corps), en polices `.woff2`
  auto-hébergées sans appel Google Fonts. Tout nouveau code utilise les
  tokens (`--accent`, `--ink`, `--surface-1`, `--surface-2`), jamais de
  valeur en dur dans les composants.
- **Tags** : charte, tokens, typographie, 780000
- **Source** : `AGENTS.md:95`

### 11. Erreur historique : anciens tokens #E11D48/#E60023 interdits

- **Domaine** : frontend
- **Type** : erreur
- **Titre** : Erreur historique : tokens #E11D48 et #E60023 interdits
- **Contenu** : Piège documenté : les anciens tokens `#E11D48` et `#E60023`
  sont interdits et absents du code actif (0 occurrence relevée dans
  `AGENTS.md`). Ne pas les réintroduire, ni les verts citron/olive, ni la
  glassmorphism. Le rouge `#780000` est en outre interdit comme texte sur
  fond sombre (contraste insuffisant) : texte blanc, rouge en fond de bouton
  seulement.
- **Tags** : charte, erreur, tokens-interdits, contraste
- **Source** : `AGENTS.md:106`

### 12. Squelettes de chargement, jamais de spinner nu

- **Domaine** : frontend
- **Type** : connaissance
- **Titre** : Squelettes à la place des spinners, pages d'erreur dédiées
- **Contenu** : Les chargements affichent des squelettes reproduisant la
  structure des cartes produit ou des dashboards, jamais un spinner nu.
  Les pages d'erreur dédiées 403, 404, 500 et hors-ligne suivent la charte
  (`#780000`, `border-none`). Les images sous la ligne de flottaison sont en
  WebP/AVIF avec `loading="lazy"` et `decoding="async"`.
- **Tags** : squelettes, chargement, erreurs, lazy-loading, performance
- **Source** : `AGENTS.md:115`

## deploiement

### 13. Infrastructure : Gzip/Brotli, cache immutable, CDN, multi-instances

- **Domaine** : deploiement
- **Type** : connaissance
- **Titre** : Prod : Gzip/Brotli au gateway, cache immutable, CDN et multi-instances
- **Contenu** : Le référentiel de production impose la compression
  Gzip/Brotli dans `backend/gateway/nginx.conf` et
  `Cache-Control: public, max-age=31536000, immutable` sur les assets
  buildés. Les fichiers statiques passent par CDN, les conteneurs sont
  co-localisés avec PostgreSQL et Redis, et la montée en charge se fait en
  multi-instances derrière l'API Gateway.
- **Tags** : gzip, cache, cdn, gateway, production
- **Source** : `AGENTS.md:147`

## fullstack

### 14. Rôles étanches particulier, vendeur_pro, admin

- **Domaine** : fullstack
- **Type** : connaissance
- **Titre** : Rôles étanches : particulier, vendeur_pro, admin
- **Contenu** : Les rôles sont `particulier | vendeur_pro | admin`. La
  boutique et l'article neuf sont réservés à `vendeur_pro`. Le gateway
  injecte `X-User-Id` / `X-User-Role` vérifiés, jamais ceux du client, et
  aucun écran, endpoint ou test ne doit mélanger les rôles sans garde
  explicite.
- **Tags** : roles, gateway, vendeur_pro, autorisations
- **Source** : `AGENTS.md:45`

## docs — termes (type terme)

### 15. Terme : séquestre

- **Domaine** : docs
- **Type** : terme
- **Titre** : Séquestre (escrow) : fonds bloqués jusqu'à la remise
- **Contenu** : Le séquestre est le blocage des fonds Mobile Money (GeniusPay)
  qui protège l'acheteur et le vendeur : les fonds passent en `held`, le
  vendeur ne reçoit rien tant que la remise n'est pas validée par le PIN.
  Après validation de la remise, les fonds sont libérés (`released`). Le
  vocabulaire anglais `escrow` désigne le même mécanisme.
- **Tags** : terme, escrow, geniuspay, held, released
- **Source** : `README.md:45`

### 16. Terme : troc pur et soulte

- **Domaine** : docs
- **Type** : terme
- **Titre** : Troc pur et soulte : objet contre objet, avec ou sans complément FCFA
- **Contenu** : Le troc pur est un échange objet contre objet, confirmé
  mutuellement des deux côtés. Le troc mixte ajoute une soulte en FCFA
  (complément en argent), portée par le champ `montant_soulte_fcfa`, avec
  contre-offre vendeur possible et verrous d'inventaire.
- **Tags** : terme, troc, soulte, fcfa
- **Source** : `README.md:44`

## Points validés à la saisie

- Nom exact du projet (`--projet`) : « Djassa Online », slug créé par `init` :
  `djassa-online` (confirmé dans `donnees/djassa-online/projet.json`).
- Écart constaté dans le dépôt : `agent/system-rules.md:5` décrit encore
  deux topologies coexistant (`backend-laravel/` actif, `services/` comme
  cible), alors que `AGENTS.md:9` annonce le monolithe retiré et
  l'architecture 100 % microservices. L'entrée 1 suit `AGENTS.md` ; le chef
  tranche si `system-rules.md` doit être aligné avant saisie.
- Aucune entrée ne contient de version, de date de livraison ni de fait
  d'API GeniusPay non présent dans les sources citées.
