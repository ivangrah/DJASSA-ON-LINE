# Cahier des charges — Djassa Online

| Champ | Valeur |
|---|---|
| Version | 1.3 |
| Date | 25 novembre 2026 |
| Historique | v1.0 (24/11/2026) : synthèse initiale — v1.1 (24/11/2026) : rôles et KYC alignés sur le code, FR-22 cadré, coquilles corrigées, ajout modèle économique / modération / litiges / conditions d’utilisation — v1.2 (25/11/2026) : état `disputed` (migration CHECK), distinction Boutique Pro vérifiée dans la messagerie, fonctionnalité Deal (FR-53) — v1.2.1 (25/11/2026) : résultats de recette réels consignés en § 12 — v1.3 (25/11/2026) : extension officielle V1 du rôle `livreur` (inscription, OTP e-mail, validation admin, missions) ; réconciliation des contradictions avec `PROMPT-CHANTIERS.md` et `docs/CHECKLIST-MISE-EN-LIGNE.md` (§ 14) ; FR-54 à FR-58 |
| Périmètre | Application Djassa Online (web + mobile), API Gateway et microservices |
| Statut | Document de référence — synthèse des documents du dossier `documents/`, arbitrée avec l’état réel du dépôt |
| Public | Produit, développement, QA, design, infrastructure |

---

## 1. Objet du document

Ce cahier des charges consolide les documents de conception présents dans `documents/` (PRD, TRD, App Flow, charte graphique, guide de ressources visuelles, schéma UML/physique) en un référentiel unique : périmètre, exigences fonctionnelles et non fonctionnelles, architecture, contrats, modèle de données, design system et critères de recette.

Les documents sources décrivent l’**intention produit**. Lorsqu’ils divergent de l’implémentation réellement présente dans le dépôt, c’est **l’état réel du code qui fait foi** pour l’implémentation ; les écarts sont explicitement listés en § 14.

---

## 2. Contexte et périmètre

### 2.1 Contexte

Djassa Online est une marketplace hybride inspirée du « Djassa » ivoirien : elle met en relation des particuliers et des commerçants pour la revente d’objets d’occasion et le troc, avec une séparation stricte entre le marché de l’occasion et les boutiques professionnelles de produits neufs. La confiance est apportée par deux mécanismes : le **séquestre (escrow) Mobile Money** et un **PIN à 4 chiffres** validé au moment de la remise.

### 2.2 Périmètre fonctionnel

- Comptes particuliers et comptes Boutique Pro, avec rôles étanches ;
- Publication d’annonces (vente, troc, troc + soulte), aide à la publication « Mode Flash » ;
- Catalogue filtrable et recherche plein texte ;
- Moteur de troc avec propositions, soulte FCFA et match automatique ;
- Messagerie temps réel avec cartes d’offre et actions accepter / refuser / contre-offre ;
- Mur des souhaits avec alertes ;
- Paiement séquestré via GeniusPay et clôture par PIN ;
- Espace Boutique Pro : stocks, ventes flash, chiffre d’affaires, retraits ;
- Espace administration : pilotage des boutiques, offres, notifications, maintenance, profil ;
- Espace Livreur (v1.3) : candidature autonome, vérification e-mail par OTP, validation administrative et gestion des missions ;
- Notifications e-mail/SMS (Brevo).

### 2.3 Hors périmètre V1

- KYC complet (seul un KYC léger est prévu en MVP, pour les boutiques Pro : document RCCM + identité du gérant) ;
- Programme de fidélité avancé et gamification complète (Match de troc évolué) ;
- Multi-langue (le produit est francophone, montants en FCFA).

> **v1.3** : la livraison encadrée par le rôle `livreur` est une **extension officielle du V1** (FR-54 à FR-58), et non plus une exclusion. La remise en main propre et le retrait en boutique restent les modalités par défaut (FR-55) ; la livraison par un livreur vérifié s'y ajoute sous contrôle backend strict (§ 14).

---

## 3. Sources documentaires

| Document | Apport principal |
|---|---|
| `documents/prd_djassa_online.md` | Vision, UVP, personas, objectifs MVP, parcours type, KPIs, écrans clés |
| `documents/cartographie_des_flux_applicatifs_app_flow_djassa_online.md` | Parcours détaillés auth / publication / achat / troc / boutique Pro, états métier |
| `documents/trd.txt`, `trd_djassa_online.pdf` | Stack technique, modèle de données logique, endpoints, sécurité, déploiement |
| `documents/charte_graphique_et_maquettes_ui_ux_djassa_online.md` | Identité visuelle d’origine et maquettes (feed, détail produit + troc, dashboard Pro) |
| `documents/guide.txt`, `guide_ressources_visuelles.pdf` | Inventaire des icônes, illustrations et contraintes média |
| `documents/backend_schema.txt`, `backend_schema.pdf`, `schema_physique.sql`, `schema_page-*.png` | UML (cas d’utilisation, classes, séquences) et schéma physique PostgreSQL |
| `documents/maquette_1.jpeg`, `maquette_2.jpeg` | Références visuelles des écrans principaux |

---

## 4. Vision, utilisateurs et objectifs

### 4.1 Proposition de valeur

1. **Flexibilité transactionnelle** : cash, troc pur, troc + soulte FCFA sur la même plateforme.
2. **Deux marchés distincts** : occasion entre particuliers, produits neufs vendus par des boutiques Pro vérifiées.
3. **Confiance par le mécanisme** : fonds séquestrés chez GeniusPay et PIN à 4 chiffres validé à la remise, sans arnaque possible au moment de l’échange.
4. **Rétention** : Mur des souhaits et alertes de correspondance (« Match de troc »).
5. **Remise encadrée (v1.3)** : remise en main propre, retrait en boutique ou livraison par un livreur vérifié (FR-54 à FR-58) ; le PIN reste saisi par l’acheteur après réception, jamais par le livreur.

### 4.2 Personas

| Persona | Besoin principal |
|---|---|
| Particulier débrouillard (C2C) | Vendre ou troquer rapidement un objet d’occasion, en toute sécurité |
| Commerçant / artisan Pro (B2C) | Tenir une vitrine vérifiée, gérer stock, ventes flash et reçus |
| Acheteur opportuniste | Trouver une bonne affaire, payer en Mobile Money, retirer en boutique avec un PIN |
| Livreur vérifié (v1.3) | S’inscrire, faire valider son compte par l’administration, puis consulter et gérer ses missions de livraison dans un espace dédié |

### 4.3 Objectifs et indicateurs (90 jours)

| Objectif | Indicateur |
|---|---|
| Digitaliser les petits commerçants | 50 boutiques Pro vérifiées |
| Alimenter le catalogue | 1 500 annonces publiées |
| Publication rapide | < 90 s par annonce (objectif interface : < 60 s) |
| Réactivité du troc | > 70 % de réponse à une offre sous 24 h |
| Volume traité | 5 000 000 FCFA de GMV + valeur des trocs |
| Fiabilité du PIN | < 1 % de litiges liés au PIN |
| Rétention | MAU > 35 % à M+2 |

