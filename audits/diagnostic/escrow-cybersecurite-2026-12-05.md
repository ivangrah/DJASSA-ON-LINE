# Audit sécurité défensif — fonction escrow Djassa Online

- **Date** : 2026-12-05 · **Mode** : diagnostic lecture seule, aucune modification de code, aucun commit.
- **Skills chargés** : `security-escrow-audit` (prioritaire), `formation-securite`, `secure-code-guardian`.
- **Périmètre lu** : `services/escrow-payment-service/` (contrôleurs, Requests, middleware, services, commandes console, routes, config, migrations, gabarits `.env*` en masqué), `backend/gateway/nginx.conf`, `routes/api-gateway.routes.json`, `docker-compose.yml` (section escrow), références `documents/SPEC-SEQUESTRE-PIN.md`, `AUDIT_APPLICATION.md`, `security/checklists/OWASP_TOP10_DJASSA.md`.
- **Méthode** : revue statique avec preuves `fichier:ligne`. Les gabarits et fichiers d'environnement sont audités en masqué (nom + présent/vide + longueur uniquement, jamais de valeur). Les tests PHPUnit n'ont **pas** été exécutés (ils exigent un PostgreSQL `djassa_escrow_test`, `phpunit.xml:12-17`) : les constats reposent sur le code lu, pas sur une exécution.
- **État de l'arbre audité** : arbre de travail non propre au moment de la lecture (`git status` : `docker-compose.yml` modifié, `.env.docker` escrow supprimé de l'index et présent sur disque ignoré). Les constats décrivent cet état daté, pas un commit.
- **Discipline fait/hypothèse** : `[vérifié fichier:ligne]` = lu dans le dépôt ; `[hypothèse — doc fournisseur à contrôler]` = affirmation sur GeniusPay non vérifiable dans le périmètre.

## Verdict

**NO-GO production en l'état.** Deux bloquants (compteurs anti-brute-force PIN neutralisés par rollback transactionnel ; PIN journalisé quand Brevo n'est pas configuré) et neuf majeurs doivent être traités avant tout déploiement réel du circuit PIN/webhook. Les fondations sont solides (HMAC avant traitement, idempotence durable, verrous de ligne sur remboursements/reversements, gateway JWT correcte), mais la protection PIN — la preuve de remise — est aujourd'hui inopérante en configuration de production.

## Synthèse

| Gravité | Nombre | Identifiants |
|---|---|---|
| Bloquant | 2 | B-01, B-02 |
| Majeur | 9 | M-01 → M-09 |
| Mineur | 11 | m-01 → m-11 |
| Conforme vérifié | 12 | C-01 → C-12 |

---

## Bloquants

### B-01 — Les compteurs anti-brute-force du PIN sont annulés par le rollback transactionnel (en production)

- **Preuves** :
  - `EscrowService::verifierPin()` ouvre une transaction PG puis, sur PIN incorrect, incrémente le compteur **dans** cette transaction avant de lever l'exception qui la fait échouer : `services/escrow-payment-service/app/Services/EscrowService.php:189` (début `DB::transaction`), `:222-228` (`increment('pin_attempts')` puis `throw new RuntimeException(...)`).
  - Le `RateLimiter::hit()` par IP est appelé dans la même closure transactionnelle : `EscrowService.php:224-225`.
  - Le rollback sur `Throwable` est le comportement du framework : `services/escrow-payment-service/vendor/laravel/framework/src/Illuminate/Database/Concerns/ManagesTransactions.php:28-44` [vérifié].
  - Le store de cache par défaut est la **base PostgreSQL** (`services/escrow-payment-service/config/cache.php:18`, défaut `'database'`), et aucun `CACHE_STORE` n'est défini dans `.env`, `.env.docker` ni dans l'environnement compose du service (`docker-compose.yml:138-153`). L'écriture du limiteur (`cache` table, même connexion) est donc elle aussi dans la transaction annulée.
  - Les tests masquent le défaut : `phpunit.xml:18` force `CACHE_STORE=array` (persistant malgré le rollback), et `tests/Feature/PinValidationBruteForceTest.php:112-132` ne teste le limiteur IP que dans ce mode. Aucun test n'affirme la persistance de `pin_attempts` après un échec (`PinValidationBruteForceTest.php:37` ne fait que semer le compteur ; `:50-57` teste le verrou à 5 avec un compteur déjà à 5).
