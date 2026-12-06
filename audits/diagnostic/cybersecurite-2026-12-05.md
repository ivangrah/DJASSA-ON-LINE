# Diagnostic cybersécurité 2026-12-05 — Djassa Online (lecture seule)

Périmètre : skill `security-escrow-audit`, section sécurité PIN/séquestre d'`AGENTS.md`,
checklist `security/checklists/OWASP_TOP10_DJASSA.md`. Aucune modification, aucun test
intrusif, aucune valeur de secret affichée (noms + présent/vide uniquement).
Glossaire cherché avant (« diagnostic sécurité secrets PIN webhooks », domaine securite) : aucun résultat.

## Constats par gravité

| Gravité | Constat | Preuve (fichier:ligne) | Risque réel | Correctif proposé | Test à ajouter |
|---|---|---|---|---|---|
| Élevée | Les 5 `.env.docker` sont **suivis par Git** avec des sensibles présents : `APP_KEY` (valeur unique partagée, égale aux `.env` locaux), `DB_PASSWORD`, `DJASSA_INTERNAL_SIGNING_KEY`, et escrow `GENIUSPAY_WEBHOOK_SECRET` ; compose les monte comme `.env` des conteneurs | `services/*/.env.docker` (`APP_KEY` auth:26, catalog:18, escrow:3, notification:22, troc:19 — présents) ; `docker-compose.yml:68,90,112,134,157` (montage `.env.docker:/repo/.../.env:ro`) | La clé Laravel dev partagée est dans l'historique (ajouts présents dès 2026-11-22) ; si elle a servi hors dev, chiffrement/session compromis ; les défauts deviennent l'env effectif sans `.env` réel | Vider les sensibles des `.env.docker` (lot séparé), générer les `.env` locaux via `scripts/gen-env.sh` ; rotation `APP_KEY` si réutilisée hors poste dev | Audit pré-commit masqué : 0 sensible présent dans les gabarits suivis |
| Élevée | Rate limiting register/login/google : **pas le 10/min annoncé au niveau service**, et gateway en zone large | `services/auth-subscription-service/routes/api.php:17-19` (routes sans throttle) ; `backend/gateway/nginx.conf:112-113` (location auth en zone `djassa_api` 60/min burst 30) ; zone `djassa_auth` 10/min (`nginx.conf:5`) appliquée seulement à l'escrow (`:308`) | Brute-force login/register jusqu'à 60/min/IP via la gateway ; accès direct au service (réseau Docker) sans aucun throttle service | Throttle Laravel dédié sur register/login/google/email-verify (10/min) **et** zone gateway `djassa_auth` sur la location auth (`nginx.conf:112`) | Test Feature : 11e requête login/min → 429 |
| Moyenne | Garde-fous démarrage hétérogènes : ≥32 caractères seulement pour webhook+signing escrow ; `PIN_PEPPER` absent de la liste ; auth vérifie seulement la présence du signing ; autres services sans garde trouvé | escrow `AppServiceProvider.php:54-61` (clés non vides), `:63-86` (≥32 webhook/signing) ; auth `AppServiceProvider.php:39-40` (présence seule) ; aucun hit dans catalog/troc/notification | Un pepper court ou absent démarre en prod : verify PIN refuse tout (fail-closed, disponibilité), OTP lève une erreur à l'usage (`EmailVerificationService.php:26-28`) plutôt qu'au boot | Boot guard uniforme prod : présence + ≥32 pour `PIN_PEPPER`, `OTP_PEPPER`, signing, webhook, `APP_KEY` présente, dans les 5 services | Test de démarrage prod simulé : secret court → exception au boot |
| Moyenne | Anti-rejeu webhook **conditionnel** : timestamp absent accepté ; tolérance configurable à 0 possible | `GeniusPayService.php:157-159` (absent ⇒ accepté), `:175` (`max(0, ...)` défaut 300) ; `WebhookController.php:62-68` (contrôle seulement si fourni) | Rejeu d'un webhook capturé sans timestamp bloqué uniquement par l'idempotence (qui tient) ; tolérance 0 = fenêtre infinie | Si le fournisseur signe un timestamp [hypothèse — doc GeniusPay à contrôler] : l'exiger ; borner la config (`max(60, ...)`) ; sinon documenter le choix | Test : timestamp hors tolérance → 401 ; tolérance 0 refusée au boot |
| Moyenne | Historique Git : `DB_PASSWORD` présent dans les `.env.example` depuis 2026-11-22 (vidé le 2026-12-05, commit `46494b5`), `APP_KEY` présente toujours actuelle | Historique masqué : ajouts `DB_PASSWORD` présents ×5 (ex. `b4ee460` 2026-11-22), vidés ×5 le 2026-12-05 ; `APP_KEY` présents ×5 dès 2026-11-22 | Les anciennes valeurs restent dans l'historique : compromises si réutilisées (mdp DB local, clé Laravel) | Rotation des valeurs ayant vécu en Git si réutilisées hors dev ; nettoyage des `.env.docker` actuels | Scan d'historique par noms de variables avant chaque push (procédure Lot 1) |
| Moyenne | Aucune classe Policy dans les services ; autorisation inline dans les contrôleurs ; `OffreTrocPolicy` (checklist B4) introuvable | Aucun fichier `*Policy.php` sous `services/*/app` ; contrôles inline : `TransactionController.php:89,96-97,175,180` ; `EnsureAdmin` présent seulement auth/catalog (`app/Http/Middleware/EnsureAdmin.php`) | Régression silencieuse possible à chaque nouveau contrôleur si le check est oublié (pas de point central testé) | Extraire des Policies Laravel par ressource (transaction, boutique, offre) + tests 403 par rôle | Tests Feature 403 : acheteur/vendeur tiers, livreur sur PIN, non-admin sur /admin |
| Moyenne | Pas de CI : `.github` absent ; le script d'audit local ne bloque jamais (`|| true`) | `.github` absent ; `security/scripts/run-security-audit.sh:17,25` (`composer audit \|\| true`, `npm audit \|\| true`) | Audits dépendances/semgrep jamais exécutés automatiquement avant merge | Job CI « security » bloquant (voir proposition formation 2026-12-05 P3) | CI rouge sur finding semgrep/audit critique |
| Faible | Conversions flottantes aux frontières argent (base en `decimal(12,2)` partout) | `GeniusPayService.php:47-50` (`fcfaVersCentimes(float)`, double arrondi documenté), `:55-58`, `WebhookController.php:450,167`, `AdminBoutiqueController.php` casts `(float)` affichage | Écart d'arrondi possible sur grands montants ; écart à la règle « jamais de float » | Conversions en entiers centimes (string/decimal → int) aux frontières | Tests de conversion sur montants limites (x,005) |
| Faible | Devise non comparée sur webhook (montant comparé seulement si présent) | `WebhookController.php:440-452` (`montantCoherent`, amount en centimes vs `montant_total`) ; aucun champ devise dans le contrôleur | Un payload dans une autre devise avec le même montant numérique passerait [hypothèse : champ devise GeniusPay non vérifié] | Comparer la devise si le fournisseur l'expose ; sinon l'activer explicitement dans la doc d'intégration | Test webhook devise incohérente → ignoré |
| Faible | `pin_attempts` exposé dans la ressource transaction | `TransactionResource.php:20` (`pin_attempts`), `:21` (`pin_visible: false`) | Fuite d'information mineure (compteur visible par les parties) ; aucun PIN/`pin_hash` exposé (vérifié) | Exposer seulement aux parties/admin si besoin métier | Test de contrat schéma : aucun champ pin/hash |
| Faible | Clé interne manquante ⇒ exception (500 probable) au lieu d'un refus générique | `InternalController.php:20-27` (`verifyInternalSignature`, `throw new RuntimeException` si clé vide ; sinon `hash_equals` + 401) | Erreur interne exposée en cas de mauvaise config, au lieu d'un 401 propre | Retourner 401 générique aussi pour clé absente (et alerter) | Test appel interne sans clé configurée → 401 |