### 4.4 Parcours type (Koffi)

Meuleuse Makita 45 000 FCFA + visseuse 20 000 FCFA + soulte de 25 000 FCFA via Wave ; l’acheteur saisit son PIN à 4 chiffres après réception de l’objet (remise en boutique, en main propre ou par un livreur vérifié), les fonds sont libérés et un reçu est émis.

---

## 5. Exigences fonctionnelles

Priorité : **MVP** = version initiale ; **V2** = évolution planifiée.

### 5.1 Comptes, rôles et authentification

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-01 | Inscription / connexion par e-mail + mot de passe | MVP | `POST /auth/register`, `POST /auth/login` ; session tokenisée (Sanctum) |
| FR-02 | Connexion Google OAuth | MVP | `POST /auth/google` avec `id_token` ; création ou récupération du compte |
| FR-03 | OTP e-mail (Brevo, 6 chiffres) à l’inscription | MVP | Inscription `POST /auth/register` : compte créé `particulier` avec `email_verified_at=null` ; `POST /auth/email/verify/send` et `/check` (sans exiger d’e-mail déjà vérifié) ; code à 6 chiffres lié à `(user_id, purpose='email_verification')`, haché HMAC avec un pepper propre à Auth, valable 10 min, 5 tentatives max puis 429 ; tout envoi précédent est consommé avant un nouvel envoi ; le job d’envoi Brevo est dispatché **après commit** (`afterCommit()`), la vérification consomme le code et pose `email_verified_at` dans la même transaction ; code jamais réutilisable |
| FR-04 | Sélection du rôle initial : Particulier ou Boutique Pro | MVP | `POST /auth/select-plan` (choix initial, n’accorde pas d’entitlement Pro) ; rôles étanches `particulier | vendeur_pro | admin | livreur` (v1.3). Le rôle `livreur` n’est **pas** sélectionnable à l’inscription : il est attribué par l’administration uniquement après approbation de la candidature (FR-54) |
| FR-05 | Profil utilisateur consultable | MVP | `GET /auth/me` renvoie l’utilisateur authentifié |
| FR-06 | Vitrine Boutique Pro vérifiée | MVP | `/catalog/boutiques/{slug}` public ; badge « vérifié » ; documentation RCCM ; tableau de bord stocks et reçus PDF |
| FR-07 | KYC léger pour les boutiques Pro | MVP | Document RCCM + identité du gérant avant activation de la vente de neuf ; les particuliers n’ont que l’e-mail vérifié par OTP (FR-03) ; champ `kyc_status` (défaut `none`) ; valeurs `pending` / `verified`, à contraindre par CHECK en base (décision retenue) ; `plan_abonnement` peut être NULL (migration `:20` et `:34`) |

### 5.2 Catalogue et publication

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-08 | Publication d’annonce d’occasion en 3 étapes | MVP | Médias → détails → mode (Cash / Troc / Mixte) ; redirection vers la fiche « En ligne » |
| FR-09 | Modes de transaction | MVP | `vente`, `troc`, `mixte` ; contrainte CHECK sur `mode_transaction` |
| FR-10 | État du produit | MVP | `neuf`, `comme_neuf`, `bon_etat`, `usage` ; le statut `neuf` exige une boutique associée |
| FR-11 | Prix et négociation | MVP | Prix FCFA `NUMERIC(12,2)` ; indicateur `prix_negociable` ; prix flash optionnel |
| FR-12 | Stock et ventes flash | MVP | `stock >= 0` ; `vente_flash`, `flash_fin_at` ; compte à rebours côté interface |
| FR-13 | Photos compressées | MVP | WebP/AVIF, < 800 Ko ; nettoyage EXIF ; validation MIME JPEG/PNG/WebP |
| FR-14 | Recherche et filtres | MVP | `GET /catalog/articles` : filtres mode / état / catégorie / recherche ; index `recherche` TSVECTOR (config `french`) et GIN |
| FR-15 | Aide à la publication « Mode Flash » | MVP | Guide l’utilisateur photo → catégorie → état ; publication en moins de 60 s |
| FR-16 | Cycle de vie d’une annonce | MVP | `draft → published → reserved → sold` ; archivage possible (`archived`) |

### 5.3 Moteur de troc et soulte

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-17 | Proposition de troc depuis une annonce | MVP | `POST /troc/offres` ; offre liée à un utilisateur et à un ou plusieurs articles |
| FR-18 | Soulte FCFA | MVP | Montant de soulte dans l’offre ; séquestre via GeniusPay si soulte > 0 |
| FR-19 | Réponse à une offre | MVP | Accepter / refuser / contre-offre ; états `pending → accepted | rejected | completed` |
| FR-20 | Carte d’offre dans la messagerie | MVP | Offre affichée sous forme de carte interactive dans la conversation |
| FR-21 | Verrouillage des articles échangés | MVP | Passage des articles concernés au statut `reserved` à l’acceptation |
| FR-22 | Match automatique avec le Mur des souhaits | MVP | **MVP** = job Redis de scan des souhaits à la publication + notification à l’utilisateur concerné ; **V2** = « Match de troc évolué » (§ 2.3) |
| FR-23 | Reprise / revente d’un objet reçu | V2 | Option « reprise » sur le détail produit |

### 5.4 Messagerie et notifications

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-24 | Conversations temps réel | MVP | `GET /messages/conversations` ; événements via Redis / WebSocket |
| FR-25 | Envoi de message lié à une annonce ou une offre | MVP | Persistance dans `messages` ; index sur `article_id`, `conversation_id` |
| FR-26 | Notifications e-mail / SMS | MVP | Brevo : confirmation de commande, reçu, offre de troc, alerte souhait |
| FR-27 | Notifications push mobile | V2 | Appareils enregistrés via Expo |
| FR-53 | Deal — accord sur le prix et le lieu de remise | MVP | Depuis une conversation, une partie propose un `montant_fcfa` (NUMERIC(12,2)) et un `lieu_remise` ; l'autre partie accepte, refuse ou fait une contre-proposition (nouveau montant + lieu). Table `deals` dans `djassa_chat_db` (UUID, `statut ∈ {proposed, accepted, countered, rejected}`), routes `GET/POST /api/v1/deals` et `PATCH /api/v1/deals/{id}/respond` (auth JWT, participants uniquement), notification `in_app` à l'autre partie. Un deal `accepted` vaut confirmation mutuelle des conditions de remise (troc pur sans soulte) |

### 5.5 Mur des souhaits

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-28 | Créer un souhait | MVP | Mots-clés, budget maximum, acceptation du troc ; index TSVECTOR |
| FR-29 | Alertes de correspondance | MVP | Notification quand une annonce correspond à un souhait actif |
| FR-30 | Gestion du cycle de vie d’un souhait | MVP | `active` → satisfait / expiré / archivé |

