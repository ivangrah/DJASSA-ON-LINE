# ADR 0003 — Administration de l'application mobile : back-office web uniquement, jamais dans l'app publique

- **Statut :** acceptée (décision de l'utilisateur du 2026-12-06)
- **Date :** 2026-12-06

## Contexte

L'instantané de référence au moment de la rédaction est daté et borné : branche `main` @ `1cfdd19`, arbre de travail non committé (lots antérieurs et redesign mobile en cours). Les références `fichier:ligne` ci-dessous décrivent cet état de l'arbre de travail, vérifié par lectures du code le 2026-12-06 — elles ne prétendent pas décrire un état committé.

**Existant vérifié dans le dépôt :**

- **Application mobile sans aucun écran d'administration.** Une recherche « admin » sur `frontend/mobile/src` ne renvoie aucune occurrence (vérifié le 2026-12-06). La navigation mobile n'enregistre que les écrans utilisateur (`MainTabs`, `Article`, `Thread`, `ProDashboard`, `Auth`) et les écrans d'erreur — aucun écran admin (`frontend/mobile/src/navigation/RootNavigator.js:160-169`).
- **Back-office web sous `/admin`.** Six pages sont routées derrière la garde `AdminRoute` : dashboard, litiges, boutiques, utilisateurs, securite, publicites (`frontend/web/src/App.jsx:90-101`, imports paresseux `:30-35`). La garde exige un utilisateur authentifié de rôle `admin`, sinon redirection vers `/login`, `/dashboard` ou `/dashboard-pro` (`frontend/web/src/components/RouteGuards.jsx:94-111`).
- **API d'administration côté client web.** `frontend/web/src/lib/adminApi.js:3` la décrit comme « gateway :8080, role admin vérifié côté backend » ; elle expose notamment utilisateurs, offres, boutiques, campagnes, publicités, un endpoint d'audit (`:12`) et un endpoint de maintenance (`:13-14`).
- **Rôles étanches et gateway.** Trois rôles seulement : `particulier | vendeur_pro | admin`, le gateway validant le JWT puis injectant `X-User-Id` / `X-User-Role` vérifiés, jamais ceux du client (`AGENTS.md:45`). Le pattern `auth_request /_validate` puis injection des en-têtes vérifiés est répété dans la configuration nginx (exemple : `backend/gateway/nginx.conf:187-193`).
- **Service escrow séparé.** Les clés GeniusPay et le PIN haché sont confinés dans `escrow-payment-service` + `djassa_escrow_db` (`AGENTS.md:46`) : par construction, l'administration ne voit jamais le PIN.
- **Journal d'audit déjà en place, mais sans garantie append-only.** Le service d'audit écrit par création simple (`services/auth-subscription-service/app/Services/AuditService.php:17-24`) dans un modèle Eloquent ordinaire (`timestamps = false`, `fillable` incluant `created_at`, `services/auth-subscription-service/app/Models/AuditLog.php:9-13`). Plusieurs actions admin sont consignées (`admin.user_created`, `admin.user_updated`, `admin.user_deleted`, `admin.password_reset`, `admin.profile_updated`, `admin.maintenance_toggle` dans `services/auth-subscription-service/app/Http/Controllers/AdminController.php:57,71,82,93,118,134` ; offres dans `AdminOffreController.php:40,49,58`), et le journal se lit de façon paginée (`AdminController.php:147-156`). Aucune interdiction d'`UPDATE`/`DELETE` n'a été lue dans le modèle ni le service.
- **Pages d'erreurs mobiles récentes.** Cinq écrans d'erreur sont enregistrés (`NotFound`, `Offline`, `ServerError`, `Forbidden`, `SessionExpired`, `frontend/mobile/src/navigation/RootNavigator.js:165-169`) et l'`ErrorBoundary` est branché autour du navigateur (`:215-217`).
- **Chaîne de distribution mobile non formalisée dans le dépôt.** Aucun `eas.json` n'existe dans `frontend/mobile` (absence vérifiée le 2026-12-06) et aucune dépendance EAS ou `expo-updates` ne figure dans `frontend/mobile/package.json:5-27`.
- **Aucun pilotage embarqué dans l'app mobile.** Une recherche maintenance / version minimale / kill-switch / configuration distante sur `frontend/mobile/src` ne renvoie aucune occurrence (vérifié le 2026-12-06), alors même que le back-office web expose déjà un mode maintenance (`frontend/web/src/lib/adminApi.js:13-14`) : l'app mobile ne lit donc aujourd'hui aucun de ces signaux.
- **Aucun second facteur trouvé.** Une recherche MFA / TOTP / 2FA sur `frontend/web/src` et sur les services PHP ne renvoie aucune occurrence (vérifié le 2026-12-06).

## Décision

Le modèle d'administration de l'application mobile est le suivant :

1. **Administration fonctionnelle uniquement via le back-office web, jamais dans l'application mobile publique.** Toute fonction d'administration (utilisateurs, litiges, boutiques, offres, publicités, paramètres) reste dans le back-office web gardé par le rôle `admin`. L'application mobile publiée sur les stores ne contient aucun écran ni aucune capacité d'administration.
2. **Administration technique de l'app par l'équipe dev/DevOps, hors produit.** Le dépôt, la CI, les builds signés, les comptes de stores au nom de l'entreprise, les clés de signature conservées en coffre, la diffusion progressive, les mises à jour OTA limitées au JavaScript et le crash reporting relèvent de l'équipe technique — pas d'une fonction présente dans l'app.
3. **Configuration distante minimale comme seul pilotage embarqué.** La seule capacité de pilotage à distance dans l'app sera une configuration minimale : version minimale exigée, mode maintenance et kill-switch. Ce mécanisme **n'existe pas encore** dans l'app (voir « À mettre en place ») ; il ne doit jamais devenir une porte d'administration fonctionnelle.

**Option rejetée pour l'instant :** une application mobile d'administration dédiée. Si un besoin de supervision terrain apparaît un jour, elle prendra la forme d'une application interne séparée, hors stores publics, et fera l'objet d'un nouvel ADR.

## À mettre en place

Les points suivants sont des décisions prises, **pas** des éléments existants :

- **MFA admin obligatoire** sur le back-office web. Aucun mécanisme de second facteur n'a été trouvé dans le périmètre vérifié (voir contexte).
- **Journalisation append-only des actions admin, garantie et exhaustive.** L'existant (création simple + lecture paginée) doit être durci : interdiction des modifications et suppressions au niveau de la base, couverture de toutes les actions admin sensibles dans tous les services concernés (litiges, boutiques, finances, publicités, maintenance), et politique de conservation.
- **Séparation des pouvoirs, à terme.** Sous-rôles distincts (support, litiges, finance) et double validation au-delà d'un seuil financier à fixer par une décision ultérieure.
- **Configuration distante minimale dans l'app mobile** (version minimale, maintenance, kill-switch), à construire : l'app ne lit aujourd'hui aucun de ces signaux.
- **Formalisation de la chaîne de distribution mobile** : `eas.json` ou équivalent, builds signés, comptes de stores au nom de l'entreprise, clés de signature en coffre, diffusion progressive, OTA JavaScript uniquement, crash reporting. Aucun de ces éléments n'a été trouvé formalisé dans `frontend/mobile` au 2026-12-06.

## Conséquences

- **Positive :** la surface d'attaque de l'application publique est réduite — aucun écran d'administration à découvrir sur l'appareil de l'utilisateur, aucun privilège admin embarqué dans le binaire distribué par les stores.
- **Positive :** l'administration fonctionnelle vit en un seul lieu auditable, cohérent avec les rôles étanches : garde `AdminRoute` côté web, rôle vérifié côté backend derrière le gateway, en-têtes d'identité jamais fournis par le client.
- **Positive :** les responsabilités sont séparées clairement — fonctionnel dans le back-office web, technique chez dev/DevOps, pilotage embarqué limité à trois signaux (version minimale, maintenance, kill-switch).
- **Négative / contrainte assumée et tracée :** tant que la séparation des pouvoirs n'est pas livrée, l'admin reste un **super-utilisateur unique** (un seul rôle `admin`, sans sous-rôles ni double validation). La compromission d'un compte admin a donc un impact large — utilisateurs, offres, boutiques, maintenance sont tous accessibles via les endpoints d'administration. Ce risque est accepté pour l'instant et doit disparaître avec les durcissements ci-dessus.
- **Négative / contrainte :** faute de configuration distante aujourd'hui, un correctif critique de l'app mobile passe par les stores et leur diffusion progressive — lente et non maîtrisée. C'est précisément le trou que la version minimale, la maintenance et le kill-switch devront combler ; le mode maintenance existant côté web ne protège pas l'app, qui ne le lit pas.
- **Négative / contrainte :** pas de supervision terrain pour les équipes fonctionnelles. Le jour où ce besoin existe, il faudra une application interne séparée hors stores publics — pas une extension de l'app publique.
- **Contrainte de gouvernance :** la livraison des points « À mettre en place » sera tracée par un nouvel ADR référençant celui-ci, plutôt que par une réécriture silencieuse du présent document.

## Sources

- Décision : décision de l'utilisateur du 2026-12-06 (modèle consigné dans la mission de rédaction du présent ADR ; aucun fichier source dans le dépôt).
- Aucun écran admin mobile : recherche « admin » sans occurrence sur `frontend/mobile/src` (2026-12-06) ; navigation `frontend/mobile/src/navigation/RootNavigator.js:160-169`.
- Back-office web : `frontend/web/src/App.jsx:30-35` (pages), `:90-101` (routes `/admin/*`) ; garde `frontend/web/src/components/RouteGuards.jsx:94-111`.
- API admin : `frontend/web/src/lib/adminApi.js:3` (rôle vérifié côté backend, gateway :8080), `:12` (audit), `:13-14` (maintenance).
- Rôles et gateway : `AGENTS.md:45` ; `backend/gateway/nginx.conf:187-193` (`auth_request`, injection `X-User-Id` / `X-User-Role`).
- Confinement escrow : `AGENTS.md:46` (clés GeniusPay et PIN confinés au service escrow).
- Journal d'audit existant : `services/auth-subscription-service/app/Services/AuditService.php:17-24` ; `services/auth-subscription-service/app/Models/AuditLog.php:9-13` ; actions consignées `services/auth-subscription-service/app/Http/Controllers/AdminController.php:57,71,82,93,118,134` et `AdminOffreController.php:40,49,58` ; lecture paginée `AdminController.php:147-156`.
- Écrans d'erreur mobiles : `frontend/mobile/src/navigation/RootNavigator.js:165-169` (cinq écrans), `:215-217` (`ErrorBoundary`).
- Absences vérifiées le 2026-12-06 : aucun `eas.json` dans `frontend/mobile` et aucune dépendance EAS/`expo-updates` dans `frontend/mobile/package.json:5-27` ; aucune occurrence maintenance / version minimale / kill-switch / configuration distante dans `frontend/mobile/src` ; aucune occurrence MFA / TOTP / 2FA dans `frontend/web/src` ni dans les services PHP.
- Format aligné sur `documents/adr/0001-registre-wallet-unique.md` et `documents/adr/0002-base-frais-t.md` (titre, statut, date, contexte, décision, conséquences, sources), complété par la section « À mettre en place » exigée pour distinguer l'existant de la décision.