- **Impact réel** : sur PIN incorrect, ni `pin_attempts` ni le compteur IP ne persistent. Le plafond « 5 tentatives par transaction » (`app/Models/Transaction.php:51`, garde `EscrowService.php:219-221`, CHECK base `database/migrations/2026_11_22_000000_create_transactions_table.php:35`) n'est jamais atteint par le flux réel. L'espace PIN fait 10 000 valeurs ; l'attaquant du modèle « main propre » est le vendeur qui saisit le PIN sans l'avoir reçu de l'acheteur. Le verrouillage transactionnel, contrôle central de la SPEC (§4), est inopérant en configuration `database`. C'est le défaut le plus grave du périmètre.
- **Correctif recommandé (non appliqué)** : enregistrer l'échec **hors** de la transaction qui lève — incrément + `RateLimiter::hit()` dans une transaction courte séparée committée avant de lever, ou table d'append-only des tentatives écrite dans sa propre transaction ; piloter le limiteur sur un store non transactionnel (Redis). Conserver le garde `>= 5` avant incrément pour ne pas heurter le CHECK `pin_attempts <= 5` en 500.
- **Test à ajouter** : avec `CACHE_STORE=database`, deux PIN incorrects → `pin_attempts` persisté à 2 après relecture ; cinq échecs → 423 ; limite IP → 429 persistant entre requêtes.

### B-02 — Le PIN en clair est journalisé quand Brevo n'est pas configuré ; le repli « DEV » masque l'échec d'envoi

- **Preuves** :
  - `sendEmail()` journalise **tous** les paramètres quand Brevo n'est pas configuré : `services/escrow-payment-service/app/Services/BrevoNotificationService.php:27-28`. Or `pinEscrowEmail()` place le PIN dans ces paramètres : `BrevoNotificationService.php:111-123` (`'PIN' => $pin` ligne 117).
  - Le même repli retente un envoi Mailpit/log et retourne `true` : `BrevoNotificationService.php:30-42` — l'appelant (webhook `app/Http/Controllers/WebhookController.php:163-169`, réconciliation `app/Console/Commands/ReconcilierEscrow.php:240-256`) croit le PIN délivré.
  - `BREVO_API_KEY` ne fait **pas** partie des secrets obligatoires au démarrage : la liste est limitée à trois variables (`app/Providers/AppServiceProvider.php:63-67`), donc un boot production sans Brevo passe.
  - Le runtime Docker par défaut atteint ce repli : aucune clé Brevo dans l'environnement compose du service (`docker-compose.yml:138-153`) ni dans `.env.docker` (18 lignes lues, aucune occurrence Brevo) [vérifié].
- **Impact réel** : tout PIN émis pendant une fenêtre sans Brevo (rotation, incident, mauvais déploiement) atterrit en clair dans `storage/logs` et/ou Mailpit, et l'acheteur peut ne jamais recevoir son code alors que le système le considère envoyé. Contradiction directe avec `documents/SPEC-SEQUESTRE-PIN.md:43` (« jamais en clair … dans les logs, e-mails ») et avec la règle projet « jamais de PIN en log ».
- **Arbitrage à trancher par le chef en plus du correctif** : la SPEC (§2, ligne 23 : PIN « montré qu'à l'acheteur » dans son application ; §4 : jamais par e-mail) et le code (PIN envoyé par e-mail à l'acheteur) divergent sur le **canal**. La sémantique « détenteur = acheteur, saisi par le vendeur en main propre » n'est pas remise en cause ici ; seul le canal de délivrance doit être arbitré (affichage applicatif authentifié vs e-mail).
- **Correctif recommandé** : ne jamais journaliser `params` (masquer toute clé sensible, a minima `PIN`) ; ajouter `BREVO_API_KEY` au contrôle de démarrage fail-closed en production ; faire échouer le repli (ne pas retourner `true`) hors `local`/`testing` ; test « Brevo absent en production ⇒ boot refusé » et « le PIN n'apparaît dans aucune ligne de log du chemin d'envoi ».

---

## Majeurs

### M-01 — Pepper : mint sans garde, refus de démarrage limité à `production`

- `hashPin()` hache sans exiger le pepper : `EscrowService.php:34-39` (`Hash::make($pin.$pepper)` avec pepper vide accepté en silence). À l'inverse `checkPin()` est fail-closed (`EscrowService.php:45-53` : pepper vide ⇒ `false`), couvert par `PinValidationBruteForceTest.php:89-100`. Mint et verify n'ont donc pas la même source de vérité : un PIN minté sans pepper devient invérifiable dès qu'un pepper est configuré (et reste un hash « sans pepper » dans l'intervalle).
- Le démarrage ne refuse l'absence/<32 caractères que si `APP_ENV=production` : `AppServiceProvider.php:49-88` (throws lignes 54-61 et 74-79 ; warning ou silence sinon, encodé par `tests/Feature/StartupSecretCheckTest.php:16-38`). La SPEC exige le refus de démarrage en général : `documents/SPEC-SEQUESTRE-PIN.md:44`.
- Conséquence concrète du runtime Docker : `APP_ENV=local` (`docker-compose.yml:139`), pas de `PIN_PEPPER` dans les lignes 138-153 ni dans `.env.docker` [vérifié par lecture] ⇒ dans la stack Docker, mint sans pepper puis **tout** PIN correct rejeté. Le `.env` hôte contient bien un pepper (présent, 64 caractères, masqué) : divergence hôte/Docker.
- **Correctif** : garde identique dans `hashPin()` (lever si pepper vide/<32) ; contrôle de démarrage étendu à tout environnement non-`testing` ou au minimum `staging`+`production` ; `PIN_PEPPER` requis en compose (`${PIN_PEPPER:?}`). Test : « pepper vide ⇒ mint refusé » en plus du test verify existant.