### 5.6 Paiement séquestré et PIN

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-31 | Initiation du paiement | MVP | `POST /escrow/checkout` ; GeniusPay ; verrou anti-double-clic côté client |
| FR-32 | Webhook GeniusPay | MVP | `POST /escrow/webhooks/geniuspay`, non authentifié mais signé HMAC-SHA256 ; idempotence |
| FR-33 | Séquestre des fonds | MVP | État `held` ; fonds non libérés avant remise |
| FR-34 | PIN à 4 chiffres | MVP | PIN haché (bcrypt) dans `transactions.pin_hash` ; jamais stocké en clair |
| FR-35 | Validation du PIN et libération | MVP | `initiated → held → released` ; le PIN est saisi par **l’acheteur après réception** de l’objet (cf. FR-57), jamais par le livreur ; `held → released` reste contrôlé côté backend après PIN valide et vérification de la transaction ; après 5 tentatives infructueuses, verrouillage ; un litige peut ouvrir `held → disputed` avant arbitrage |
| FR-36 | Remboursement / échec | MVP | États `refunded`, `failed` et `disputed` traçables ; depuis `disputed`, arbitrage admin vers `released` ou `refunded` |
| FR-37 | Reçus de transaction | MVP | Reçu e-mail (Brevo) et PDF pour les boutiques Pro |
| FR-38 | Consultation des statistiques escrow par vendeur | MVP | Endpoint interne signé `GET /internal/escrow/stats?vendeur_id=…`, utilisé par le dashboard admin |

### 5.7 Espace Boutique Pro et administration

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-39 | Tableau de bord Pro | MVP | Chiffre d’affaires, fonds détenus/libérés, volume de ventes, alertes stock |
| FR-40 | Gestion des stocks | MVP | Alerte « Stock critique » à partir de 2 unités |
| FR-41 | Ventes flash Pro | MVP | Prix barré, compte à rebours, bandeau dédié dans le feed |
| FR-42 | Retrait de fonds | MVP | Via GeniusPay, avec récapitulatif e-mail |
| FR-43 | Administration des boutiques et finances | MVP | Liste paginée ; statuts fiables même si le service escrow est indisponible (valeur par défaut 0) |
| FR-44 | Administration des offres / abonnements | MVP | Gestion des plans dans `djassa_auth_db.offres_abonnement` |
| FR-45 | Administration des notifications | MVP | Campagnes dans `djassa_chat_db.admin_campaigns`, file Redis `admin.campaign` |
| FR-46 | Maintenance et profil admin | MVP | Onglet accessible dans la sidebar (défilement autorisé) |
| FR-47 | Suppression et mise à jour avec confirmation | MVP | Modale de confirmation, feedback visuel et sonore, plus de `window.confirm` |

### 5.8 Modèle économique, modération et conditions d’utilisation

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-48 | Modèle économique | MVP | Commission plateforme **0 pour un vendeur particulier** et **5 % du prix, minimum 100 FCFA, pour un vendeur Pro** uniquement (grille validée, cf. SPEC §10 et ADR `documents/adr/0002-base-frais-t.md`) ; abonnements `gratuit` à 0 FCFA et `pro` à 5 000 FCFA ; frais GeniusPay / Mobile Money d’encaissement (1 % + 100 XOF + frais opérateur selon la gateway) payés par l’acheteur. Appui sur les champs réels de la migration active : `plan_abonnement ∈ {gratuit, pro}` et `offres_abonnement` (`djassa_auth_db`) ; montants ci-dessus validés par le produit |
| FR-49 | Modération et signalement | MVP | Signalement d’une annonce ou d’un utilisateur disponible depuis la fiche et la messagerie ; file de traitement admin ; cohérent avec FR-46 (maintenance/profil) et FR-47 (actions confirmées) ; règles de décision par défaut : le non-respect de l’intégrité des annonces, des CGU ou de la politique de confidentialité déclenche la modération |
| FR-50 | Litiges | MVP | Processus de litige et arbitrage admin renvoyé au **chantier B** et à `docs/CHECKLIST-MISE-EN-LIGNE.md` (§ 1 et § 6) ; aucune duplication de la spécification du PIN dans ce document ; transitions `disputed → released / refunded` ajoutées au § 6.4 et au § 10 (escrow_status) lors du chantier B |
| FR-51 | Conditions d’utilisation | MVP | Cadre documentaire avec définition par défaut : les CGU régissent l’utilisation de la marketplace (publication, vente, troc, paiement) ; la politique de confidentialité décrit les données collectées (e-mail, téléphone, KYC léger, transactions) et leurs finalités ; les objets interdits couvrent les biens illicites, dangereux ou contrefaits (liste exhaustive à annexer) ; aucun texte juridique définitif ici ; mention « à valider par un juriste » |
| FR-52 | Limite de publication et de troc pour les particuliers | MVP | Un compte de rôle `particulier` peut publier environ 10 articles par mois et propose environ 10 trocs par mois ; au-delà de l’une ou l’autre limite, la publication et le troc sont bloqués jusqu’à la souscription à l’offre `pro`, qui débloque les deux limites. Le particulier conserve l’achat d’articles/produits sans limitation |

### 5.9 Rôle livreur et livraison encadrée (v1.3)

