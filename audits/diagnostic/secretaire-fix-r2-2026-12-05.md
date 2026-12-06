# Remédiation R2 — documentation/contrats (boucles 1 à 3)

> Suite du diagnostic `audits/diagnostic/secretaire-2026-12-05.md` et de la remédiation R1 (`secretaire-fix-2026-12-05.md`). Décision chef pour les changelogs : **format par service**. Glossaire : recherche `docs` avant travaux → **aucun résultat** ; ajout après livraison (§6). Aucun commit/push, aucun code applicatif modifié, aucun secret.

## 1. Cahier — occurrence résiduelle « 10 % »

- **Avant :** 1 occurrence dans tout le cahier, à `documents/cahier_des_charges_djassa_online.md:499` (§14) — c’était la mention historique de l’ancienne commission (« l’ancienne mention « 10 % pour tous » est abandonnée »), héritée de la correction R1. Contexte lu : bien un reliquat de l’ancienne règle de commission, pas un autre sujet (ni remise ni quota).
- **Après :** la parenthèse est supprimée ; la phrase ne garde que « alignée le 2026-12-05 sur la grille validée et le code ».
- **Preuve :** `grep -n "10 %"` sur le cahier → **0 occurrence**. Zéro occurrence de l’ancienne règle de commission.

## 2. Schéma livraison — création

- **Avant :** aucun `models/schemas/livraison.schema.json` (12 schémas présents, aucun pour les missions).
- **Après :** `models/schemas/livraison.schema.json` créé dans le style des voisins (publicite.schema.json : `$schema`, `title`, `description`, `required`, propriétés nullables en union). Contenu **fidèle aux champs échangés**, lus dans les deux projections `reponse()` des contrôleurs (`LivreurMissionController`, `AdminLivreurMissionController`) : `id`, `transaction_ref`, `livreur_id`, `statut`, `motif_annulation`, `motif_refus`, `created_at`, `updated_at` — et rien d’autre (aucun montant/PIN/coordonnée ; le compteur interne `tentatives`, présent en base, n’est pas sérialisé par ces projections et est donc exclu du schéma, précisé en description).
- **Statuts :** enum = constantes du modèle et contrainte CHECK de la migration `2026_12_04_000001` (`proposee, acceptee, en_cours, livree, annulee, refusee, echec`). Formats UUID (`id`, `transaction_ref`, `livreur_id`) et `date-time` (nullable) comme les voisins.
- **Preuve :** jeu de propriétés du schéma **égal** au jeu de clés des deux `reponse()` (contrôle par script : `livraison == controllers: True`) ; JSON valide ; `additionalProperties: false` (projection minimale stricte).

## 3. Schéma user — complété et fermé

- **Avant :** `models/schemas/user.schema.json` décrivait 10 propriétés avec `additionalProperties: true` (`:62`) — tout champ réel non listé passait sans contrôle. `role` contenait déjà `livreur` et `statut_livreur` existait déjà en enum nullable, vérifiés conformes à la contrainte DB (`2026_11_25_000003…php:25`).
- **Après :** schéma réécrit sur la lecture de `UserResource` — **22 propriétés, exactement les clés de `toArray`** : ajout de `telephone`, `avatar`, `is_pro`, `is_particulier`, `abonnement`, `kyc_status`, `ville`, `quartier`, `initiales`, `solde_portefeuille`, `boutique`, `created_at` ; `role` (avec `livreur`), `statut_livreur` (`pending|approved|rejected|suspended|null`), `needs_plan`, `has_active_pro_plan` conservés ; `additionalProperties: false`. Aucun champ inventé : le contrôle par script donne égalité stricte schéma ↔ `UserResource` (diffs vides des deux côtés).
- **Nuances signalées (non lissées) :** `abonnement` n’est émis que si la relation est chargée (`whenLoaded`) et `boutique` seulement si le catalogue répond (`when`) — déclarés optionnels, typés largement (`object|array|null`, `object|null`) parce que leur forme interne n’est pas définie par des schémas voisins ; la relation `abonnements` n’apparaît pas comme méthode du modèle `User` lu — présence effective de la clé **non vérifiée à l’exécution** dans ce lot.

## 4. Routes livreur déclarées — 2 → 17

