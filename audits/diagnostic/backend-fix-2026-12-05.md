# Remédiation backend round 1 — boucle autonome (2026-12-05)

> Suite de `audits/diagnostic/backend-2026-12-05.md`. Décisions chef appliquées sans question. Glossaire d'abord (`search "diagnostic backend microservices manques robustesse"`/backend → aucun résultat), `add` après chaque palier. **Aucun commit/push.** Périmètre : escrow, auth, catalogue, `docker-compose.yml` (workers/env queue uniquement).
> Méthode : petits lots, suite PHPUnit complète du service touché **dans son conteneur** après chaque palier, puis re-diagnostic du périmètre (boucle 1 ci-dessous : 1 itération de correction résiduelle — recréation des conteneurs parents pour appliquer l'env queue).

## Palier 1 — Timeouts HTTP sortants (escrow)

**Fichiers :** `services/escrow-payment-service/app/Services/GeniusPayService.php`, `.../BrevoNotificationService.php`.
**Changement :** les 4 appels en `timeout(15)` sans `connectTimeout` (GeniusPay `initiate` l.86, `releaseFunds` l.197 ; Brevo e-mail l.48, SMS l.89) alignés sur le pattern existant du dépôt (`connectTimeout(3)` + `timeout(8)`, déjà en place sur refund/payout/consultation GeniusPay et les clients internes). Aucun retry n'existait dans le service (grep `->retry(` vide) : aucun ajouté — les appels argent gardent leur idempotence propre (clés), pas de rejeu aveugle.
**Preuves :**
- `grep "timeout(15)" services/*/app` après correction → **aucune occurrence** (tous services confondus).
- Comptage escrow : 8 chaînes `Http::` sortantes (GeniusPay ×5, Brevo ×2, InternalApiClient ×1) = 8 `connectTimeout` — chaque appel est borné.
- Autres services : grep `Http::` sans `connectTimeout` dans le fichier → vide (Google OAuth, Brevo auth/chat, clients internes, pool admin déjà en 3/8) — aucun pattern équivalent à corriger hors escrow.
- `php -l` des 2 fichiers : OK. Suite escrow complète après palier (voir palier 2, même fournée) : **OK (125 tests, 577 assertions)** après correction du test pré-défaillant ci-dessous.

## Palier 2 — Async réellement démarré (migrations, file Redis, workers)

**Fichiers créés :** `services/auth-subscription-service/database/migrations/2026_12_05_000005_create_jobs_tables.php`, `services/escrow-payment-service/database/migrations/2026_12_05_000011_create_jobs_tables.php` (schéma Laravel standard `jobs` + `failed_jobs`, `down()` sûr). **Modifiés :** `docker-compose.yml` (env queue auth/escrow + 2 services workers), `services/auth-subscription-service/.env.example`, `services/escrow-payment-service/.env.example` (`QUEUE_CONNECTION=redis`, `REDIS_CLIENT=predis`), `composer.json`+`composer.lock` auth et escrow (**+`predis/predis:^2.2`** — voir preuve ci-dessous).

**Constat d'exécution déterminant :** l'image `djassa-php:8.4` n'a **ni extension phpredis ni predis** (`Class "Redis" not found` via bootstrap Laravel) : la file Redis imposée exigeait un client. `predis/predis` ajouté via composer (réseau disponible), puis ping Laravel vérifié : `Predis\Response\Status "PONG"` avec `database.redis.client=predis`. Sans `REDIS_CLIENT=predis`, le worker échouerait — l'env est donc posé dans le compose (service + worker) et les `.env.example`. Les tables `jobs`/`failed_jobs` restent le fallback `database` et sont rejouées par les suites `RefreshDatabase`.

**Application en bases dev :** `php artisan migrate --force` dans les conteneurs auth et escrow → les 2 migrations `DONE`.

**Workers compose ajoutés** (même image/env/volume que le parent, ports non publiés) : `auth-worker` (`php artisan queue:work redis --tries=3 --timeout=90`), `escrow-worker` (`php artisan schedule:work` — **vérifié disponible** dans la Laravel installée : `schedule:work` figure dans `artisan list`).

**Preuves :**
- `docker compose config -q` → OK ; `docker compose up -d auth-worker escrow-worker` → les 2 conteneurs `Started`, `docker compose ps` → `Up`.
- Logs escrow-worker : `INFO Running scheduled tasks.` ; `schedule:list` → `0 * * * * php artisan escrow:delais --appliquer` (l'horaire est bien gagné par le scheduler).
- **Consommation réelle prouvée** : job `SendEmailOtp` dispatché (destinataire factice `test@example.invalid`, code factice) → logs auth-worker : `20:23:00 … RUNNING` puis `FAIL`, retries à 20:23:12 et 20:23:24 (backoff 10 s, `tries=3` du job) — la file Redis est consommée de bout en bout ; l'échec est celui de l'envoi Brevo en dev (clé absente/invalide dans l'env docker), pas de la file.
- **Boucle 1 (re-diagnostic)** : les conteneurs parents auth/escrow tournaient encore avec l'ancien env (file `database` par défaut) → recréés (`docker compose up -d auth-subscription-service escrow-payment-service`) ; vérifié par bootstrap : `queue=redis redis_client=predis` des deux côtés ; nouveau dispatch OTP → consommé à `20:30:10` par auth-worker. État final : les 2 workers **tournent** (`docker compose ps` : Up).

**Correctif de test pré-défaillant (palier 2, escrow)** : la suite escrow échouait sur `StartupSecretCheckTest::test_le_controle_de_demarrage_passe_en_production_avec_des_secrets_suffisants` — le provider exigeait déjà `PIN_PEPPER` (ligne ajoutée non commitée, `git diff` : +1 ligne, hors ce lot) sans que le cas « secrets suffisants » du test le fournisse. Ajout d'un pepper factice de 32 caractères dans le test (`tests/Feature/StartupSecretCheckTest.php`) → suite verte. Aucun changement au provider.

**Suites (conteneurs, complètes) :** escrow **OK (125 tests, 577 assertions)** ; auth **OK (100 tests, 389 assertions)** (files/methods : voir diagnostic source).

## Palier 3 — Matching souhaits FR-22/FR-29 (catalogue + endpoint escrow)

**Fichiers créés :** `services/catalog-boutique-service/app/Services/MatchingSouhaitsService.php`, `services/catalog-boutique-service/tests/Feature/MatchingSouhaitsTest.php`, `services/escrow-payment-service/tests/Feature/SouhaitMatchInternalTest.php`. **Modifiés :** `ProductController.php` (catalogue : injection publisher+matching, publication `article.created` + notification best-effort après création), `AppServiceProvider.php` (catalogue : binding du service), `InternalController.php` + `routes/api.php` (escrow : endpoint interne signé).

**Mécanisme réel, dans les frontières existantes :**
1. À la création d'article publiée, le catalogue publie **`article.created`** via le même `RedisStreamPublisher` que `souhait.created` (`SouhaitController.php:39`) — payload sans donnée sensible.
2. `MatchingSouhaitsService` cherche les `Souhait` actifs correspondants sur les **champs réels du modèle** (lu avant codage : `titre, description, budget_max, accepte_troc, categorie, ville, statut` — pas de colonne mots-clés ni de tsvector) : propriétaire ≠ vendeur, catégorie compatible (null/vide ou égale insensible à la casse), `budget_max` null ou ≥ prix actuel, ville compatible, au moins un mot du titre du souhait (≥3 car.) présent dans titre+description de l'annonce (`ilike` toléré comme l'existant), et pour une annonce en troc pur, souhait acceptant le troc.
3. Chaque correspondance appelle l'endpoint interne **signé HMAC** `POST /internal/escrow/souhait-match-email` (nouveau, même pattern `verifyInternalSignature`), qui résout le destinataire via le service auth (`getUser`) et envoie l'e-mail existant `BrevoNotificationService::souhaitMatchEmail()` — zéro nouvel envoi codé, zéro accès cross-base. Échec de notification = warning journalisé, jamais d'échec de la création d'article (déjà persistée).
- **Pourquoi pas un job de file** : le catalogue n'a ni worker ni connexion queue démarrés ce round (hors périmètre workers) — un job `database` y serait mort-né ; le matching est donc synchrone best-effort dans le service, l'événement `article.created` ouvrant la voie à un consommateur asynchrone ensuite.

**Preuves :** catalogue **OK (25 tests, 124 assertions)** — nouveau `MatchingSouhaitsTest` : article créé → événement `article.created` présent dans le fake publisher, **exactement 1** appel HTTP capturé (`Http::fake`, corps vérifié : destinataire = acheteur du souhait correspondant ; hors-budget et souhait du vendeur exclus). Escrow **OK (127 tests, 580 assertions)** après correction d'une URL attendue dans mon test (oubli du segment `/v3` Brevo dans l'assertion — le code endpoint était correct, `sent:true` ; 1er run : 1 failure de test, corrigée, suite reverdie) — nouveau `SouhaitMatchInternalTest` : appel signé → e-mail Brevo capturé (fake), appel non signé → 401.

**Limite documentée** : pas de tsvector (FR-14 inchangé), matching lexical simple sur titre/description, plafond de 50 candidats actifs scannés, envoi synchrone dans la requête de création (borné par les timeouts 3/8 s du client).

## Palier 4 — Livraison payée au checkout (escrow)

**Fichiers modifiés :** `app/Http/Requests/InitPaymentRequest.php` (+`livraison_fcfa` integer ≥0 optionnel, +`livreur_id` uuid nullable), `app/Services/FraisService.php` (+`repartitionLivraison()` : La = montant, Lv = 0), `app/Http/Controllers/PaymentController.php` (branchement). **Fichier créé :** `tests/Feature/LivraisonCheckoutTest.php`.

**Comportement :** sans paramètre, **strictement inchangé** (L=0, `part_livreur=0`, `livreur_id=null` — test dédié). Avec `livraison_fcfa>0` **et** `livreur_id` : N = prix + La, `part_livreur=null` (recalculée à la libération par le chemin existant `EscrowService::partLivreur()` = La+Lv), `livreur_id` figé sur la transaction → la libération distribue la part livreur au wallet du livreur désigné (chemin existant `credits[]` rôle livreur). Avec `livraison_fcfa>0` **sans** livreur : **422** et aucune transaction créée — sinon la part resterait bloquée sans bénéficiaire et l'invariant N = vendeur + livreur + commission serait rompu (la libération ne verse le livreur que si `livreur_id` est non nul).

**Preuves :** nouveau `LivraisonCheckoutTest` **OK (4 tests, 18 assertions)** au run ciblé — avec livraison (montant 22 000 = 20 000 + 2 000, parts vérifiées en base), sans livraison (inchangé), 422 sans livreur (0 transaction), libération → soldes wallet simulés vendeur 20 000 / livreur 2 000. Suite escrow complète après palier : **OK (131 tests, 598 assertions)**.

**Écart découvert pendant le lot (non corrigé, voir Résiduels R-PIN)** : `EscrowService::verifierPin()` exige l'identifiant du **vendeur** (`EscrowService.php:194`, paramètre `$vendeurId`), alors que le cahier FR-57 dit le PIN saisi par l'acheteur. Sémantique de sécurité préexistante : préservée ce round (le test suit la convention actuelle du service, comme `RemiseLivraisonTest`), arbitrage à rendre séparément.

## Boucle 1 — Re-diagnostic du périmètre après paliers

- `grep "timeout(15)" services/*/app` → **aucune occurrence** ; fichiers contenant `Http::` sans `connectTimeout` → **aucun** ; escrow : 8 chaînes sortantes = 8 bornes 3/8 s.
- `docker compose ps auth-worker escrow-worker` → `running` ; logs : scheduler actif, job OTP consommé (3 tentatives backoff, échec Brevo dev attendu), `queue=redis`/`redis_client=predis` vérifiés par bootstrap dans auth **et** escrow recréés.
- Suites reverdies après chaque palier : auth 100/389, catalogue 25/124, escrow 131/598 (détail par palier ci-dessus — l'ordre chronologique fait foi dans les sorties).
- Résiduel **corrigé dans la boucle** : conteneurs parents recréés pour appliquer l'env queue (sinon file `database` silencieuse côté émetteur). Aucun autre résidu corrigeable dans le périmètre/les décisions données : le reste est documenté ci-dessous.

## Résiduels transmis (arrêt de boucle sur ces points)

- **R-CONSUMERS — Consommation d'événements catalogue/chat/troc (proposition exacte, non démarrée ce round)** : les commandes existent — `chat:consume-events` (`ConsumeChatEvents.php:11`), `chat:work-notifications` (`WorkNotifications.php:8`), `troc:consume-events` (`ConsumeTrocEvents.php:10`), `auth:consume-events` (`ConsumeAuthEvents.php:14`), signatures vérifiées. Proposition compose (même patron que les workers livrés, sans ports publiés, `depends_on` redis/postgres healthy) : `chat-events-worker: php artisan chat:consume-events`, `chat-notifications-worker: php artisan chat:work-notifications`, `troc-events-worker: php artisan troc:consume-events`, `auth-events-worker: php artisan auth:consume-events` (env propre à chaque service). Non démarrés ce round : éviter les doubles consommations pendant la session des autres agents (chat/troc en lecture seule) ; le catalogue n'a pas de consommateur à démarrer (matching désormais synchrone + `article.created` publié pour un futur consommateur chat — qui devra ajouter le gabarit `souhait.matched`/`article.created` côté chat).
- **R-FR52 — Limites mensuelles particuliers (spec insuffisante pour un code sûr)** : le cahier dit « environ 10 » (FR-52) sans trancher : seuil strict ou approximatif ? comptage créés vs publiés, mois calendaire ou fenêtre glissante ? déblocage « pro » via `plan_abonnement=pro` (auth) alors que le catalogue ne voit que `X-User-Role` (un particulier en plan pro resterait bloqué à tort, un `vendeur_pro` sans abonnement actif passerait) ; plafond trocs côté troc-engine, hors périmètre round 1. Aucune règle argent devinée : questions au chef §5 du diagnostic source. Plafonder dès maintenant risquait des blocages faux.
- **R-FR49 — Modération/signalement (spec insuffisante)** : le cahier ne définit ni motifs fermés, ni déduplication (un signalement par utilisateur/objet ?), ni seuil de masquage automatique, ni file admin cible. Un endpoint aveugle créerait une surface sans règle de traitement. Questions exactes au chef avant lot dédié.
- **R-PIN — Détenteur du PIN (découvert au palier 4)** : `verifierPin` exige le vendeur (`EscrowService.php:182-194`) ; FR-57/cahier : PIN saisi par l'**acheteur** après réception. Changer la sémantique touche la sécurité du séquestre : arbitrage chef requis (service, contrôleur, tests, frontend), hors décisions du round 1.
- **R-FR48 — Commission** : décision chef appliquée — code fait foi (0 %/5 %), **aucun changement de code** ; alignement du cahier par le secretaire en round 2.
- **R-CONTRATS — Déclaration des routes (56 vs 150 routes `route:list`)** : JSON non touché (reseau round 1) ; inventaire `route:list` par service en annexe pour le round 2 de déclaration.
- **R-IMG — FR-13/FR-14** : EXIF/compression et tsvector restent absents (hors lots du round 1 ; matching lexical ilike documenté).

## Annexe — Inventaire `route:list` par service (round 2 de déclaration des contrats)

Commande par service : `php artisan route:list --json` dans le conteneur (méthode + URI). Totaux : auth **55**, catalogue **36**, escrow **27**, chat **19**, troc **13** (150 routes, `up`/health et routes internes incluses).

### auth-subscription-service (55 routes)

- `POST api/v1/abonnements/cancel` — AbonnementController@cancel
- `GET|HEAD api/v1/abonnements/formules` — AbonnementController@index
- `GET|HEAD api/v1/abonnements/me` — AbonnementController@me
- `POST api/v1/abonnements/upgrade` — AbonnementController@upgrade
- `GET|HEAD api/v1/admin/audit` — AdminController@audit
- `GET|HEAD api/v1/admin/livreur/candidatures` — AdminCandidatureLivreurController@index
- `GET|HEAD api/v1/admin/livreur/candidatures/{id}` — AdminCandidatureLivreurController@show
- `POST api/v1/admin/livreur/candidatures/{id}/approve` — AdminCandidatureLivreurController@approve
- `GET|HEAD api/v1/admin/livreur/candidatures/{id}/historique` — AdminCandidatureLivreurController@historique
- `POST api/v1/admin/livreur/candidatures/{id}/reactivate` — AdminCandidatureLivreurController@reactivate
- `POST api/v1/admin/livreur/candidatures/{id}/reject` — AdminCandidatureLivreurController@reject
- `POST api/v1/admin/livreur/candidatures/{id}/suspend` — AdminCandidatureLivreurController@suspend
- `POST api/v1/admin/livreur/missions` — AdminLivreurMissionController@store
- `POST api/v1/admin/maintenance` — AdminController@maintenance
- `GET|HEAD api/v1/admin/maintenance` — AdminController@maintenanceState
- `GET|HEAD api/v1/admin/offres` — AdminOffreController@index
- `POST api/v1/admin/offres` — AdminOffreController@store
- `PUT api/v1/admin/offres/{id}` — AdminOffreController@update
- `DELETE api/v1/admin/offres/{id}` — AdminOffreController@destroy
- `GET|HEAD api/v1/admin/profile` — AdminController@profile
- `PATCH api/v1/admin/profile` — AdminController@updateProfile
- `GET|HEAD api/v1/admin/users` — AdminController@users
- `POST api/v1/admin/users` — AdminController@storeUser
- `GET|HEAD api/v1/admin/users/{id}` — AdminController@showUser
- `PUT api/v1/admin/users/{id}` — AdminController@updateUser
- `DELETE api/v1/admin/users/{id}` — AdminController@destroyUser
- `POST api/v1/admin/users/{id}/reset-password` — AdminController@resetPassword
- `POST api/v1/auth/email/verify/check` — EmailVerificationController@check
- `POST api/v1/auth/email/verify/send` — EmailVerificationController@send
- `POST api/v1/auth/google` — AuthController@google
- `POST api/v1/auth/login` — AuthController@login
- `POST api/v1/auth/logout` — AuthController@logout
- `GET|HEAD api/v1/auth/me` — AuthController@me
- `POST api/v1/auth/register` — AuthController@register
- `POST api/v1/auth/select-plan` — AuthController@selectPlan
- `GET|HEAD api/v1/livreur/candidature` — CandidatureLivreurController@show
- `POST api/v1/livreur/candidature` — CandidatureLivreurController@store
- `GET|HEAD api/v1/livreur/missions` — LivreurMissionController@index
- `GET|HEAD api/v1/livreur/missions/{id}` — LivreurMissionController@show
- `POST api/v1/livreur/missions/{id}/accept` — LivreurMissionController@accepter
- `POST api/v1/livreur/missions/{id}/echec` — LivreurMissionController@signalerEchec
- `POST api/v1/livreur/missions/{id}/refuse` — LivreurMissionController@refuser
- `POST api/v1/livreur/missions/{id}/reprise` — LivreurMissionController@reprendre
- `POST api/v1/livreur/missions/{id}/start` — LivreurMissionController@demarrer
- `GET|HEAD api/v1/maintenance` — AdminController@maintenanceState
- `GET|HEAD api/v1/offres` — AdminOffreController@publicIndex
- `GET|HEAD internal/auth/users/count` — InternalController@countUsers
- `GET|HEAD internal/auth/users/{id}` — InternalController@getUser
- `POST internal/auth/users/{id}/wallet/credit` — InternalController@creditWallet
- `POST internal/auth/users/{id}/wallet/debit` — InternalController@debitWallet
- `GET|HEAD internal/jwt/validate` — InternalController@validateJwt
- `GET|HEAD internal/validate` — InternalController@validateJwt
- `GET|HEAD sanctum/csrf-cookie` — Laravel\Sanctum\Http\Controllers\CsrfCookieController@show
- `GET|HEAD storage/{path}` — Closure
- `GET|HEAD up` — Closure

### catalog-boutique-service (36 routes)

- `GET|HEAD api/v1/admin/catalog/boutiques` — AdminBoutiqueController@index
- `POST api/v1/admin/catalog/boutiques` — AdminBoutiqueController@store
- `GET|HEAD api/v1/admin/catalog/boutiques/finances` — AdminBoutiqueController@finances
- `GET|HEAD api/v1/admin/catalog/boutiques/{id}` — AdminBoutiqueController@show
- `PUT api/v1/admin/catalog/boutiques/{id}` — AdminBoutiqueController@update
- `DELETE api/v1/admin/catalog/boutiques/{id}` — AdminBoutiqueController@destroy
- `GET|HEAD api/v1/admin/publicites` — AdminPubliciteController@index
- `POST api/v1/admin/publicites` — AdminPubliciteController@store
- `GET|HEAD api/v1/admin/publicites/{id}` — AdminPubliciteController@show
- `PUT api/v1/admin/publicites/{id}` — AdminPubliciteController@update
- `DELETE api/v1/admin/publicites/{id}` — AdminPubliciteController@destroy
- `POST api/v1/admin/publicites/{id}/toggle` — AdminPubliciteController@toggle
- `GET|HEAD api/v1/boutiques` — BoutiqueController@index
- `POST api/v1/boutiques` — BoutiqueController@store
- `GET|HEAD api/v1/boutiques/me/dashboard` — Closure
- `GET|HEAD api/v1/boutiques/{boutique}` — BoutiqueController@show
- `PUT api/v1/boutiques/{boutique}` — BoutiqueController@update
- `GET|HEAD api/v1/products` — ProductController@index
- `POST api/v1/products` — ProductController@store
- `GET|HEAD api/v1/products/flash` — ProductController@index
- `GET|HEAD api/v1/products/mine` — Closure
- `GET|HEAD api/v1/products/{product}` — ProductController@show
- `PUT api/v1/products/{product}` — ProductController@update
- `DELETE api/v1/products/{product}` — ProductController@destroy
- `GET|HEAD api/v1/publicites` — PubliciteController@index
- `GET|HEAD api/v1/souhaits` — SouhaitController@index
- `POST api/v1/souhaits` — SouhaitController@store
- `GET|HEAD api/v1/souhaits/mine` — Closure
- `GET|HEAD api/v1/souhaits/{souhait}` — Closure
- `DELETE api/v1/souhaits/{souhait}` — SouhaitController@destroy
- `GET|HEAD internal/catalog/articles/{id}` — InternalController@getArticle
- `POST internal/catalog/articles/{id}/statut` — InternalController@setArticleStatut
- `POST internal/catalog/articles/{id}/stock/decrement` — InternalController@decrementStock
- `GET|HEAD internal/catalog/boutiques/by-user/{id}` — InternalController@getBoutiqueByUser
- `GET|HEAD storage/{path}` — Closure
- `GET|HEAD up` — Closure

### escrow-payment-service (27 routes)

- `POST api/v1/escrow/admin/transactions/{transaction}/payout` — TransactionController@payout
- `POST api/v1/escrow/admin/transactions/{transaction}/refund` — TransactionController@refund
- `POST api/v1/escrow/checkout` — PaymentController@init
- `GET|HEAD api/v1/escrow/transactions` — TransactionController@index
- `GET|HEAD api/v1/escrow/transactions/{transaction}` — TransactionController@show
- `GET|HEAD api/v1/escrow/transactions/{transaction}/receipt` — TransactionController@receipt
- `POST api/v1/escrow/transactions/{transaction}/verify-pin` — TransactionController@verifyPin
- `POST api/v1/escrow/webhooks/geniuspay` — WebhookController@geniuspay
- `POST api/v1/payments/geniuspay/init` — PaymentController@init
- `GET|HEAD api/v1/transactions` — TransactionController@index
- `GET|HEAD api/v1/transactions/{transaction}` — TransactionController@show
- `POST api/v1/transactions/{transaction}/verify-pin` — TransactionController@verifyPin
- `POST api/v1/webhooks/geniuspay` — WebhookController@geniuspay
- `POST internal/escrow/checkout` — InternalController@checkout
- `POST internal/escrow/souhait-match-email` — InternalController@souhaitMatchEmail
- `GET|HEAD internal/escrow/stats` — InternalController@stats
- `GET|HEAD internal/escrow/transactions/{id}` — InternalController@getTransaction
- `POST internal/escrow/transactions/{id}/hold` — InternalController@hold
- `POST internal/escrow/transactions/{id}/payout` — InternalController@payout
- `POST internal/escrow/transactions/{id}/refund` — InternalController@refund
- `POST internal/escrow/transactions/{id}/release` — InternalController@release
- `POST internal/escrow/transactions/{id}/remise-confirmee` — InternalController@remiseConfirmee
- `POST internal/escrow/transactions/{id}/remise-requise` — InternalController@remiseRequise
- `POST internal/escrow/webhooks/log` — InternalController@logWebhook
- `POST internal/webhooks/geniuspay` — WebhookController@geniuspay
- `GET|HEAD storage/{path}` — Closure
- `GET|HEAD up` — Closure

### notification-chat-service (19 routes)

- `GET|HEAD api/v1/admin/campaigns` — AdminCampaignController@index
- `POST api/v1/admin/campaigns` — AdminCampaignController@broadcast
- `POST api/v1/admin/campaigns/estimate` — AdminCampaignController@estimate
- `POST api/v1/admin/notifications/broadcast` — AdminCampaignController@broadcast
- `POST api/v1/conversations` — ConversationController@store
- `GET|HEAD api/v1/deals` — DealController@index
- `POST api/v1/deals` — DealController@store
- `PATCH api/v1/deals/{deal}/respond` — DealController@respond
- `POST api/v1/messages` — MessageController@store
- `GET|HEAD api/v1/messages/conversations` — MessageController@conversations
- `GET|HEAD api/v1/messages/thread` — MessageController@thread
- `GET|HEAD api/v1/messages/unread-count` — MessageController@unreadCount
- `POST api/v1/messages/{message}/read` — MessageController@read
- `GET|HEAD api/v1/notifications` — NotificationController@index
- `POST api/v1/notifications/{notification}/read` — NotificationController@markRead
- `POST internal/chat/messages/system` — InternalController@systemMessage
- `POST internal/chat/notifications` — InternalController@createNotification
- `GET|HEAD storage/{path}` — Closure
- `GET|HEAD up` — Closure

### troc-engine-service (13 routes)

- `GET|HEAD api/v1/barter-offers` — TrocController@index
- `POST api/v1/barter-offers` — TrocController@store
- `GET|HEAD api/v1/barter-offers/{offre}` — TrocController@show
- `PATCH api/v1/barter-offers/{offre}/respond` — TrocController@respond
- `GET|HEAD api/v1/trocs` — TrocController@index
- `POST api/v1/trocs` — TrocController@store
- `GET|HEAD api/v1/trocs/{offre}` — TrocController@show
- `PATCH api/v1/trocs/{offre}/respond` — TrocController@respond
- `GET|HEAD internal/troc/offres/{id}` — InternalController@getOffre
- `POST internal/troc/offres/{id}/complete` — InternalController@completeOffre
- `POST internal/troc/offres/{id}/release-lock` — InternalController@releaseLock
- `GET|HEAD storage/{path}` — Closure
- `GET|HEAD up` — Closure