| ID | Exigence | Priorité | Critère d’acceptation |
|---|---|---|---|
| FR-54 | Rôle `livreur` et candidature autonome | MVP (v1.3) | Inscription via `POST /auth/register` avec `souhaite_livreur=true`, `ville`, `zone`, `photo?` (facultative, réutilise `users.avatar`) ; le compte est créé `particulier` avec une candidature `pending` et un OTP envoyé (FR-03) ; la promotion vers `livreur` se fait **uniquement** après approbation admin. Statuts de candidature `pending | approved | rejected | suspended`. Toute route `/api/v1/livreur/*` vérifie côté backend le rôle, le statut `approved` et la propriété des ressources ; l’identité (`X-User-Id`) provient exclusivement du gateway (`auth_request`) et les en-têtes d’identité du client sont écrasés. Le livreur ne peut ni créer de boutique ni publier d’article neuf. Inscription et création de candidature sont idempotentes en cas de retry / double soumission |
| FR-55 | Modalité de remise structurée | MVP (v1.3) | Le Deal (FR-53) porte une modalité `lieu_remise` ∈ `{main_propre, retrait_boutique, livraison}` ; la remise en main propre et le retrait en boutique restent les modalités par défaut, la livraison par un livreur vérifié s’y ajoute. Le `lieu_remise` et le `deal_id` sont structurés ; le report sur la transaction escrow est arbitré séparément (§ 14) |
| FR-56 | Affectation et suivi des missions | MVP (v1.3) | Table `livraisons` dans `djassa_auth_db` : `transaction_ref` = UUID logique copié de la transaction escrow, **sans clé étrangère interservices**, avec **index unique partiel** `livraisons_transaction_ref_active_unique` (`WHERE statut NOT IN ('refusee','annulee')`) : une seule mission **active** par transaction, une nouvelle mission pouvant être créée après refus ou annulation ; `livreur_id` (FK locale), statut `proposee | acceptee | refusee | en_cours | echec | livree | annulee`, adresse, créneau, `motif_annulation`, `motif_refus`, compteur `tentatives`. Transitions : `proposee → acceptee | refusee | annulee` ; `acceptee → en_cours | annulee` ; `en_cours → livree | echec` ; `echec → en_cours` (reprise) `| annulee`. Le refus d’une mission proposée (`POST /api/v1/livreur/missions/{id}/refuse`, motif optionnel) passe la mission en `refusee`, terminale et consultable en historique, sans bloquer la transaction : l’administration réattribue par une nouvelle mission. L’échec signalé alloue une reprise (`POST /api/v1/livreur/missions/{id}/reprise`) qui incrémente `tentatives` ; **3 tentatives maximum** — au-delà, la reprise est refusée en **409** et la mission est annulée avec motif. Création **idempotente** par l’administration après vérification signée (`X-Djassa-Signature`) de la transaction auprès de l’escrow : transaction inexistante → **404**, transaction non éligible (pas `held`) → **409**, escrow indisponible → **503** ; aucune mission n’est créée si la vérification échoue (pas de mission orpheline). Un job de réconciliation annule les livraisons dont la transaction passe à `refunded` / `failed`. Données minimales exposées au livreur : `id`, `transaction_ref`, `statut`, `ville`, `zone`, `adresse_remise`, `créneau`, `vendeur_initiales`, `created_at` ; **exclus** : montant, PIN, e-mails/téléphones, détails de paiement, clés, identité complète. *Sources code : `app/Models/Livraison.php` (machine d’états, `MAX_TENTATIVES`), `app/Services/MissionLivreurService.php` (refus, reprise plafonnée en 409), `app/Http/Controllers/LivreurMissionController.php` (traduction 409), migrations `2026_12_04_000001` (statuts `refusee`/`echec`) et `2026_12_04_000002` (index unique partiel) du service auth.* |
| FR-57 | PIN de clôture par l’acheteur | MVP (v1.3) | Le PIN à 4 chiffres est saisi par **l’acheteur après réception** de l’objet, y compris quand un livreur intervient. Le livreur **ne libère jamais les fonds lui-même** : `held → released` reste contrôlé côté backend après PIN valide et vérification de la transaction (FR-35). Le PIN ne doit jamais apparaître dans les données de mission, les logs ni les réponses destinées au livreur |
| FR-58 | Litiges, suspension et responsabilité du livreur | MVP (v1.3) | La suspension est une décision métier sur `candidatures_livreur.statut` (distincte de `users.statut` = `actif | suspendu`, laissé intact) : elle conserve l’historique (motif, date, administrateur, statut précédent, motif d’annulation des missions), refuse l’accès au hors-suspension via `EnsureLivreurApproved` (403) et annule les missions non terminales **sans jamais les supprimer**. La réactivation admin repasse le statut à `approved` ; `rejected` reste terminal. Les litiges et la responsabilité du livreur s’articulent avec FR-50 sans dupliquer la spécification du PIN |

---

## 6. Parcours critiques

### 6.1 Publication d’une annonce

1. Authentification ; le rôle `vendeur_pro` est exigé pour poster une annonce « neuf » ou créer une boutique.
2. Étape 1 — médias : sélection / compression WebP, aucun prix exigé à cette étape.
3. Étape 2 — détails : titre, description, catégorie, état, ville/quartier (facultatifs), prix, `specs` JSONB.
4. Étape 3 — mode : vente / troc / mixte.
5. `POST /catalog/articles` : upload des images dans `public/uploads/` du service catalogue, URLs `/uploads/<uuid>.<ext>` exposées via le gateway.
6. Indexation plein texte, job Redis de scan du Mur des souhaits.
7. Redirection vers la fiche « Votre annonce est en ligne ! ».

### 6.2 Achat avec séquestre et retrait

1. Fiche produit → `POST /escrow/checkout`.
2. Redirection vers le widget GeniusPay (Wave / Orange Money / MTN / Moov).
3. Webhook signé → statut `held`, génération du PIN, e-mails Brevo.
4. Remise en main propre, retrait en boutique ou livraison par un livreur vérifié → saisie du PIN par **l’acheteur après réception** de l’objet (FR-57).
5. Validation → `released`, décrémentation du stock, reçu PDF pour le Pro.

### 6.3 Troc avec soulte

1. Depuis l’annonce : « Proposer un troc + cash » ; sélection des articles de son inventaire et montant de la soulte.
2. `POST /troc/offres` → statut `pending` ; carte dans la messagerie + notification.
3. Réception : accepter / refuser / contre-offre.
4. Acceptation : articles verrouillés (`reserved`), soulte séquestrée si > 0, PIN de clôture à la remise.

### 6.4 Matrice des états

| Objet | États |
|---|---|
| Article | `draft → published → reserved → sold` (`archived`) |
| Offre de troc | `pending → accepted / rejected → completed` |
| Transaction escrow | `initiated → held → released / refunded / failed / disputed` ; depuis `disputed` → `released` ou `refunded` |
| Souhait | `active → satisfait / expiré / archivé` |
| Candidature livreur (v1.3) | `pending → approved / rejected / suspended` ; depuis `suspended` → `approved` (réactivation) ; `rejected` terminal |
| Livraison (v1.3) | `proposee → acceptee / refusee → en_cours → livree / annulee` ; la suspension du livreur annule les missions non terminales sans les supprimer |

### 6.5 Livraison avec livreur (v1.3)

1. L’administration crée une mission de façon **idempotente** après vérification signée de la transaction escrow (`X-Djassa-Signature`) : transaction inexistante → 404, transaction non éligible (pas `held`) → 409, escrow indisponible → 503 ; aucune mission n’est créée si la vérification échoue.
2. Le livreur `approved` consulte uniquement ses propres missions (`GET /livreur/missions`) ; une mission d’un autre livreur renvoie 404.
3. Acceptation / refus (`POST /livreur/missions/{id}/accept|refuse`) ; une fois `acceptee`, la mission passe `en_cours` puis `livree` à la remise.
4. À la réception, **l’acheteur** saisit le PIN (FR-57) : le livreur ne libère jamais les fonds et ne voit jamais le PIN.
5. Suspension du livreur : missions non terminales annulées avec motif, historique conservé, aucune suppression ; réactivation admin = retour au tableau de bord, nouvelles missions à créer.

---

## 7. Exigences non fonctionnelles

### 7.1 Performance