Faux positifs écartés après lecture : `User.php:34` (cast `'password' => 'hashed'`, modèle
`User.php:30-36`), `AUTH_PASSWORD_BROKER` (nom de broker Laravel par défaut,
`config/auth.php:18` dans les services), `GOOGLE_TOKENINFO_URL` présent dans les gabarits
(URL publique, pas un secret).

## Robustesses vérifiées (preuves)

**Secrets.** Aucun vrai `.env` suivi ni ajouté dans l'historique (diff-filter=A : 0) ;
`.env` locaux des 5 services ignorés (`services/*/.gitignore:1`, `git check-ignore` vert).
`.env.example` nettoyés : `DB_PASSWORD` vide ×5, `PIN_PEPPER` vide (`escrow/.env.example:42`),
`OTP_PEPPER` vide (`auth/.env.example:32`). Scan masqué du code versionné
(195 fichiers services/gateway) : aucune clé privée/token/JWT/URL avec mot de passe ;
aucun fallback littéral sensible (hors faux positifs ci-dessus).
`scripts/gen-env.sh:29-34` génère les sensibles en `openssl rand -hex 32`
(≥32 caractères), `:19` n'affiche que les noms.

**PIN / séquestre.** bcrypt+pepper au mint comme au verify
(`EscrowService.php:33-38,45-53`), repli sans pepper **supprimé** : pepper vide ⇒
`checkPin` refuse toujours (`:48-50`). Limitation par transaction (`pin_attempts`,
seuil `PIN_MAX_TENTATIVES`, blocage 423 : `:219-228`) **et** par IP (`:184-186` rejet
429, `:224-225` hit decay 900s par défaut, clé IP hachée `:55-59`), le tout sous
`lockForUpdate` (`:191`). Seul le vendeur valide (`:193-195`), statut `held` exigé
(`:212`), remise confirmée exigée si requise (`:216-218`) ; livreur jamais autorisé au
PIN : 403 (`TransactionController.php:96-97`, `InternalController.php:110`).
Aucun PIN dans les logs (grep `Log::` + `$pin` : aucun hit), aucun `pin_hash` dans la
ressource (`TransactionResource.php:8-31`). Délai sans PIN ⇒ litige **sans jamais
libérer** : `ouvrirLitige` (`EscrowService.php:145-165`), commande
`VerifierDelaisEscrow.php:47-49,89`, planifiée horaire (`bootstrap/app.php:26-31`).