### M-02 — Webhook : montant exigé seulement s'il est présent, devise jamais comparée, refund/payout sans comparaison

- `montantCoherent()` retourne `null` si le montant est absent/non numérique ou si `montant_total` est nul, et le seul cas bloquant est `=== false` : `WebhookController.php:440-453`, appel `WebhookController.php:141-149`. Un payload de succès sans champ `amount` (ou avec un nom de champ différent) passe en `held`.
- Aucune occurrence de `currency`/devise dans `WebhookController.php` [vérifié par recherche] alors que la SPEC exige montant **et** devise (`SPEC:31`, `SPEC:128`).
- Les chemins remboursement/reversement ne comparent aucun montant : `WebhookController.php:190-214` → `EscrowService.php:537-596` (aucun paramètre montant) ; `WebhookController.php:238-284` ne compare pas `reversement.montant`.
- `[hypothèse — doc fournisseur à contrôler]` : le code suppose `amount` en centimes (cohérent avec ses propres envois `GeniusPayService.php:90,242,280`) et des noms de champs/événements codés en dur (`WebhookController.php:36-37,315-335`). Aucune documentation marchand n'est dans le périmètre ; les tests sont auto-cohérents (`tests/Feature/WebhookFiabiliteTest.php:322-345`).
- **Correctif** : exiger amount+currency présents sur `payment.completed` (absence ⇒ quarantaine/alerte, pas `held`), comparer la devise à la devise configurée, comparer les montants refund/payout aux lignes locales ; schéma strict du payload. Test : succès sans `amount` ⇒ pas `held` ; devise ≠ XOF ⇒ refus.

### M-03 — Machine à états : la base ne contraint que le domaine, pas les transitions

- Le CHECK base n'autorise qu'une liste de valeurs : `2026_11_22_000000_create_transactions_table.php:34`, remplacée à l'identique +`disputed` par `2026_11_24_000000_add_disputed_to_transactions_escrow_status_check.php:23-27`. Aucun trigger/contrainte de transition dans les 16 migrations lues [vérifié].
- La table applicative existe et correspond à la SPEC (`app/Models/Transaction.php:62-69` vs `SPEC:29-38`), mais `peutTransitionnerVers()` n'est réellement invoqué qu'à un seul endroit (`EscrowService.php:157`, ouverture de litige) ; les autres transitions reposent sur des gardes manuelles hétérogènes. Le commentaire du modèle sur-affirme : « la contrainte CHECK en base garantit les états valides » (`Transaction.php:57-60`).
- La SPEC exige le double refus applicatif **et** base (`SPEC:38`, critère 7 `SPEC:177`).
- **Correctif** : trigger `BEFORE UPDATE` refusant les couples `(ancien, nouveau)` hors table, ou contrainte équivalente ; test SQL direct (UPDATE interdit ⇒ refus Postgres).

### M-04 — `marquerHeld()` / `marquerEchec()` sans verrou : régénération de PIN et écrasements par événements concurrents

- `marquerHeld()` lit le statut sur l'instance passée, puis met à jour sans transaction ni `lockForUpdate` : `EscrowService.php:62-77`. Deux livraisons distinctes (event_ids différents — l'unicité `webhooks_logs` est par événement, `2026_11_22_000001_create_webhooks_logs_table.php:22`) peuvent chacune générer un PIN : la seconde écrase `pin_hash` et **remet `pin_attempts` à 0** (`EscrowService.php:75`) ; l'acheteur peut recevoir deux e-mails dont le premier PIN est invalide.
- `marquerEchec()` a le même motif (garde sur instance périmée puis UPDATE inconditionnel) : `EscrowService.php:929-940`. Un `payment.failed` tardif lu sur `initiated` peut écraser un `held` fraîchement committé (le worker « désordre » est couvert par les tests séquentiels `WebhookFiabiliteTest.php:200-223`, pas par la concurrence).
- Contraste conforme : `ouvrirLitige()` et `confirmerRemise()` verrouillent (`EscrowService.php:118-120,154-157`).
- **Correctif** : envelopper les deux dans `DB::transaction` + `lockForUpdate` + relecture + `peutTransitionnerVers()`, génération du PIN uniquement dans la transition `initiated→held` verrouillée ; ne jamais réinitialiser `pin_attempts` hors création. Test de concurrence à deux connexions (critère SPEC n°8, `SPEC:178`).