| ID | Exigence | Cible |
|---|---|---|
| NFR-01 | Chargement des pages | < 2,5 s sur 3G/4G |
| NFR-02 | Budget bundle frontend | < 150 Ko pour le chunk principal (état réel : 133,43 Ko / 41 Ko gzip) |
| NFR-03 | Squelettes de chargement | Jamais de spinner nu ; reproduire la structure des cartes / dashboards |
| NFR-04 | Images | WebP/AVIF, `loading="lazy"` et `decoding="async"` sous la ligne de flottaison |
| NFR-05 | Polices | Auto-hébergées en `.woff2`, graisses 400/500/600/700 uniquement (Space Grotesk + DM Sans) |
| NFR-06 | Découpage du code | `React.lazy()` + `Suspense` par route ; chunks lourds isolés via `manualChunks` |
| NFR-07 | Virtualisation | Listes longues (catalogue, transactions, messagerie) via `@tanstack/react-virtual` |
| NFR-08 | Re-renders | `React.memo`, `useMemo`, `useCallback`, contextes cloisonnés (Auth, Panier) |
| NFR-09 | Recherche | Debounce 300 ms avant appel API |
| NFR-10 | Pagination | `paginate(20)` ou curseur ; interdiction de `Model::all()` |
| NFR-11 | Appels indépendants | Parallélisation (`Http::pool()`, `Promise.all()`) |
| NFR-12 | Cache Redis | Catalogue public, boutiques populaires, catégories ; invalidation par événements |
| NFR-13 | Jobs asynchrones | E-mails/SMS Brevo, PDF, compression d’images, matching souhaits |
| NFR-14 | Timeouts | `connectTimeout(3)` / `timeout(8)` sur GeniusPay, Brevo, Google OAuth + retry contrôlé |
| NFR-15 | Base de données | Sélection explicite des colonnes, zéro N+1, index sur FK/filtres/tri, PgBouncer |
| NFR-16 | Infrastructure | Gzip/Brotli au gateway, `Cache-Control: immutable` sur les assets, CDN, co-localisation régionale, SSG/SSR pour les pages vitrines, multi-instances derrière le gateway |
| NFR-17 | Métrologie | Core Web Vitals (RUM) + tests CPU 4× / Fast 3G sur smartphone d’entrée de gamme |

### 7.2 Sécurité

| ID | Exigence | Mesure |
|---|---|---|
| NFR-18 | Transport | HTTPS obligatoire |
| NFR-19 | Accès API | JWT validé par `auth_request` au gateway ; en-têtes `X-User-Id` / `X-User-Role` injectés par le gateway, jamais trustés depuis le client |
| NFR-20 | Rôles | `particulier | vendeur_pro | admin | livreur` étanches (v1.3) ; boutique et article neuf réservés aux Pros ; le livreur n’est promu qu’après approbation admin et ne peut ni créer de boutique ni publier d’article neuf |
| NFR-21 | PIN | 4 chiffres, haché bcrypt, expiration après 5 tentatives ; saisi par l’acheteur après réception (FR-57), jamais exposé dans les données de mission, les logs ni les réponses au livreur |
| NFR-22 | Webhooks | Signature HMAC-SHA256 vérifiée avant traitement |
| NFR-23 | Appels internes | Signature `X-Djassa-Signature` (HMAC) entre microservices |
| NFR-24 | Isolation des données | Une base PostgreSQL par service, un rôle par base, zéro requête SQL cross-service ; références croisées en UUID logiques |
| NFR-25 | Isolation financière | Clés GeniusPay et PIN confinés dans `escrow-payment-service` / `djassa_escrow_db` |
| NFR-26 | Validation des entrées | Protection SQLi/XSS, validation MIME des images, nettoyage EXIF, rate limiting (60 req/min ; 10/min sur auth) |
| NFR-27 | Journalisation | Logs structurés, traçabilité des transactions et des accès admin ; historique des décisions livreur (motif, date, administrateur, statut précédent, motif d’annulation des missions), sans supprimer de mission |

### 7.3 Disponibilité et qualité

| ID | Exigence | Cible |
|---|---|---|
| NFR-28 | Résilience | Un service escrow indisponible ne doit pas provoquer de 500 dans l’administration |
| NFR-29 | Pages d’erreur | 403 (dont Pro expiré), 404, 500, hors-ligne, dans la charte |
| NFR-30 | Accessibilité | Contraste AA, `prefers-reduced-motion` respecté, navigation clavier |
| NFR-31 | Qualité terrain | Tests automatisés unitaires / intégration / fonctionnels / E2E ; suite globale `test/run-all.sh` |
| NFR-32 | Audit de sécurité | `security/scripts/run-security-audit.sh` exécuté avant livraison |

---

## 8. Architecture cible

### 8.1 Vue d’ensemble

```
Frontends  ──┬─ frontend/web/    React + Vite + Tailwind (:5199)
             └─ frontend/mobile/ Expo
                    │  /api/v1
              backend/gateway/   nginx :8080
              JWT auth_request · rate limiting · Gzip · /uploads/
                    │
     ┌──────────────┼──────────────┬──────────────┬──────────────┐
auth-subscription  catalog-boutique troc-engine  escrow-payment  notification-chat
   djassa_auth_db   djassa_catalog_db djassa_troc_db djassa_escrow_db djassa_chat_db
                    │
             Redis Streams + files de jobs · PgBouncer
```

> **v1.3** : `djassa_auth_db` héberge aussi l’OTP e-mail réutilisable (Brevo propre au service Auth), les candidatures livreur et les livraisons. Le service escrow reste inchangé : fonds, PIN et clés GeniusPay demeurent confinés dans `djassa_escrow_db`.

### 8.2 Services et responsabilités

| Service | Responsabilité | Base dédiée |
|---|---|---|
| `auth-subscription-service` | Comptes, rôles, OTP e-mail réutilisable (Brevo propre), Google OAuth, offres d’abonnement, candidatures livreur, livraisons | `djassa_auth_db` |
| `catalog-boutique-service` | Articles, boutiques, upload des images, recherche | `djassa_catalog_db` |
| `troc-engine-service` | Offres de troc, soulte, match | `djassa_troc_db` |
| `escrow-payment-service` | Checkout GeniusPay, webhooks, PIN, séquestre | `djassa_escrow_db` |
| `notification-chat-service` | Conversations, messages, campagnes, e-mail/SMS | `djassa_chat_db` |

### 8.3 Règles d’architecture

1. Database-per-Service : aucune requête SQL cross-service.
2. Communication inter-services par API interne signée (`X-Djassa-Signature`) ou événements Redis Streams.
3. Les contrats d’échange sont définis dans `models/schemas/` (JSON Schema) et déclarés dans `routes/api-gateway.routes.json`.
4. Le monolithe Laravel historique a été supprimé ; aucune nouvelle logique métier n’y est ajoutée.
5. Stack techniques : PHP 8.4 / Laravel, PostgreSQL 16, Redis 7, nginx 1.27, PgBouncer, React 19/Vite 8, Expo.