**Webhooks.** Ordre vérifié dans le code : corps brut (`WebhookController.php:50`) →
HMAC-SHA256 `hash_equals` avant traitement (`:51-55`, `GeniusPayService.php:142-144`),
secret absent refusé hors mock local/testing (`:125-136`, mock borné `:30-37`) →
timestamp si fourni (`WebhookController.php:62-68`) → journal d'idempotence **avant**
effets (`:78-91`, suppression du journal si échec pour permettre le rejeu `:92-96`) →
montant comparé si présent (`:142-148,440-452`) → état terminal jamais rouvert, même
désordonné (`:250,269`). Signature interne inter-services `hash_equals` sur
méthode+chemin+corps brut (`InternalController.php:20-32`).

**Machine d'états et montants.** Transitions applicatives fermées
(`Transaction.php:62-74` : terminales sans issue, `disputed → released|refunded`
seulement), verrous de ligne sur les mouvements. En base : CHECK sur les valeurs de
statut (`..._create_transactions_table.php:34`, `disputed` ajouté le 2026-11-24),
`montant >= 0` (`:33`), `pin_attempts <= 5` (`:35`), parties distinctes (`:36`) —
pas de contrainte DB sur les **paires** de transition (d'où la gravité faible, pas élevée).
Montants `decimal(12,2)` dans toutes les migrations vérifiées (`:21-22` et tables
financières 2026-12-05), aucun `float`/`double` en DDL.

**Auth / accès.** OTP e-mail : code jamais stocké en clair, HMAC pepper fail-closed
(`EmailVerificationService.php:14,23-30`), comparaison `hash_equals` (`:142`),
expiration 10 min (`:92`), 5 tentatives puis 429 (`:111,134-148`).
`X-User-Id/Role` : la gateway vide les headers clients sur les locations publiques
(`nginx.conf:70-71` et suivants) puis injecte ceux de l'`auth_request` JWT
(`:127-128` et suivants) ; les ports des services ne sont pas publiés (seuls
PostgreSQL `5433`, Redis `6380`, PgBouncer `6432`, gateway `8080` le sont,
`docker-compose.yml:15-55`). Escrow indisponible ≠ 500 admin : finances catalogue
en `Http::pool` avec repli tableau vide (`AdminBoutiqueController.php:41-54`),
timeouts stricts 3s/8s (`AdminFinancialClient.php:21-24`), mission livreur admin
répond 503 structuré (`AdminLivreurMissionController.php:36`).

**Dépendances (sans réseau).** `composer.lock` présent dans les 5 services,
`frontend/web/package-lock.json` présent. Audit existant : `security/scripts/run-security-audit.sh`
(composer audit par service, npm audit, semgrep — mais `|| true`, non bloquant) et
règles Semgrep locales `security/semgrep/djassa-rules.yml` (3 règles).

## NON VÉRIFIÉ

- **Runtime réel** : aucun test intrusif ni requête live (stack annoncée active, mais
  rate limiting, JWT `auth_request`, CHECK en base appliquées et comportement mock en
  `testing` non exercés) — lecture de code uniquement, dérive code↔base possible.
- **Format réel GeniusPay** : présence d'un timestamp **signé** et d'un champ devise
  dans les payloads = [hypothèse — documentation fournisseur à contrôler] ; non
  vérifiable sans données du dépôt envoyées en ligne (interdit).
- **Valeur des secrets locaux/prod** des `.env` ignorés : présence/égalité seulement ;
  impossible de prouver qu'une valeur locale n'est pas un secret de production réutilisé.
- **Couverture des tests** : ni PHPUnit ni Semgrep relancés dans ce diagnostic
  (lecture seule stricte) — les tests cités dans le code n'ont pas été exécutés ici.
- **Advisories dépendances** : aucun audit réseau (interdit/lourd) ; seuls locks et
  scripts présents ont été inventoriés.
- **Hors périmètre lu en détail** : client mobile/web (saisie PIN, boutons simuler),
  TLS/mTLS effectif gateway↔services, sauvegardes/restauration PostgreSQL, vérification
  `id_token` Google côté auth au-delà des routes repérées.
- **Historique borné** : ajouts de lignes sensibles dans les gabarits des services
  (toutes branches) par noms de variables ; pas de scan exhaustif de tout l'historique
  ni des binaires/artefacts vidéo.
