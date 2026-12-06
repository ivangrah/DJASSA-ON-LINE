# Spécification — Séquestre, PIN, litiges (Djassa Online)

Version 0.1 (brouillon à valider) · Chantier B · Remplace FR-57 et complète § 6.4 et § 10 du cahier.
Les points marqués **[À DÉCIDER]** ont une valeur par défaut recommandée. Rien n'est inventé : tout chiffre est soit déjà dans le code, soit marqué à décider.

## 1. Principes

1. L'argent de l'acheteur est bloqué (`held`) jusqu'à la remise confirmée de l'objet.
2. Le PIN prouve la remise. Il appartient à l'acheteur et à lui seul.
3. **Le livreur ne valide jamais** : il ne voit ni PIN, ni montant, ni identité de paiement.
4. Aucune libération automatique d'argent sans preuve de remise. Dans le doute, la transaction passe en litige, jamais en libération silencieuse.
5. Chaque changement d'état est journalisé (qui, quand, pourquoi). Le PIN n'est jamais journalisé.

## 2. Modes de remise (décision validée)

Le mode est choisi avant le paiement et enregistré sur la transaction : `mode_remise ∈ {livreur, main_propre}`. Il ne change plus une fois la transaction `held`, sauf décision d'un administrateur en litige.

| Mode | Qui détient le PIN | Qui le saisit | Qui ne peut jamais le saisir |
|---|---|---|---|
| `livreur` | l'acheteur (affiché dans son application) | **l'acheteur**, dans sa propre application, après réception et vérification du colis | le livreur, le vendeur |
| `main_propre` | l'acheteur | **le vendeur**, après que l'acheteur lui a dicté le PIN en main propre | le livreur, un tiers |

Le PIN n'est montré qu'à l'acheteur, et seulement une fois la transaction passée en `held`.

## 3. Machine d'états de la transaction (`escrow_status`)

États : `initiated`, `held`, `released`, `refunded`, `failed`, `disputed`.

| De | Vers | Déclencheur | Acteur autorisé |
|---|---|---|---|
| `initiated` | `held` | webhook GeniusPay de paiement confirmé (montant et devise vérifiés) | système (webhook signé) |
| `initiated` | `failed` | paiement refusé ou délai de paiement dépassé | système |
| `held` | `released` | PIN valide, dans le bon mode | acheteur (`livreur`) ou vendeur (`main_propre`) |
| `held` | `refunded` | vendeur n'a pas livré dans le délai, ou annulation acceptée | système ou administrateur |
| `held` | `disputed` | signalement d'un problème, 5 échecs de PIN, délai de confirmation dépassé | acheteur, vendeur, système |
| `disputed` | `released` ou `refunded` | décision d'arbitrage motivée | administrateur seulement |

Toute autre transition est refusée **par l'application et par une contrainte en base**. `released`, `refunded` et `failed` sont terminaux.

## 4. Règles du PIN

- 4 chiffres générés côté serveur avec un générateur cryptographique, une seule fois par transaction.
- Stockage : haché, avec un secret serveur (pepper) lié à l'identifiant de transaction. Jamais en clair en base, dans les logs, e-mails, réponses API ou notifications.
- Le service **refuse de démarrer** si le pepper est absent ou fait moins de 32 caractères. Aucun repli sans pepper, ni pour hacher ni pour vérifier.
- **5 tentatives au total** par transaction (le compteur ne se remet pas à zéro) ; limite supplémentaire par compte et par adresse IP.
- À la 5ᵉ erreur : la transaction passe en `disputed` (motif `pin_verrouille`), les deux parties sont notifiées, un administrateur arbitre. L'argent n'est jamais bloqué sans issue.
- Le PIN ne peut pas être régénéré pendant `held`, sauf par un administrateur en litige.

## 5. Autorisations (contrôle par objet)

Les identifiants viennent uniquement du gateway (`X-User-Id`, `X-User-Role`), jamais du client.

- Valider un PIN : seul l'acteur du tableau § 2 pour **cette** transaction (`acheteur_id` ou `vendeur_id` de la ligne), jamais un autre compte.
- Lire le PIN : l'acheteur de la transaction uniquement.
- Le rôle `livreur` reçoit **403 sur toutes les routes escrow**. Ses missions ne contiennent aucune donnée de paiement.
- Arbitrage : rôle `admin` uniquement, avec motif obligatoire.