---

## 9. Contrats d’interface

Base : `http://127.0.0.1:8080`, préfixe `/api/v1`.

| Méthode | Route | Service | Auth | Règle |
|---|---|---|---|---|
| POST | `/auth/register` | auth | non | throttle 10/min ; `souhaite_livreur` + ville + zone + photo? (optionnel) |
| POST | `/auth/login` | auth | non | throttle 10/min |
| POST | `/auth/google` | auth | non | throttle 10/min |
| POST | `/auth/email/verify/send` | auth | non | envoi OTP 6 chiffres ; job Brevo dispatché après commit (`afterCommit()`) |
| POST | `/auth/email/verify/check` | auth | non | code 6 chiffres, 10 min, 5 tentatives → 429, consommation atomique |
| GET | `/auth/me` | auth | oui | — |
| POST | `/auth/select-plan` | auth | oui | choix initial uniquement |
| GET | `/catalog/articles` | catalogue | non | filtres et recherche |
| POST | `/catalog/articles` | catalogue | oui | rôle `vendeur_pro` |
| POST | `/catalog/boutiques` | catalogue | oui | rôle `vendeur_pro` |
| GET | `/catalog/boutiques/{slug}` | catalogue | non | vitrine publique |
| POST | `/troc/offres` | troc | oui | exige un plan choisi |
| POST | `/escrow/checkout` | escrow | oui | anti-double-clic client |
| POST | `/escrow/webhooks/geniuspay` | escrow | non | signé HMAC-SHA256 |
| GET | `/messages/conversations` | chat | oui | — |
| GET | `/deals` | chat | oui | `?conversation_id=` ; participants uniquement |
| POST | `/deals` | chat | oui | participants uniquement ; montant FCFA + lieu de remise |
| PATCH | `/deals/{id}/respond` | chat | oui | action `accept`/`reject`/`counter` ; le proposant ne peut pas répondre à sa propre offre |
| GET | `/livreur/candidature` | auth | oui | rôle `livreur` approuvé ; propre candidature uniquement |
| POST | `/livreur/candidature` | auth | oui | idem ; idempotente |
| GET | `/livreur/missions` | auth | oui | rôle `livreur` approuvé ; missions propres (autrui → 404) |
| POST | `/livreur/missions/{id}/accept` | auth | oui | rôle `livreur` approuvé ; propriété vérifiée |
| POST | `/livreur/missions/{id}/refuse` | auth | oui | rôle `livreur` approuvé ; propriété vérifiée |
| GET | `/admin/livreur/candidatures` | auth | oui | rôle `admin` ; liste paginée |
| POST | `/admin/livreur/candidatures/{id}/approve` | auth | oui | rôle `admin` ; motif + audit |
| POST | `/admin/livreur/candidatures/{id}/reject` | auth | oui | rôle `admin` ; motif + audit |
| POST | `/admin/livreur/candidatures/{id}/suspend` | auth | oui | rôle `admin` ; motif + audit ; annule les missions sans les supprimer |
| POST | `/admin/livreur/candidatures/{id}/reactivate` | auth | oui | rôle `admin` ; motif + audit |

**Identité et confidentialité (v1.3)** : les en-têtes `X-User-Id` / `X-User-Role` sont injectés par `auth_request` du gateway et écrasent toute valeur fournie par le client ; toute route `/api/v1/livreur/*` revérifie côté backend le rôle, le statut approuvé et la propriété de la mission. Le PIN n'apparaît jamais dans les données de mission, les logs ni les réponses destinées au livreur.

Endpoints internes (non exposés publiquement) : `GET /internal/escrow/stats`, `GET /internal/escrow/transactions/{id}`, `POST /internal/escrow/hold`, `POST /internal/escrow/release`, `POST /internal/escrow/checkout`, `POST /internal/escrow/webhooks/log` ; signature HMAC sur `"GET\n/internal/escrow/stats\n"` avec la clé partagée `services.internal.signing_key`.

**Convention de réponse** : succès HTTP 2xx avec charge JSON ; erreurs 4xx/5xx avec message exploitable ; aucune information sensible (PIN, clés GeniusPay) dans les réponses.

---

## 10. Modèle de données

Les tables métier du schéma physique PostgreSQL (UUID en clé primaire) :

| Table | Champs clés | Contraintes notables |
|---|---|---|
| `users` | `id`, `email`, `phone`, `google_id`, `role`, `plan_abonnement`, `kyc_status`, `statut_livreur` | `role ∈ {particulier, vendeur_pro, admin, livreur}` (migration active `2026_11_22_000000_create_users_table.php:33`, étendue en v1.3) ; `statut_livreur ∈ {pending, approved, rejected, suspended}` ; `plan_abonnement ∈ {gratuit, pro}` ; `kyc_status ∈ {none, pending, verified}` |
| `boutiques` | `id`, `utilisateur_id`, `slug`, `nom_boutique`, `is_verified`, `rccm_doc` | slug unique, vérification |
| `articles` | `id`, `utilisateur_id`, `boutique_id`, `titre`, `prix`, `prix_flash`, `prix_negociable`, `condition`, `mode_transaction`, `est_trocable`, `stock`, `categorie`, `specs`, `images`, `ville`, `quartier`, `statut`, `vente_flash`, `flash_fin_at`, `vues`, `favoris`, `recherche` | `prix NUMERIC(12,2) ≥ 0` ; `statut ∈ {draft, published, reserved, sold, archived}` ; `neuf ⇒ boutique_id NOT NULL` ; `recherche tsvector` généré (french) |
| `offres_troc` | `id`, `article_id`, `utilisateur_id`, `cash_supplement`, `statut` | `statut ∈ {pending, accepted, rejected, completed}` |
| `offres_troc_articles` | liaison offre ↔ articles proposés | — |
| `transactions` | `id`, `article_id`, `acheteur_id`, `vendeur_id`, `montant`, `escrow_status`, `pin_hash` | `escrow_status ∈ {initiated, held, released, refunded, failed, disputed}` ; `pin_hash VARCHAR(255)` |
| `souhaits` | `id`, `utilisateur_id`, `keywords` (TSVECTOR), `max_budget`, `accepts_barter`, `statut` | `statut = active` par défaut |
| `messages` | `id`, `conversation_id`, `article_id`, `offre_troc_id`, `expediteur_id`, `contenu`, `non_lus` | index sur conversation / article / offre |
| `candidatures_livreur` | `id`, `user_id`, `statut`, `ville`, `zone`, `motif_rejet`, `reviewed_at`, `reviewed_by`, `statut_precedent`, `motif_annulation` | `statut ∈ {pending, approved, rejected, suspended}` ; index unique partiel `(user_id) WHERE statut IN ('pending','approved')` ; historique de suspension conservé |
| `email_verification_codes` | `id`, `user_id`, `code_hash`, `purpose`, `expires_at`, `tentatives`, `consomme_at` | code HMAC (pepper propre à Auth), 6 chiffres, 10 min, 5 tentatives → 429, consommation atomique ; `purpose = email_verification` |
| `livraisons` | `id`, `transaction_ref`, `livreur_id`, `statut`, `ville`, `zone`, `adresse_remise`, `creneau`, `motif_annulation`, `motif_refus`, `tentatives` | `transaction_ref UUID` logique + index unique **partiel** (une mission active par transaction, `WHERE statut NOT IN ('refusee','annulee')`) ; `livreur_id` FK locale vers `users` ; `statut ∈ {proposee, acceptee, refusee, en_cours, echec, livree, annulee}` ; `tentatives` plafonné à 3 (reprise refusée en 409 au-delà) ; aucune FK interservices |

