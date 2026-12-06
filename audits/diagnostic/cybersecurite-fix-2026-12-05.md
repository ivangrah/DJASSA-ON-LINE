# Remédiation sécurité round 1 — 2026-12-05 (boucles 1-2)

Périmètre strict respecté : `.gitignore` racine, index Git (retrait du cache uniquement),
`services/auth-subscription-service/routes/api.php`, gardes de démarrage escrow/auth
(`AppServiceProvider`). Aucun commit/push. Aucune valeur de secret dans ce rapport
(noms + présent/vide, égalités booléennes internes seulement).
Glossaire cherché avant (« remédiation env.docker throttle boot guard secrets ») : aucun résultat.

## Boucle 1 — corrections

### 1. `.env.docker` retirés du suivi Git

Avant : `git ls-files | grep env` listait les 5 `services/*/.env.docker` (+ 5 `.env.example`) ;
`.gitignore:25` ne contenait que `.env`.

Actions : patron `.env.docker` ajouté au `.gitignore` racine (`:26`, section « Env & secrets »),
puis `git rm --cached` sur les 5 fichiers (rc=0, 5 retraits).

Après :
- `git ls-files | grep -E "services/.*\.env"` ne liste plus que les 5 `.env.example`.
- `git check-ignore -v services/escrow-payment-service/.env.docker` → `.gitignore:26:.env.docker` (rc=0).
- Fichiers locaux intacts : les 5 `.env.docker` existent toujours sur disque, contenu inchangé
  (égalité de hash interne avant/après = True ×5) ; les conteneurs en marche ne sont pas affectés.

Décision chef documentée : **rotation des valeurs ayant transité par Git différée** (les anciennes
valeurs présentes dans l'historique — `APP_KEY` partagée, défauts dev — restent compromises au sens
strict si réutilisées hors dev local ; les rotater invaliderait les sessions locales). Le retrait du
suivi + gitignore est le correctif immédiat de ce round ; la rotation reste due avant tout usage prod.

### 2. Rate limiting auth (10/min)

Avant : `routes/api.php:17-19` sans throttle, aucun `RateLimiter::for` service.

Après : `register`, `login`, `google` en `->middleware('throttle:10,1')` (`routes/api.php:17-19`),
même style chaîné que les routes livreur du même fichier (`:63+`).
Preuve route en conteneur : `route:list -v` affiche
`Illuminate\Routing\Middleware\ThrottleRequests:10,1` sur login, register et google.

Tests : `AuthFlowTest|EmailVerificationTest` → **OK (11 tests, 37 assertions)**.

Preuve comportementale : rafale HTTP réelle via la gateway locale (e-mail factice, aucun compte
réel touché), 20 requêtes en 3,1 s → 401 ×20, **pas de 429**. Cause racine prouvée en lecture seule :
en dev Docker, `CACHE_STORE=array` (auth `.env.docker` / `.env` monté comme `.env` du conteneur) —
le store array est reset à chaque requête sous `php artisan serve`, le compteur ne peut donc pas
s'accumuler entre requêtes. Preuve du mécanisme en un processus (bootstrap Laravel en conteneur,
limiteur seul, aucun compte) : 11 hits → `TOO_MANY=true attempts=11` (rc=0).
Résiduel hors périmètre : passer les envs réels en `CACHE_STORE=redis|database` (fichiers d'env,
non listés ce round) — en prod avec un store persistant, le throttle s'appliquera entre requêtes.

### 3. Boot guards ≥32 en production

Escrow — avant : garde ≥32 sur webhook+signing seulement (`AppServiceProvider.php:63-86`).
Après : `PIN_PEPPER` ajouté à la même liste, même style (`:66`), config
`services.security.pin_pepper` (`config/services.php:82`).
Tests : `StartupSecretCheckTest` → **OK (5 tests, 7 assertions)**, avec un pepper de test ≥32
fourni en env ; le test « passe en production » passe aussi sans cet env parce que le `.env`
local escrow contient un `PIN_PEPPER` présent de longueur ≥32 (booléen interne). Fragilité
résiduelle : en CI propre sans `.env`, ce test échouerait — la fixture doit définir
`pin_pepper` ≥32 explicitement (fichier de test hors périmètre de ce round, à corriger en lot tests).