- **Avant :** `routes/livreur.routes.php` ne déclarait que 2 routes (candidature GET/POST).
- **Après :** même format de fichier (tableau `verb`/`path`/`handler`), **17 entrées** : candidature (2), missions livreur (index, show, accept, refuse, start, echec, reprise) et administration (7 candidatures + création de mission).
- **Preuve :** `php artisan route:list --path=livreur` dans `services/auth-subscription-service` → « Showing [17] routes », exit 0 ; comparaison par script des couples (verbe, path) déclarés vs `route:list` : **égalité stricte** (aucun écart des deux côtés). Les `handler` nomment désormais les vrais contrôleurs/méthodes du service.

## 5. CHANGELOG par service — 0/5 → 5/5

Décision chef appliquée : format **par service**. Aucun `CHANGELOG.md` n’existait dans les services. Créés, uniformes et sobres (titre, section `[Unreleased]` datée 2026-12-05, entrées `Added` issues des sujets de commits locaux de stabilisation, **aucun hash** présenté) :

| Fichier | Contenu résumé |
|---|---|
| `services/auth-subscription-service/CHANGELOG.md` | Parcours livreur V1.3, OTP, missions (états, refus, 3 tentatives, index partiel), abonnements/ledger wallet, schémas ajoutés |
| `services/escrow-payment-service/CHANGELOG.md` | Grille de frais validée, wallet registre unique (ADR 0001/0002), refund/payout admin, réconciliation à gabarits configurables |
| `services/catalog-boutique-service/CHANGELOG.md` | Publicités (CRUD admin + projection publique), administration catalogue, README aligné sur les routes réelles |
| `services/notification-chat-service/CHANGELOG.md` | Messagerie/notifications, distinction Pro vérifié, négociation Deal en chat, contraintes conversations |
| `services/troc-engine-service/CHANGELOG.md` | Offres pur/mixte avec soulte, contre-offres, verrouillage de stock, intégration événements |

## 6. Boucles de contrôle

- **Boucle 1 :** cahier « 10 % » → 0 ; schémas JSON valides et égaux aux projections des contrôleurs/`UserResource` ; routes déclarées = `route:list` (17 = 17) ; CHANGELOG 5/5 présents. Résiduel corrigeable trouvé : coquille (trait d’union mou dans « GeniusPay » du CHANGELOG escrow, accord « ajoutée » côté auth) et INDEX en retard sur les `*-fix` parus entre-temps.
- **Boucle 2 :** coquilles corrigées ; lignes INDEX ajoutées (`backend-fix`, `frontend-uiux-fix`, `testeur-fix`, `deploiement-compose-proposition`, et le présent rapport indexé d’avance). Re-contrôle : enum `statut_livreur` du schéma = contrainte CHECK en base ; `additionalProperties: false` confirmé sur les deux schémas touchés.
- **Boucle 3 :** re-contrôle final après création du présent rapport (INDEX vs `ls` réel, greps des motifs « avant ») — résultats dans le retour au chef ; tout fichier parallèle postérieur serait un résiduel daté, pas un oubli de ce lot.

## 7. Résiduels

1. **Schéma `abonnement`/`boutique` (user)** : clés conditionnelles déclarées mais formes internes non définies par un schéma voisin — présence effective à l’exécution **non vérifiée** dans ce lot (aucun appel API effectué).
2. **Autres schémas voisins toujours ouverts :** `checkout.schema.json` et `webhook_payload.schema.json` restent en `additionalProperties: true` — seuls `user` et `livraison` ont été fermés (périmètre du lot) ; harmonisation restante = lot contrats dédié.
3. **CHANGELOG :** entrées `[Unreleased]` initiales seulement — aucun historique de versions reconstitué, aucun hash de commit cité (volontaire, consigne respectée) ; la discipline de tenue par les lots futurs reste à adopter.
4. **Résiduels R1 inchangés, hors périmètre R2 :** gateway JSON incomplet sur les routes catalogue de base, README escrow daté, points SPEC [À DÉCIDER] et frais de versement [À VÉRIFIER].

## 8. Glossaire

Ajout après livraison : 1 entrée `docs/fonctionnalite` résumant cette remédiation, source = le présent rapport (hash dans le retour au chef).