Index BTree et GIN présents sur : catégorie, état, mode, statut, boutique, trocable, vente flash, recherche plein texte, specs JSONB, conversations, transactions et rôles.

> **v1.3** : aucune clé étrangère interservices ; `livraisons.transaction_ref` est une référence logique vers la transaction escrow vérifiée par appel interne signé avant création. Aucun montant ni PIN n’est stocké dans `livraisons`.

---

## 11. Design system et expérience utilisateur

### 11.1 Charte active (référence d’implémentation)

| Token | Valeur |
|---|---|
| Accent | `#780000` |
| Encre | `#121212` |
| Blanc | `#FFFFFF` |
| Surfaces | `#F6F6F6`, `#EFEFEF` |
| Titres | Space Grotesk |
| Corps | DM Sans |
| Composants | `border-none`, coins arrondis, icônes Lucide ≥ 16 px, trait 2 px |
| Mouvement | GSAP sobre, transitions courtes, `prefers-reduced-motion` respecté |

Interdits : verts citron/olive, anciens tokens `#E11D48` / `#E60023`, dégradés violets/bleus, glow/bloom, verre, HUD, serif + mono caps sur fond crème.

### 11.2 Navigation

Cinq piliers : **Accueil** (Tout / Occasion & Troc / Boutiques Neuves + Ventes Flash), **Publier** (bouton +, tunnel 3 étapes), **Mur des souhaits**, **Messages & Offres**, **Mon Djassa**. L’espace Pro/admin ajoute boutiques, finances, offres, notifications, maintenance et profil ; la sidebar doit rester défilable sur toutes les hauteurs d’écran. L’espace Livreur (v1.3) s’ajoute avec quatre écrans selon `statut_livreur` : `/livreur/attente` (`pending`), `/livreur/dashboard` (`approved`), `/livreur/refus` (`rejected`), `/livreur/suspension` (`suspended`).

### 11.3 Ressources visuelles

- Icônes Lucide sur grille 24×24, trait 2 px ; jeux : navigation, catégories, paiements.
- Illustrations onboarding 320×240, états vides 200×160, confirmation PIN 180×180 (Lottie).
- Médias : photos 1:1 ou 4:5, 1080 px, ≤ 350 Ko + miniature 400×400 ; bannières flash 1200×500 ≤ 250 Ko ; bannières Pro 1500×500 ≤ 300 Ko ; avatars 256×256 ≤ 80 Ko ; logos de paiement hauteur 28 px.
- Arborescence : `/assets/icons/{navigation,categories,payments}`, `/assets/illustrations`, `/assets/placeholders`.

---

## 12. Recette et critères d’acceptation

| Porte | Commande / contrôle | Résultat attendu |
|---|---|---|
| Build frontend | `cd frontend/web && npm run build` | Succès, chunk principal < 150 Ko |
| Stack | `docker compose config && docker compose up -d` | 9 conteneurs Up ; gateway :8080, Vite :5199 |
| Santé HTTP | `GET :5199/`, `GET :8080/api/v1/products` | 200 |
| Tests globaux | `./test/run-all.sh` | 5 suites, 51 tests / 168 assertions |
| Tests métier | `./vendor/bin/phpunit` dans chaque service | Vert, dont le test de résistance escrow indisponible |
| Audit sécurité | `./security/scripts/run-security-audit.sh` | Aucun finding bloquant |
| Contrats | `models/schemas/` vs `routes/api-gateway.routes.json` | Cohérence des champs échangés |
| Validation visuelle | Parcours navigateur : publication, achat PIN, troc, admin | Aucune erreur console bloquante ; sidebar accessible |
| Tests livreur (v1.3) | phpunit `CandidatureLivreurTest`, `EmailVerificationTest`, `LivraisonTest` ; `docker exec djassa-api-gateway-1 nginx -t` ; curl 401/403/200 ; `npm run build` ; grep tokens | Vert : 401 sans cookie, 403 si non approuvé, 200 si approuvé et propriétaire ; chunk < 150 Ko ; 0 token interdit |

**Résultats constatés (25/11/2026, branche `docs/cahier-des-charges`)** : build frontend OK (chunk principal 133,46 kB / gzip 40,99 kB) ; phpunit escrow OK 17 tests / 72 assertions ; phpunit chat OK 20 tests / 58 assertions ; phpunit auth OK 19 tests / 54 assertions ; phpunit catalogue OK 4 tests / 17 assertions ; audit sécurité sans finding bloquant. Le test `AdminCampaignTest::test_campagne_mise_en_file` a été aligné sur le garde-fou `confirm_mass` (envoi de masse) : suite verte.

**Définition de « terminé »** : exigence livrée, test automatisé correspondant vert, build vert, documentation mise à jour, aucun secret ni PIN en clair dans le code ou les réponses.

Le rendu de la vidéo promotionnelle est livré séparément dans `video/djassa-promo/` avec son `REVIEW.md`.

---

## 13. Décisions et conventions

1. Les montants sont exprimés en FCFA, arrondis à la pièce, stockés en `NUMERIC(12,2)`.
2. Les identifiants exposés publiquement sont des UUID ; aucune clé séquentielle n’est utilisée dans les contrats.
3. Le statut d’une ressource est toujours une chaîne contrainte par CHECK en base et validée côté application.
4. Toute suppression sensible passe par une modale de confirmation avec feedback utilisateur.
5. Aucun secret (clé GeniusPay, PIN, clé HMAC) ne doit être committé ; les valeurs de développement restent dans l’environnement Docker.
6. Toute évolution de contrat est d’abord déclarée dans `models/schemas/` puis dans `routes/api-gateway.routes.json`.

---

## 14. Écarts entre les documents sources et l’implémentation

