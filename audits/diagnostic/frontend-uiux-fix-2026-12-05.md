# Remédiation frontend — boucles 1 à 3 (round 1)

- **Source** : `audits/diagnostic/frontend-uiux-2026-12-05.md` (constats P0/P1/P2) · **Périmètre** : `frontend/web/src` + `frontend/mobile/src` uniquement · aucun commit/push.
- **Glossaire** : search avant (« remediation diagnostic frontend corrections boucle », frontend) → aucun résultat, exit 0. Entrées scripts après boucle 1 (`2850e557…`) et clôture (voir fin).
- **Méthode par boucle** : corrections → diagnostic frais (greps compteurs) → correctifs résiduels → re-vérification (`npm run lint`, `npm run build`, `npm run smoke` web ; oxlint du bundle web sur `frontend/mobile/src` pour parser le mobile, qui n’a ni lint ni test).

## Boucle 1 — corrections chef (round 1)

| # | Correction | Preuve (fichier:ligne) |
|---|---|---|
| 1 | Mobile : `normalizeUser` miroir du web (`pro_seller`→`vendeur_pro`, `user`→`particulier`) appliqué à `persist`, au boot et à la revalidation `/auth/me` ; `isPro` sur le rôle canonique ; compte dev Google mobile aligné | `mobile/src/context/AuthContext.js:9,43,58,62,114` ; `RegisterScreen.js:56` |
| 2a | Web : erreurs visibles + Réessayer sur Souhaits (`isError`+`refetch`, branche `EmptyState` avant l’état vide) | `web/src/pages/Souhaits.jsx:52,151` |
| 2b | Web : DashboardParticulier — les 5 requêtes déstructurent `isError`/`refetch`, bandeau `role="alert"` avec Réessayer global | `DashboardParticulier.jsx:90-121,126-129,165-169` |
| 2c | Web : liste Messages — `isError`/`refetch` des conversations propagés à `Inbox`, branche erreur avant l’état vide | `Messages.jsx:134,154,208,294` |
| 2d | Web : eyebrows pro `#bcb8b1`→`#595959` (clair) et `white/45`→`white/70` (sombre) ; hint sombre `white/40`→`white/65` | `pages/pro/ui.jsx:63,66` |
| 3a | Mobile : 112 occurrences `fontSize` 8–11.5 relevées à 12 (13 fichiers, script regex borné) | `mobile/src/screens/*`, `components/*`, `navigation/RootNavigator.js` |
| 3b | Mobile : splash `#ED0F02`→`#780000`, wordmark et spinner blancs sur fond accent | `RootNavigator.js:212` (+ styles wordmark/spinner) |
| 3c | Mobile : API par défaut 8899→8080 (hôtes plateforme inchangés, surcharge `EXPO_PUBLIC_API_URL` conservée) | `mobile/src/api.js:12` |
| 4a | Web : démo paiement et lien Mailpit gatés `import.meta.env.DEV` (affichage CheckoutModal + auto-simulation Cart) ; hint Feed corrigé (:8899→:8080) + Réessayer | `CheckoutModal.jsx:116,128,144` ; `Cart.jsx:54` ; `Feed.jsx` (refetch déstructuré) |
| 4b | Mobile : badge non-lus dimensionné pour le texte à 12px (20×20) | `RootNavigator.js` (style `badge`) |

**Preuves boucle 1** : grep `pro_seller` mobile = 2 lignes (mapping `normalizeUser` seul, comme le web) ; `fontSize <12` mobile précis = **0** ; `isError` Souhaits/DashPart/Messages = 0→2/6/4 ; eyebrows texte `#bcb8b1` = 0 ; `Mailpit` et « Simuler le paiement réussi » **absents du bundle prod** (`grep dist/assets` = 0 fichier) — le gaté `DEV` est éliminé par le build. Lint exit 0 (35 warnings, inchangé, aucun nouveau sur lignes modifiées) ; build exit 0 ; smoke : 1er run échec transitoire sur le check preview (reproduit manuellement OK en ~2 s), **2e run exit 0, 16 PASS**.

## Boucle 2 — résidus corrigibles du re-diagnostic