### M-05 — Checkout : clé d'idempotence non scopée à l'utilisateur, absente ⇒ clé neuve, orphelin en cas d'échec GeniusPay

- La recherche d'existant se fait sur la seule clé, sans le propriétaire : `app/Http/Controllers/PaymentController.php:29-42` — toute personne présentant la `Idempotency-Key` d'autrui reçoit `detailFinancier()` + `geniuspay_ref` de la transaction existante (divulgation inter-utilisateurs par connaissance de la clé).
- Sans en-tête, une clé neuve est générée à chaque appel (`PaymentController.php:30-31`) : la protection anti-double-clic annoncée (commentaire lignes 28) ne fonctionne que si le client envoie la clé. À comparer au refus explicite côté interne (`app/Http/Controllers/InternalController.php:215-216`).
- Échec GeniusPay après création : la transaction est créée (`PaymentController.php:88-111`) **avant** `initiate()` (`:115-119`) ; `GeniusPayService::initiate()` lève (`GeniusPayService.php:98-108`) sans compensation ⇒ transaction `initiated` orpheline consommant la clé ; un rejeu avec la même clé renvoie `payment_url: null` définitivement (`PaymentController.php:35-41`). Deux appels concurrents avec la même clé heurtent en outre l'unicité colonne (`2026_11_22_000002_add_idempotency_key_to_transactions_table.php:13`) ⇒ 500 non rattrapé.
- **Correctif** : unicité `(acheteur_id, idempotency_key)` et refus si la clé appartient à autrui ; exiger l'en-tête (422 sinon) ; rattraper la violation d'unicité en relisant l'existant ; compenser l'échec d'initiation (marquer `failed` ou permettre la régénération de session).

### M-06 — Signature interne : une clé partagée par les 5 services, sans fraîcheur