| Sujet | Document source | État réel / décision | Action |
|---|---|---|---|
| SGBD | PRD : MySQL | PostgreSQL 16, Database-per-Service | Conserver PostgreSQL |
| Passerelle de paiement | PRD : Paystack | GeniusPay + webhooks HMAC | Conserver GeniusPay |
| Architecture | TRD : API Laravel monolithique | 5 microservices derrière nginx | Conserver les microservices |
| Mobile | TRD : React Native | Expo (client actif) | Conserver Expo |
| Charte | Charte historique : `#E11D48`, `#0F172A`, Plus Jakarta Sans, Inter | `#780000`, `#121212`, Space Grotesk, DM Sans | Appliquer la charte active ; mettre à jour les maquettes |
| Routes catalogue | TRD : `/products`, `/barter-offers` | `/catalog/articles`, `/troc/offres` | Utiliser les routes du gateway |
| Rôles | TRD : `user`, `pro_seller`, `admin` | `particulier`, `vendeur_pro`, `admin` | Utiliser les rôles réels |
| Statuts transaction | TRD : `held`, `released`, `refunded` | `initiated`, `held`, `released`, `refunded`, `failed`, `disputed` | `disputed` ajouté au chantier B (migration CHECK + constante modèle) |
| Polices | Charte historique | Auto-hébergées `.woff2` en local | Aucun appel Google Fonts bloquant |
| Images | GCS dans l’App Flow | `public/uploads/` du service catalogue + `/uploads/` au gateway | Conserver l’implémentation actuelle |
| Auth OTP | SMS ou e-mail selon les documents | OTP e-mail réutilisable dans Auth uniquement (Brevo propre, aucun appel Escrow), job dispatché après commit (`afterCommit()`) | Conserver e-mail ; ne pas déléguer au service escrow |
| KYC | « complet » suggéré dans certains visuels | KYC léger MVP pour les boutiques Pro (RCCM + identité du gérant) ; particuliers : e-mail vérifié par OTP | Maintenir le KYC léger en MVP (FR-07), aligner § 2.3 |
| Rôles — écart de schéma | `documents/schema_physique.sql:444` : `CHECK (role IN ('user','pro_seller','admin'))` (historique) | Migration active `services/auth-subscription-service/database/migrations/2026_11_22_000000_create_users_table.php:33` : `CHECK (role IN ('particulier','vendeur_pro','admin'))` ; défaut `particulier` (:19) | Le code fait foi : utiliser les rôles de la migration (§ 10) ; schéma physique à rafraîchir |
| FR-22 — Match automatique | `MVP / V2` ambigu | MVP : scan Redis + notification à la publication ; V2 : « Match de troc évolué » | Cadrer la frontière en FR-22 |
| Modèle économique | Non chiffré dans les sources | Champs réels `plan_abonnement` (gratuit/pro) et `offres_abonnement` | FR-48 retenue : commission 0 pour un particulier, 5 % (min. 100 FCFA) pour un vendeur Pro seulement (alignée le 2026-12-05 sur la grille validée et le code), abonnement gratuit 0 FCFA / pro 5 000 FCFA, frais GeniusPay payés par l’acheteur |
| Modération et signalement | Sommaire | FR-46/FR-47 opérationnels | FR-49 retenue avec règles par défaut : non-respect de l’intégrité, des CGU ou de la confidentialité → modération |
| Litiges | Checklist et visuels | Renvoi chantier B, pas de spec PIN dupliquée | Ajouter FR-50 |
| Conditions d’utilisation | Non documentées | Cadre CGU/confidentialité/objets interdits à valider par un juriste | FR-51 retenue avec définition par défaut, à valider par un juriste |
| Coquilles du document | — | `11.2 Navigation`, `Logs structurés`, `committé`, `exposés publiquement` | Corrigées |
| Limite de publication et de troc des particuliers | Non chiffrée dans les sources | Le code ne plafonne pas encore la publication ni le troc | FR-52 ajoutée : ~10 articles/mois et ~10 trocs/mois pour un particulier ; au-delà, souscription à l’offre `pro` requise pour débloquer ; seul l’achat reste illimité |
| Deal — accord prix et lieu de remise | Négociation libre dans le chat (`payload`) | Table `deals` dans chat-service + routes `/deals` + UI `DealCard` | FR-53 ajoutée : proposition/acceptation/contre-proposition structurées, confirmation mutuelle du troc pur ; lien structuré avec la transaction escrow via `lieu_remise` (FR-55) et `transaction_ref` (FR-56) ; report de l’écriture `lieu_remise`/`deal_id` dans escrow à un chantier dédié |
| Rôle livreur | Cahier v1.2.1 § 2.3 et `PROMPT-CHANTIERS.md:27` excluaient la livraison intégrée du V1 | v1.3 l’intègre comme extension officielle (FR-54 à FR-58) ; `PROMPT-CHANTIERS.md` et `docs/CHECKLIST-MISE-EN-LIGNE.md` réconciliés | Contradiction documentée et résolue ; le code fait foi |
| PIN — détenteur | Glossaire v1.2.1 : « remis par le vendeur à la livraison » | PIN saisi par l’acheteur après réception ; le livreur ne libère jamais les fonds | FR-57 ; glossaire et § 6.2 mis à jour |
| Livraison et mission | Aucune table ni route dans le cahier v1.2.1 | `livraisons` dans `djassa_auth_db`, `transaction_ref` UUID logique sans FK interservices, index unique **partiel** (une mission active par transaction) | FR-56 ; création admin idempotente, erreurs 404/409/503 ; statuts `refusee`/`echec` et plafond de 3 tentatives alignés sur le code au 2026-12-05 |

---

## 15. Glossaire

| Terme | Définition |
|---|---|
| **Djassa** | Marché de l’occasion et du troc, ici transposé en plateforme numérique |
| **Escrow / séquestre** | Conservation des fonds par GeniusPay jusqu’à la remise validée par PIN |
| **PIN** | Code à 4 chiffres haché, saisi par l’acheteur après réception de l’objet (remise en main propre, retrait boutique ou livreur vérifié) ; le livreur ne libère jamais les fonds (FR-57) |
| **Soulte** | Complément en FCFA ajouté à un troc |
| **Match de troc** | Correspondance automatique entre une annonce et un souhait |
| **Boutique Pro** | Vitrine vérifiée d’un commerçant, seule habilitée à vendre du neuf |
| **Database-per-Service** | Chaque microservice possède sa base et son rôle PostgreSQL, sans requête cross-service |
| **Livreur** | Compte de rôle `livreur`, promu par l’administration après candidature et vérification e-mail par OTP ; accès limité à ses propres missions |
| **Candidature livreur** | Demande autonome « Je souhaite devenir livreur », statut `pending`, `approved`, `rejected` ou `suspended`, distinct du statut global `users.statut` |
| **Mission / Livraison** | Affectation d’un livreur à une transaction, référencée par `transaction_ref` UUID logique, avec statut `proposee`, `acceptee`, `refusee`, `en_cours`, `livree` ou `annulee` |
| **transaction_ref** | UUID logique copié de la transaction escrow, sans clé étrangère interservices, unique dans `livraisons` |

---

*Document établi à partir des livrables de conception du dossier `documents/` ; toute divergence avec le dépôt est arbitrée en § 14.*