Auth — avant : présence seule du signing en production (`AppServiceProvider.php:39-41`).
Après : boucle production ≥32 sur `DJASSA_INTERNAL_SIGNING_KEY` et `OTP_PEPPER`
(`config('brevo.otp_pepper')`, défini `config/brevo.php:23`), exception explicite nommant la
variable sans valeur (`:39-49`). Pattern identique à l'existant, branche production uniquement :
les tests (env testing) ne sont pas affectés — vérifié par la suite auth ci-dessus (11/11 verte).

## Boucle 2 — nouveau diagnostic du périmètre

Relecture après corrections (`git ls-files`, grep throttle/gardes, `git status` du périmètre) :

- `git ls-files` services : uniquement les 5 `.env.example` (sensibles vidés, vérifié au diagnostic).
- Throttle présent sur register/login/google (`routes/api.php:17-19`) ; gardes présentes
  (escrow `PIN_PEPPER:66`, auth `strlen < 32:45-46`).
- `git status` périmètre : `.gitignore` modifié, 4 fichiers modifiés (routes + 2 providers),
  5 `.env.docker` en suppression stagée (index uniquement) — cohérent avec les corrections.

Résiduel corrigeable dans le périmètre strict : **aucun** sans dépasser la liste du chef.
Points examinés et volontairement non étendus ce round :

- `email/verify/send|check` (`routes/api.php:21-22`) sans throttle route : déjà bornés côté
  service (cooldown 60 s à l'envoi, `EmailVerificationService.php:45,55-56` ; 5 tentatives sur
  vérification) — extension possible en lot dédié, pas un oubli du round 1.
- `CACHE_STORE=array` dev (voir boucle 1 §2) : fichiers d'env hors périmètre.
- Fixture `pin_pepper` du test escrow : tests hors périmètre.

## Différés documentés (décisions chef, non implémentés)

- **Timestamp webhook obligatoire** : format fournisseur non confirmé [hypothèse — doc GeniusPay
  à contrôler] ; l'anti-rejeu actuel (si fourni + tolérance) et l'idempotence durable restent en place.
- **Comparaison de devise** : champ devise du payload non confirmé ; montant seul comparé si présent.
- **Policies Laravel** : refonte d'autorisation (aujourd'hui contrôles inline) = lot dédié.
- **CI bloquante** : relève du déploiement (`.github` absent, script d'audit actuel non bloquant).
- **Rotation des valeurs ayant transité par Git** (`.env.docker`) : différée sur décision chef
  (invaliderait les sessions locales) ; à exécuter avant tout usage prod de ces valeurs.

## Preuves (commandes → résultats)

| Vérification | Résultat |
|---|---|
| `git rm --cached` (5× `.env.docker`) | rc=0 ; fichiers sur disque intacts (contenu inchangé ×5) |
| `git ls-files \| grep env` après | 0 `.env.docker` ; seuls `.env.example` (+ exemples de skills préexistants) |
| `git check-ignore -v` (escrow `.env.docker`) | `.gitignore:26:.env.docker`, rc=0 |
| `route:list -v` (conteneur auth) | `ThrottleRequests:10,1` sur register, login, google |
| `phpunit --filter StartupSecretCheckTest` (escrow) | OK (5 tests, 7 assertions) |
| `phpunit --filter AuthFlowTest\|EmailVerificationTest` (auth) | OK (11 tests, 37 assertions) |
| Rafale login factice via gateway (20 req.) | 401 ×20 en 3,1 s — cause : `CACHE_STORE=array` dev (documenté) |
| Limiteur en processus (bootstrap conteneur) | `TOO_MANY=true attempts=11`, rc=0 |

Aucun commit, aucun push. Index : suppressions `.env.docker` stagées, modifications non stagées.