| Correction | Preuve |
|---|---|
| Placeholder admin `#bcb8b1`→`#595959` (dernier texte clair) | `pages/admin/AdminDashboard.jsx:551` |
| Mobile : démo paiement gatée `__DEV__` (`SHOW_MOCK_DEV`, jamais en build prod) | `ProductDetailScreen.js:21,425` |
| Souhaits : erreur de la requête des annonces de la modale « Répondre » (`isErrorMine` + Réessayer, au lieu de « Aucune annonce ») | `Souhaits.jsx:69,217` |
| Messages : erreur du fil de discussion (`threadError` + Réessayer, au lieu de « Aucun message ») | `Messages.jsx:396,629` |
| Mobile : 7 `fontSize` 7/7.5 échappés au premier motif (8–11.5) relevés à 12 — min mobile final = **12** | FeedScreen×2, PublishScreen, ProDashboardScreen, SouhaitsScreen, MonDjassaScreen, ProductCard |

## Boucle 3 — propreté mobile prouvée par oxlint

Le mobile n’a aucun script lint/test : les 13 fichiers mobile modifiés ont été parsés par l’oxlint du bundle web (`frontend/web/node_modules/.bin/oxlint frontend/mobile/src`) → **19 warnings** `no-unused-vars` (imports, destructurations, paramètres, catch). Tous résorbés par retraits bornés avec assertion d’occurrence unique par fichier (imports inutilisés, `user` destructuré inutilisé ×2, params `children`/`myId`, `catch (e)`→`catch`) : `screens/FeedScreen.js`, `MessagesScreen.js`, `ThreadScreen.js`, `MonDjassaScreen.js`, `ProDashboardScreen.js`, `ProductDetailScreen.js`, `PublishScreen.js`, `RegisterScreen.js`, `context/ToastContext.js`, `navigation/RootNavigator.js`. **Re-parse final : exit 0, 0 warning.**

## Vérification finale (compteurs avant → après)

| Compteur | Avant | Après |
|---|---|---|
| `pro_seller` mobile (hors mapping toléré) | 2 usages (`isPro`, inscription) | 0 usage ; 2 lignes = mapping `normalizeUser` seul |
| `fontSize <12` mobile (littéraux) | 119 lignes (112 occ. 8–11.5 + 7 occ. 7–7.5) | **0** (min = 12) |
| `isError` Souhaits / DashPart. / Messages | 0 / 0 / 0 | 4 / 6 / 5 |
| Texte `#bcb8b1` web | eyebrows + placeholder | **0** (restent 4 occurrences non-texte : commentaire token `index.css:38`, stroke SVG `DashboardPro.jsx:419`, couleurs logo 3D `DjassaLogo3D.jsx:189,205`) |
| Démo paiement en prod | bouton + lien Mailpit visibles si `session.mock` | **absents du bundle** (grep dist = 0) |
| `ED0F02` / port 8899 mobile | 1 / 1 | 0 / 0 (8080) |
| Warnings lint | web 35 (exit 0) · mobile non linté | web 35 inchangés (exit 0) · mobile oxlint **0 warning** (exit 0) |
| Build / smoke web | — | **exit 0 / exit 0 (16 PASS)**, preview arrêté par le smoke |

## Résiduels documentés (arrêt de boucle)

1. **Backend (hors périmètre, décision chef)** : écrans admin façades `AdminUtilisateurs.jsx` et `AdminSecurite.jsx` — endpoints backend à créer ; aucune ligne modifiée.
2. **Assets différés** : polices mobiles toujours Inter/PlusJakartaSans — aucun `.woff2` Space Grotesk/DM Sans dans `frontend/mobile/assets` (icônes uniquement) et l’ajout de dépendances/packages de polices sort du périmètre `src` ; rien chargé en CDN. Correction future : bundle local des deux familles (Expo Fonts) puis bascule `theme.js`.
3. **Décision auth** : fallback jeton `localStorage` conservé tel quel (`web/src/lib/api.js:44-48`), comme demandé ce round. Proposition : après vérification que toutes les sessions web passent par le cookie HttpOnly (logs 401), supprimer la branche legacy et l’écriture de `djassa_token` résiduelle, en gardant le jeton mémoire + cookie.
4. **Non trivial, documenté** : fallback Suspense `DjassaPageLoader` GSAP plein écran (`App.jsx:59`) — le remplacer par des squelettes de route est un chantier design (roadmap, reduced-motion déjà géré) ; `memo()` unique et 35 warnings web préexistants (deps instables `DashboardParticulier.jsx`, set-state-in-effect Feed/ProductDetail) — dette perf, pas de régression introduite.
5. **Mobile** : pas de script lint/test dans `package.json` (outillage hors `src`) ; `catch` silencieux volontaires restants (flux flash `FeedScreen`, badge non-lus) = choix de résilience existant conservé ; pas d’émulateur disponible ici : le mobile est prouvé par parse oxlint + greps, pas exécuté.

Aucun commit/push. Aucun secret. Aucune dépendance ajoutée.