- Une seule variable pour tous les services : `config/services.php:70-73` (même nom dans les 5 `config/services.php` [vérifié]). Audité en masqué : **1 seule valeur distincte** sur les 5 `.env.docker` (comptage d'égalité oui/non, valeurs non relevées) ; fallbacks littéraux de développement présents dans `docker-compose.yml:153` (et services frères) [vérifié, valeur non reproduite].
- La vérification est correcte en elle-même — `hash_equals` sur `méthode\nchemin\ncorps` : `InternalController.php:22-31`, émission symétrique `app/Services/InternalApiClient.php:26-27` — mais la chaîne signée ne contient ni timestamp ni nonce : une requête capturée sur le réseau Docker est rejouable indéfiniment (les endpoints refund/payout sont protégés par leurs clés d'idempotence ; `hold`, `release`, `remise-*`, `webhooks/log` ne le sont pas intégralement).
- **Impact** : la compromission d'un seul service (ou la réutilisation du défaut dev en staging) permet de forger des appels signés remboursement/reversement/libération vers l'escrow, c'est-à-dire de contourner la frontière D3.
- **Correctif** : clés par service appelant (identité dans l'en-tête signé + trousseau), timestamp signé avec fenêtre bornée et rejet hors tolérance, rotation planifiée (double signature pendant la fenêtre) ; supprimer les fallbacks compose (`${VAR:?}`).

### M-07 — Verrouillage PIN : ni passage en litige, ni journal des tentatives

- À la 5ᵉ erreur le code lève 423, sans ouvrir de litige ni notifier : `EscrowService.php:219-221`. La SPEC impose `disputed` motif `pin_verrouille` + notifications (`SPEC:46`, critère 5 `SPEC:175`) ; le cron délais ne prend le relais qu'après 24-48 h (`app/Console/Commands/VerifierDelaisEscrow.php:47-49`). (Divergence interne à la SPEC : son §6 ligne 66 évoque `refunded` pour la mission livreur — à arbitrer, le §4 fait foi ici.)
- Aucun journal d'audit des tentatives/transitions : les modèles du service sont `Transaction`, `Remboursement`, `Reversement`, `WebhookLog`, `Reconciliation` [vérifié par inventaire] ; la SPEC §12 (`SPEC:165-167`) exige une table append-only `(transaction_id, ancien_etat, nouvel_etat, acteur_id, rôle, ip, motif, date)` — absente. Seul `pin_attempts` (lui-même neutralisé par B-01) subsiste, sans acteur ni IP.
- **Correctif** : à l'atteinte du plafond (dans la transaction d'enregistrement de l'échec, cf. B-01), appeler `ouvrirLitige(..., 'pin_verrouille')` + notifications aux deux parties ; journal append-only des tentatives et transitions (IP hachée, jamais le PIN).

### M-08 — Appels HTTP dans les transactions PostgreSQL (libération PIN, remboursement)

- `verifierPin()` exécute `GeniusPayService::releaseFunds()` (HTTP, timeout 8 s `GeniusPayService.php:198-199`) **dans** la transaction verrouillée (`EscrowService.php:191,231`), puis `setArticleStatut()`/`completeOffre()` HTTP avant commit (`EscrowService.php:258-263`, timeouts `InternalApiClient.php:33-34`). Si un appel interne échoue après une libération distante réussie, le rollback local repasse en `held` et un rejeu retente la libération distante — la sûreté repose alors sur l'idempotence de `release` chez GeniusPay `[hypothèse — doc fournisseur à contrôler]` (affirmée en commentaire `GeniusPayService.php:183`, non vérifiée).
- Même motif pour le remboursement direct : création de la ligne puis HTTP GeniusPay dans la même transaction (`EscrowService.php:399,439-455`) ; une exception non-`ConnectionException` (seule attrapée, `GeniusPayService.php:245`) annule la trace d'idempotence locale.
- Le service sait faire autrement : `payerBeneficiaires()` documente et applique la saga sans HTTP en transaction (`EscrowService.php:598-609`). `verifierPin()` est incohérent avec ce patron maison.
- **Correctif** : aligner `verifierPin()`/`rembourser()` sur la saga du payout (intention committée → appel distant hors transaction → transition courte) ; traiter toute réponse incertaine en `inconnu` réconciliable, jamais en rollback d'un effet déjà émis.

### M-09 — Identification IP du limiteur PIN derrière le gateway : bucket global partagé, et contournement par le chemin interne

- L'emplacement escrow du gateway ne transmet pas l'IP client : ni `X-Real-IP` dans `backend/gateway/nginx.conf:389-399` (location `/api/v1/escrow/`), ni dans l'alias `:434-443` [vérifié] ; le service ne configure aucun proxy de confiance [vérifié : aucune occurrence `trustProxies`/`X-Real-IP` dans le service]. `$request->ip()` (`TransactionController.php:105`) vaut donc l'IP du conteneur gateway pour tous les clients : la clé `pin-verify|<sha256(ip)>` (`EscrowService.php:56-58`) devient un compteur **global** (5 échecs / 900 s, `config/services.php:83-84`) — déni de service PIN entre clients dès B-01 corrigé.
- Le chemin interne ne passe aucune IP : `InternalController.php:153` appelle `verifierPin()` sans le paramètre optionnel (`EscrowService.php:182-187` ⇒ limite IP sautée). Protégé par la signature interne, mais (cf. M-06) un signataire compromis brute-force sans compteur IP.
- **Correctif** : le gateway transmet `X-Real-IP` sur toutes les locations escrow **et** le service ne l'accepte que de proxies de confiance configurés (`trustProxies(at: ...)` du réseau Docker) ; clé composite `transaction|ip hachée` (+ compte) ; exiger l'IP (ou l'identité appelante journalisée) aussi sur le chemin interne.

---

## Mineurs

### m-01 — Branche « déjà libéré » de `verifierPin()` sans contrôle du PIN
`EscrowService.php:196-211` précède `checkPin()` (`:222`) : après libération, n'importe quel PIN (saisi par le vendeur authentifié de la transaction) renvoie un succès et rejoue les crédits wallet (idempotence supposée côté auth `[non vérifié dans ce périmètre]`). Correctif : vérifier le PIN avant la branche, ou répondre 409 « déjà libéré » sans effet ; test avec PIN faux après libération.

### m-02 — Anti-rejeu webhook optionnel, horodatage d'en-tête non signé, tolérance 0 autorisée
Horodatage facultatif (`WebhookController.php:62-68`, accepté si absent `GeniusPayService.php:158-160`) ; la source peut venir de l'en-tête `X-GeniusPay-Timestamp`, qui n'est **pas** couvert par le HMAC calculé sur le corps seul (`GeniusPayService.php:143`) — un rejeu capturé peut donc être « rafraîchi ». L'idempotence par événement borne l'impact. Tolérance : `max(0, ...)` (`GeniusPayService.php:176`, env `config/services.php:9`) laisse passer une tolérance 0. `[hypothèse — doc fournisseur à contrôler]` : GeniusPay signe-t-il un timestamp, et lequel ? Correctif : si le fournisseur signe un timestamp, l'exiger et le couvrir ; sinon documenter l'acceptation sans timestamp et borner la tolérance > 0 au démarrage.

### m-03 — Idempotence webhook : accusé concurrent avant effet, et 404 « consommé »
`insertOrIgnore` puis, si 0, réponse immédiate `idempotent: true` (`WebhookController.php:86-88`) : le doublon concurrent est acquitté alors que le premier traitement peut encore échouer (et supprimer sa trace, `:92-96`) — le fournisseur ne renverra plus. Inversement un 404 « transaction inconnue » (`:137-139,201,235`) conserve la trace : un rejeu après création de la transaction répondra `idempotent` sans jamais traiter. Correctif : états de log (`received/processing/done/failed`), acquittement idempotent seulement sur `done`.

### m-04 — Divulgation par les messages et les logs de corps tiers
Retour direct des messages métier au client (`TransactionController.php:110,160-162,177-179`), dont le compteur restant (`EscrowService.php:228` : « (%d/%d tentatives) ») — oracle utile au brute-forceur. Corps de réponse fournisseur journalisés (`GeniusPayService.php:105,449`, `BrevoNotificationService.php:62`). Correctif : messages externes génériques, logs limités à statut+référence+identifiant de corrélation.

### m-05 — Montants manipulés en flottants malgré la SPEC « jamais de flottant »
Casts `(float)` au checkout (`PaymentController.php:55,66,115`), paramètres `float` (`EscrowService.php:381`), calculs `round(...,2)` (`EscrowService.php:387,356`), conversion centimes par double arrondi (`GeniusPayService.php:47-50`, `InternalApiClient.php:107-110`). Mitigation réelle (centimes entiers aux frontières, `NUMERIC(12,2)` en base) mais écart à `SPEC:106-127`. Correctif cible : entiers en centimes de bout en bout, parsing décimal validé à l'entrée.

### m-06 — Bornes de validation absentes (surcharge/500 auto-infligés)
Aucun maximum sur `livraison_fcfa` (`app/Http/Requests/InitPaymentRequest.php:27`), sur `montant` du checkout interne (`InternalController.php:40`), sur `montant` admin (`app/Http/Requests/EscrowRefundRequest.php:28`, plafonné seulement par le contrôle métier `EscrowService.php:430`). `reference` interne sans longueur (`InternalController.php:39`) alors que la colonne clé fait 64 (`..._add_idempotency_key...php:13`) ⇒ erreur Postgres. Taille du corps webhook bornée uniquement par le gateway (10 Mo, `nginx.conf:97`). Correctif : maxima alignés sur `NUMERIC(12,2)`, `max:64` + pattern pour les clés/références.

### m-07 — `article_url` d'e-mail sans validation de schéma
`InternalController.php:92` n'exige que `string|max:500` ; l'URL est échappée HTML mais pas filtrée par schéma avant `href` (`BrevoNotificationService.php:136`) ⇒ `javascript:`/`data:` possibles dans l'e-mail (appelant interne signé, donc risque contenu). Correctif : URL `https` ou chemin relatif uniquement.

### m-08 — CORS de développement livré tel quel
`config/cors.php:14-32` : origines localhost par motif regex (tout port) + `supports_credentials: true` + en-têtes `*`. Le service étant derrière le gateway en JWT d'en-tête, l'impact est borné ; toute exposition directe aggraverait. Correctif : origines exactes par environnement, suppression du motif localhost hors dev.

### m-09 — Rôle `livreur` : pas de 403 global sur les routes escrow
La SPEC exige 403 sur toutes les routes escrow (`SPEC:55`). Seuls `verify-pin` (`TransactionController.php:98`) et le release interne (`InternalController.php:148`) le refusent explicitement ; `index` renvoie une liste vide pour un livreur (`app/Services/TransactionConsultationService.php:37-40`), `checkout` ne contrôle aucun rôle (`PaymentController.php:22-26`). Aucune fuite de PIN constatée (projection sans `pin_hash`, `Transaction.php:25` et `TransactionConsultationService.php:18-22`), d'où Mineur. Correctif : refus 403 du rôle `livreur` en amont sur le groupe de routes escrow.

### m-10 — Attribution d'audit falsifiable (`acteur_id` du corps préféré à l'identité gateway)
`TransactionController.php:184-192` prend `acteur_id` du corps avant `X-User-Id` ; idem côté interne (`InternalController.php:222,255`). Un administrateur (ou tout service signataire) peut fausser la piste d'audit des remboursements/reversements. Correctif : ignorer le champ, dériver l'acteur de l'identité authentifiée/signée.

### m-11 — Gabarits Docker : secrets de développement courts montés comme `.env` réel
`.env.docker` est monté en `.env` lecture seule du service et du worker (`docker-compose.yml:136,187`). Audité en masqué [vérifié] : `GENIUSPAY_WEBHOOK_SECRET` présent (10 caractères), `DJASSA_INTERNAL_SIGNING_KEY` présent (15 caractères), `DB_PASSWORD` présent, `APP_KEY` présent et **identique à la fixture nulle publique** de test (`phpunit.xml:11`, valeur non reproduite). Le fichier n'est pas suivi par Git (seul `.env.example` l'est ; `.env.docker` ignoré par la racine `.gitignore:26`) [vérifié] — mais tout environnement construit depuis ce compose hérite de ces défauts. Les `APP_KEY` des 5 `.env.docker` comptent 2 valeurs distinctes (l'escrow, nulle, distincte ; les 4 autres services partagent la même) [comptage masqué]. À l'inverse `.env.example` est conforme : toutes les variables sensibles y sont vides (`services/escrow-payment-service/.env.example:3,12,14-16,41,44,49`) [vérifié]. Correctif : gabarit explicitement « dev seulement », `${VAR:?}` sans défaut en compose, rotation immédiate si ces valeurs ont quitté le poste de développement.

---

## Conforme vérifié

- **C-01 — Ordre webhook et HMAC.** Corps brut → HMAC-SHA256 → rejet 401 générique si signature absente/invalide, comparaison `hash_equals`, avant tout décodage/traitement : `WebhookController.php:50-57`, `GeniusPayService.php:139-145`. Secret absent ⇒ refus hors mock (`GeniusPayService.php:126-137`) ; mock cantonné à `local`/`testing` (`GeniusPayService.php:30-37`) — le findings B5 de `AUDIT_APPLICATION.md:97-101` est corrigé dans le code lu ; le findings B9 (recherche floue) l'est aussi (`WebhookController.php:382-396`, références exactes + regex ancrée UUID).
- **C-02 — Idempotence webhook durable.** Index uniques `(fournisseur, reference, event_id)` et `(reference, payload_hash)` (`2026_11_22_000001_create_webhooks_logs_table.php:22-23`), journal inséré avant effets (`WebhookController.php:78-88`) ; rejeu testé (`tests/Feature/GeniusPayWebhookTest.php:42-51`).
- **C-03 — Sémantique PIN « main propre » conforme à la décision projet.** Détenteur = acheteur (notification à l'acheteur seul, `WebhookController.php:163-169`), saisie réservée au vendeur de la transaction (`app/Http/Requests/VerifyPinRequest.php:13`, `EscrowService.php:193-195`), livreur refusé (`TransactionController.php:98`), génération CSPRNG (`EscrowService.php:28-31` : `random_int`), bcrypt+pepper en vérification fail-closed (`EscrowService.php:45-53`), `pin_hash` jamais sérialisé (`Transaction.php:25`, `app/Http/Resources/TransactionResource.php:20-21`), aucun PIN dans les événements Redis (`EscrowService.php:83-91`). Le mode `livreur` (saisie acheteur) de la SPEC §2 n'est pas implémenté (aucune occurrence `mode_remise` [vérifié]) — cohérent avec la décision « saisie vendeur » à auditer ici ; la documentation de route le contredit encore (`routes/api-gateway.routes.json:279` dit « acheteur »).
- **C-04 — Transitions terminales jamais écrasées (séquentiel).** `failed` après `held`, `completed` après `failed`, payout contradictoires ignorés : gardes `EscrowService.php:67-69,931-938`, `WebhookController.php:249-270`, tests `WebhookFiabiliteTest.php:180-223`.
- **C-05 — Verrous sur les mouvements d'argent.** `lockForUpdate` sur remboursement, payout, remise, litige, reversement webhook (`EscrowService.php:120,156,401,541,574,633,678,795` ; `WebhookController.php:247`), verrou consultatif trésorerie (`EscrowService.php:423`), index partiel anti-double-reversement (`2026_12_05_000002_create_remboursements_and_reversements_tables.php:65-68`), clés uniques remboursement/reversement (`:26,44`).
- **C-06 — Signature interne (comparaison) correcte.** `hash_equals`, clé absente ⇒ refus (`InternalController.php:24-30`, `InternalApiClient.php:22-24`), timeouts stricts 3 s/8 s sur tous les appels sortants (`InternalApiClient.php:33-34`, `GeniusPayService.php:86-87,198-199,238-239,277-278`).
- **C-07 — Exposition gateway.** JWT `auth_request` + écrasement `X-User-Id`/`X-User-Role` sur `/api/v1/escrow/` (`nginx.conf:389-399`) ; webhook en location exacte sans JWT avec en-têtes identité vidés (`nginx.conf:402-409,424-431`) ; `/internal/*` interdit depuis l'extérieur (`nginx.conf:446`), serveur interne 8081 non publié (`nginx.conf:53-62`) ; zones de rate limiting dédiées (`nginx.conf:5-10,390,403`). Carte des routes cohérente (`routes/api-gateway.routes.json:251-371`). Aucun `ports:` pour le service escrow dans `docker-compose.yml:131-154` [vérifié].
- **C-08 — Mouvements admin bornés.** `authorize` rôle admin sur refund/payout (`EscrowRefundRequest.php:14-18`, `EscrowPayoutRequest.php:16-20`) ; `Idempotency-Key` obligatoire (requêtes `:36`/`:32`, internes `InternalController.php:215-216,246-247`) ; montant du reversement jamais fourni par l'appelant, recalculé de la répartition (`EscrowPayoutRequest.php:10-13`, `EscrowService.php:639-643`) ; numéros Mobile Money validés et masqués (`app/Rules/MobileMoneyIvoirien.php:37-46`, stockage `destination` masquée `EscrowService.php:700,915-921`).
- **C-09 — Pas d'injection constatée.** Eloquent paramétré partout ; `whereRaw` à paramètres liés (`app/Console/Commands/VerifierDelaisEscrow.php:141,147`), `pg_advisory_xact_lock(?)` lié (`EscrowService.php:423`) [vérifié].
- **C-10 — Délais sans libération automatique.** Le cron passe en litige, jamais en libération (`VerifierDelaisEscrow.php:14-25,89` ; planification `bootstrap/app.php:31`) ; la réconciliation ne déclenche aucun mouvement d'argent (`ReconcilierEscrow.php:23-26,194-233`), consultation distante sans URL inventée (`GeniusPayService.php:330-339`).
- **C-11 — Argent en base.** `NUMERIC(12,2)` (`2026_11_22_000000_create_transactions_table.php:21-22`), casts `decimal:2` (`Transaction.php:30-35`), aucune colonne `float`/`double` en migration [vérifié].
- **C-12 — Indisponibilité sans 500 en consultation.** `TransactionController.php:63-67,80-88` répond 503 explicite (SPEC critère 10) ; reçu PDF protégé par appartenance (`TransactionController.php:119-124`) avec échappement HTML (`app/Services/ReceiptService.php:14-18`) ; `.env.example` sans aucun secret non vide (cf. m-11).

## Non vérifié

- **Contrat GeniusPay réel** `[hypothèse — doc fournisseur à contrôler]` : nom/format de l'en-tête de signature, présence et couverture d'un timestamp, sémantique `amount` (centimes) et `currency`, vocabulaires d'événements (`WebhookController.php:36-37,315-335`), endpoints et garanties d'idempotence de `release`/`refund`/`payout`, sémantique 5xx = `inconnu` (`GeniusPayService.php:437-458`). Les tests du dépôt sont auto-cohérents (fakes) et ne prouvent pas le contrat marchand.
- **Ledger auth** : la déduplication des crédits/débits wallet par clé d'idempotence (`InternalApiClient.php:78-104`) est supposée ; le service auth est hors périmètre.
- **Runtime réel** : valeurs effectives de `APP_ENV`, `CACHE_STORE`, longueurs de secrets et exposition réseau en production ne sont pas observables depuis le dépôt ; aucune commande d'exécution (tests, scan) n'a été lancée dans ce diagnostic.
- **Clients web/mobile** : l'affichage du PIN à l'acheteur et la saisie vendeur côté front ne sont pas dans le périmètre lu.

## Référence croisée avec les audits antérieurs

`AUDIT_APPLICATION.md` (2026-11-21, monolithe `backend-laravel/` aujourd'hui retiré) : **B5** (mock/webhook non signés en production) est corrigé dans le code du service lu (C-01) ; **B9** (recherche floue) est corrigé (`WebhookController.php:382-396`). **B1/W3/M4** (octroi Pro sans paiement, simulation côté client) relèvent d'autres services/fronts, hors de ce périmètre — non ré-audités ici. La checklist `security/checklists/OWASP_TOP10_DJASSA.md:30-36` (HMAC, idempotence, PIN 5 tentatives) est satisfaite sur le papier sauf pour le compteur PIN (B-01), qui rend l'item « 5 tentatives » fictif en production.