## 6. Livraison et échecs

| Situation | Effet sur la mission | Effet sur l'argent |
|---|---|---|
| Remise réussie, acheteur valide son PIN | mission `livree` | `released` |
| Acheteur absent | `echec` (`acheteur_absent`), nouvelle tentative | reste `held` |
| Acheteur refuse le colis | `echec` (`colis_refuse`) | reste `held`, puis litige ou remboursement selon la raison |
| Colis non conforme constaté | mission retenue | l'acheteur n'entre pas son PIN et appuie sur « Signaler un problème » : `disputed` |
| Nombre maximal de tentatives atteint | mission `annulee`, retour au vendeur | `refunded` |
| Livreur suspendu | missions actives `annulee`, réattribution par l'administrateur | reste `held` |

- **Nombre maximal de tentatives de livraison : 3** (validé : `Livraison::MAX_TENTATIVES` côté service auth ; reprise refusée en 409 au-delà, mission annulée avec motif).
- **Frais de livraison** : partagés entre l'acheteur et le vendeur (voir § 10). Coût d'une tentative ratée (acheteur absent) : [À DÉCIDER].
- Machine d'états des missions : `proposee → acceptee | refusee | annulee` ; `acceptee → en_cours | annulee` ; `en_cours → livree | echec` ; `echec → en_cours | annulee` ; terminaux `livree`, `refusee`, `annulee`.
- **Un seul livreur actif par mission, et un livreur peut avoir plusieurs missions : maximum 3 missions actives par livreur** (validé : `Livraison::MAX_MISSIONS_ACTIVES` ; attribution au-delà refusée en 409).

## 7. Délais (tous configurables, jamais en dur)

| Délai | Effet | Valeur |
|---|---|---|
| Paiement non confirmé | `initiated → failed` | [À DÉCIDER] |
| Vendeur n'a pas lancé la remise | `held → refunded` | [À DÉCIDER] |
| Remise faite, aucun PIN ni signalement | `held → disputed` (pas de libération automatique) | [À DÉCIDER] |
| Traitement d'un litige par l'administration | rappel et escalade | [À DÉCIDER] |

Option à trancher pour le troisième délai :
- **A (recommandée en MVP)** : passage en `disputed`, aucun argent ne bouge sans arbitrage.
- B : libération automatique au vendeur après N heures si le livreur a marqué `livree` et qu'aucun litige n'est ouvert. Plus fluide, mais un livreur et un vendeur complices pourraient libérer des fonds à tort.

## 8. Litiges

- Ouverture : l'acheteur ou le vendeur, depuis la transaction, avec un motif parmi `non_conforme`, `non_recu`, `pin_verrouille`, `autre`, et des pièces (photos, messages).
- L'administrateur voit les deux versions, décide `released` ou `refunded`, et saisit un motif. La décision est définitive et journalisée.
- Remboursement ou libération partiels : hors périmètre MVP **[À DÉCIDER]**.
- Conséquences sur le compte (avertissement, suspension d'un vendeur fautif) : [À DÉCIDER].

## 9. Troc

- **Troc avec soulte** : la soulte est séquestrée comme un paiement normal. Les deux parties sont à la fois acheteur et vendeur ; chacune a son PIN et son objet à recevoir. Les fonds sont libérés quand **les deux confirmations** sont faites.
- **Troc pur (soulte = 0)** : aucun argent, mais la même double confirmation (chaque partie confirme la réception avec son PIN). Une absence de confirmation dans le délai ouvre un litige, avec effet sur la réputation (avertissement puis suspension) **[À DÉCIDER]**.

## 10. Argent et frais (décisions validées + points ouverts)

**Décisions validées**
- Les **frais GeniusPay** sont payés par l'**acheteur** (ajoutés au prix à payer).
- Les **frais de livraison** (mode `livreur`) sont **partagés** entre l'acheteur et le vendeur.
- La **commission plateforme** est **prélevée automatiquement**, sans action manuelle.

**Notations** (en FCFA, jamais de flottant ; colonnes `NUMERIC(12,2)`)
- `P` : prix de l'objet (ou soulte pour un troc)
- `L` : frais de livraison, `L = La + Lv` (part acheteur + part vendeur), `L = 0` en main propre
- `F` : frais GeniusPay **et** frais opérateur de la gateway retenue, à la charge de l'acheteur, selon la grille validée du dépôt : **1 % + 100 XOF fixe par transaction, plus le frais opérateur de la gateway** (référence : `audits/tarifs-geniuspay-confirme_2026-12-04.md`, § Tarifs et décisions validées ; taux et fixe configurables, `services/escrow-payment-service/config/services.php` section `frais`)
- `C` : commission plateforme — **0 pour un vendeur particulier, 5 % du prix avec minimum 100 FCFA pour un vendeur Pro** (décision validée, voir tableau §10 ci-dessous)
- `T` : total payé par l'acheteur, `T = P + La + F`. Les frais étant prélevés sur le montant encaissé `T`, majoration : `T = ceil((N + fixe) / (1 − (taux GeniusPay + taux opérateur)))` avec `F = T − N` (au minimum `N` net reçu ; cas simplifié sans fixe ni frais opérateur : `T = ceil(N / 0,99)` pour 1 %)
- `N` : montant réellement bloqué (net de `F`, que GeniusPay retient), `N = P + La`

**Flux à la libération (`released`)**
- Vendeur reçoit : `P − C − Lv`
- Livreur reçoit : `L` (mode `livreur` seulement)
- Plateforme reçoit : `C`
- Invariant à tester sur chaque scénario : `N = versé au vendeur + versé au livreur + commission + remboursé`
  (vérification : `(P − C − Lv) + (La + Lv) + C = P + La = N`)

**Flux au remboursement (`refunded`)**
- L'acheteur récupère `N` (prix + sa part de livraison), la commission n'est **jamais** prélevée.
- La commission est **calculée et figée** à la création de la transaction (taux enregistré sur la ligne), mais **comptabilisée seulement à `released`**.
- Le total `T`, `F`, `La`, `Lv`, `C` et les montants versés sont affichés à l'acheteur **avant** le paiement et ne changent plus ensuite.

**Règles techniques**
- Montants en `NUMERIC(12,2)` côté base (le cahier le prévoit), mais **toujours en francs entiers** dans les calculs, aucun flottant, une seule règle d'arrondi pour tout le système.
- Montant et devise d'un webhook toujours comparés à la transaction.
- Échec du versement au vendeur ou au livreur après `released` : nouvelle tentative et alerte, sans jamais repasser la transaction en `held`.

**Propositions à valider** (valeurs de départ, toutes stockées en configuration, jamais en dur)

| # | Sujet | Proposition |
|---|---|---|
| 1 | Commission | **Validé : 0 pour un vendeur particulier ; 5 % de `P` avec minimum 100 FCFA pour un vendeur Pro**, prélevé sur la part du vendeur, configurable (`FRAIS_COMMISSION_PRO_PCT` / `FRAIS_COMMISSION_PRO_MIN`). À réévaluer après les 100 premières transactions. Référence : `audits/tarifs-geniuspay-confirme_2026-12-04.md` (décisions validées) ; calcul : `FraisService::commission()` |
| 2 | Livraison | Répartition **moitié-moitié**. Tous les montants sont en **francs entiers** : `Lv = floor(L / 2)` et `La = L − Lv` (l'acheteur paie le franc restant). |
| 3 | Frais Mobile Money de versement | À distinguer des frais opérateur **d'encaissement** validés ci-dessus (1 % + 100 XOF + frais gateway, payés par l'acheteur dans `T`). L'application éventuelle de frais aux **versements** (payouts) et leur support (proposition : celui qui reçoit) restent [À VÉRIFIER dans le contrat] : la grille du 04/12 ne les tranche pas et le code ne les déduit pas des versements à ce titre. |
| 4 | `F` si remboursement | **Rendus à l'acheteur** si la faute n'est pas la sienne (vendeur qui ne livre pas, article non conforme, litige gagné). Perdus si c'est lui qui annule sans motif ou refuse le colis. En MVP la plateforme absorbe le coût quand ce n'est pas la faute de l'acheteur, avec un suivi mensuel de ce coût. |
| 5 | Échec de livraison | Voir tableau ci-dessous. |
| 6 | Troc avec soulte | Commission calculée sur la **soulte seulement**. Pour un troc sans soulte : pas de commission en MVP, le revenu vient des abonnements Pro. [À DÉCIDER] si un montant fixe par troc réussi est souhaité. |

**Échec de livraison : qui paie le livreur**

| Cause | Livreur | Acheteur | Vendeur |
|---|---|---|---|
| Acheteur absent ou refus sans motif, 1ʳᵉ tentative | non payé, nouvelle tentative incluse dans `L` | — | — |
| Acheteur absent ou refus sans motif, tentatives épuisées | payé `L`, prélevé sur `N` | supporte toute la livraison, récupère `N − L` | récupère son article |
| Article non conforme (litige gagné par l'acheteur) | payé `L` par la plateforme en MVP | remboursé de `N` | sanction, `L` à recouvrer [À DÉCIDER] |
| Faute du livreur (retard abusif, colis perdu) | non payé | remboursé de `N` | non pénalisé |

**Ce qui n'a pas besoin d'être décidé avant d'écrire le code** : les valeurs. Le code lit une table de configuration (taux, ratio de livraison, délais) ; les tests utilisent des valeurs de test. Il faut seulement que les **règles de calcul** ci-dessus soient validées.

**Exemple chiffré (illustration pour les tests, pas des tarifs)** : vendeur Pro, `P = 20 000`, `L = 1 000`, commission 5 %.
`La = 500`, `Lv = 500`, `C = 1 000`, `N = 20 500`. À la libération : vendeur `18 500`, livreur `1 000`, plateforme `1 000`, soit `20 500 = N`. `F` s'ajoute au total payé par l'acheteur mais n'entre pas dans cette égalité.
Cas simplifié (1 % seul, sans fixe ni frais opérateur) : `T = ceil(20 500 / 0,99) = 20 708`, `F = 208`. Avec la grille validée complète (fixe 100 XOF + frais opérateur de la gateway), appliquer la formule majorée du §10 ci-dessus et la table `audits/tarifs-geniuspay-confirme_2026-12-04.md`. Si GeniusPay prélevait 1 % de `T`, il retiendrait 207,08 (arrondi 207) : le net reçu est 20 501, soit au moins `N`. Si le même 1 % s'applique aussi aux versements (hypothèse à vérifier), le vendeur reçoit `18 500 − 185 = 18 315` et le livreur `1 000 − 10 = 990`.
Contrôle à ajouter : comparer `F` calculé et le frais réellement rapporté par le webhook GeniusPay, journaliser l'écart et alerter s'il dépasse 1 FCFA.

## 11. Webhooks et services internes

- Signature HMAC-SHA256 sur le corps brut, comparée en temps constant, vérifiée **avant** tout traitement ; rejet sans signature.
- Idempotence par (fournisseur, référence, identifiant d'événement) : un événement rejoué n'a aucun effet.
- Verrou de ligne sur la transaction pour toute transition (pas de double libération en cas de requêtes simultanées).
- Appels internes signés. Un service escrow indisponible renvoie une erreur 503 explicite et ne provoque jamais de 500 dans l'administration.

## 12. Journal d'audit

Table en ajout seul : `transaction_id`, `ancien_etat`, `nouvel_etat`, `acteur_id`, `role`, `ip`, `motif`, `date`. Aucune donnée de PIN, de secret ou de numéro de compte.

## 13. Critères d'acceptation (un test chacun)

1. Le service ne démarre pas sans `PIN_PEPPER` d'au moins 32 caractères.
2. Mode `livreur` : l'acheteur valide, le vendeur et le livreur reçoivent 403.
3. Mode `main_propre` : le vendeur valide, l'acheteur et le livreur reçoivent 403.
4. Un utilisateur étranger à la transaction reçoit 403 ou 404.
5. 5 erreurs de PIN : `disputed`, notifications envoyées, 6ᵉ tentative refusée.
6. Le PIN n'apparaît ni dans les logs ni dans les réponses API de l'autre partie.
7. Toute transition interdite est refusée par l'application et par la base.
8. Deux validations simultanées du même PIN : une seule libération (test à deux connexions).
9. Webhook rejoué : aucun double effet. Webhook sans signature valide : 401.
10. Escrow indisponible : réponse 503, administration sans erreur 500.
11. Litige : seul un administrateur peut décider, avec motif, et la décision est journalisée.
12. Invariant d'argent respecté sur chaque scénario de test.

## 14. Mises à jour du cahier à prévoir (v1.4)

FR-57 (qui valide le PIN), § 6.4 (ajout de `disputed`), § 10 (`escrow_status`, rôle `livreur`, `mode_remise`), nouvelle exigence de litiges, § 14 (une ligne par changement).
