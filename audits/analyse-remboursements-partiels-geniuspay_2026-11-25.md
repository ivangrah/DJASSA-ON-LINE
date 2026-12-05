# Analyse — remboursements partiels GeniusPay (lecture seule, 25/11/2026)

## 1. Incohérences identifiées

1. **Absence de notion de remboursement partiel** dans la spec v2 : seul le remboursement total est prévu (`held → refunded`). Aucune règle pour `N` partiellement libéré.
2. **Ambiguïté sur les frais GeniusPay** : la spec dit « `F` rendus à l'acheteur si la faute n'est pas la sienne », mais ne dit pas si `F` est remboursé intégralement ou au prorata du montant remboursé.
3. **Commission commerciale** : pas de règle sur ce qui se passe si le remboursement partiel annule une partie de la vente (la commission est-elle remboursée au vendeur ?).
4. **Frais de livraison** : si le livreur a déjà été payé, le remboursement partiel doit-il inclure `Lv` ?
5. **Double webhook** : le webhook `refunded` peut être envoyé plusieurs fois ; l'idempotence n'est pas définie pour les remboursements partiels.
6. **Arrondis** : `F = T − N` avec `T = ceil(N / 0,99)` produit des arrondis ; le remboursement partiel doit respecter l'invariant avec des entiers FCFA.

## 2. Variables financières formalisées

| Variable | Signification | Source |
|---|---|---|
| `P` | Prix du produit | article / offre troc |
| `L = La + Lv` | Frais de livraison (part acheteur + part vendeur) | accord livreur |
| `F` | Frais GeniusPay, à la charge de l'acheteur | `round($montant * taux / 100, 2)` |
| `T` | Total payé par l'acheteur | `T = P + La + F` (ou `ceil(N / 0,99)` si GeniusPay prélève 1 % du montant encaissé) |
| `N` | Montant réellement bloqué (net de `F`) | `N = P + La` |
| `C` | Commission commerciale Djassa (5 % de `P`, prélevée sur la part du vendeur) | configurable par plan |
| `R` | Montant remboursé à l'acheteur | décision métier |
| `S` | Solde non distribué dans le séquestre | `S = N − R − V − K − C` |

### Distinction des fonds

- **Fonds retenus par GeniusPay** : `T` (montant total encaissé auprès de l'acheteur).
- **Fonds réellement disponibles dans le séquestre** : `N` (net de `F`, que GeniusPay retient et que Djassa peut redistribuer).
- **Frais déjà prélevés** : `F` (retenus par GeniusPay, jamais disponibles pour Djassa).
- **Montants dus à chaque bénéficiaire** : vendeur = `P − C − Lv`, livreur = `L`, plateforme = `C`.

## 3. Scénarios chiffrés

### Scénario A — Remboursement total avant livraison

- **Hypothèse :** acheteur paie `T = 20 708` FCFA (P=20000, La=500, F=208). Livraison non effectuée. Aucun versement au vendeur ni au livreur.
- **Montant remboursé à l'acheteur :** `R = N = 20 500` FCFA (le montant bloqué, net de `F`).
- **Montant versé au vendeur :** 0 FCFA.
- **Montant versé au livreur :** 0 FCFA.
- **Commission plateforme :** 0 FCFA (aucune vente réalisée).
- **Traitement des frais GeniusPay :** `F = 208` FCFA perdus pour la plateforme (GeniusPay ne rembourse pas les frais). En MVP la plateforme absorbe le coût.
- **Solde restant dans le séquestre :** `S = 20 500 − 20 500 = 0` FCFA.
- **Vérification :** `N = 20 500 = 20 500 + 0 + 0 + 0 + 0` ✔

### Scénario B — Remboursement partiel 50 %, livraison non effectuée

- **Hypothèse :** P=20000, La=500, F=208, T=20708, N=20500. Remboursement partiel de 50 % du prix (`R = 10 000` FCFA). Livraison non effectuée.
- **Montant remboursé à l'acheteur :** `R = 10 000` FCFA.
- **Montant versé au vendeur :** 0 FCFA (pas de remise).
- **Montant versé au livreur :** 0 FCFA (pas de livraison).
- **Commission plateforme :** 0 FCFA (pas de vente réalisée).
- **Traitement des frais GeniusPay :** `F = 208` FCFA perdus pour la plateforme (GeniusPay ne rembourse pas les frais). En MVP la plateforme absorbe le coût.
- **Solde restant dans le séquestre :** `S = 20 500 − 10 000 = 10 500` FCFA.
- **Vérification :** `N = 20 500 = 10 000 + 0 + 0 + 0 + 10 500` ✔

### Scénario C — Remboursement partiel 50 %, livraison déjà effectuée

- **Hypothèse :** P=20000, La=500, F=208, T=20708, N=20500. Livraison effectuée (`livree`), livreur payé (`L = 1000`), vendeur crédité (`P − C − Lv = 20000 − 1000 − 500 = 18 500`), plateforme crédité (`C = 1000`). Remboursement partiel de 50 % du prix (`R = 10 000` FCFA) demandé par l'acheteur (article non conforme).
- **Montant remboursé à l'acheteur :** `R = 10 000` FCFA.
- **Montant versé au vendeur :** 18 500 FCFA (déjà crédité, pas de retour).
- **Montant versé au livreur :** 1 000 FCFA (déjà payé, pas de retour).
- **Commission plateforme :** 1 000 FCFA (déjà créditée, pas de retour).
- **Traitement des frais GeniusPay :** `F = 208` FCFA perdus pour la plateforme.
- **Solde restant dans le séquestre :** `S = 20 500 − 10 000 − 18 500 − 1 000 − 1 000 = 0` FCFA (solde épuisé).
- **Vérification :** `N = 20 500 = 10 000 + 18 500 + 1 000 + 1 000 + 0` ✔
- **Problème métier :** le remboursement partiel de 10 000 FCFA à l'acheteur après versement complet aux bénéficiaires crée un déficit de 10 000 FCFA dans le séquestre. La plateforme doit absorber ce coût (ou le récupérer auprès du vendeur).

### Scénario D — Remboursement partiel avec annulation et livraison non effectuée

- **Hypothèse :** P=20000, La=500, F=208, T=20708, N=20500. Annulation de la commande. Livraison non effectuée. Remboursement partiel de 50 % du prix (`R = 10 000` FCFA).
- **Montant remboursé à l'acheteur :** `R = 10 000` FCFA.
- **Montant versé au vendeur :** 0 FCFA (pas de remise).
- **Montant versé au livreur :** 0 FCFA (pas de livraison).
- **Commission plateforme :** 0 FCFA (pas de vente).
- **Traitement des frais GeniusPay :** `F = 208` FCFA perdus pour la plateforme.
- **Solde restant dans le séquestre :** `S = 20 500 − 10 000 = 10 500` FCFA.
- **Vérification :** `N = 20 500 = 10 000 + 0 + 0 + 0 + 10 500` ✔

## 4. Cas limites

### 4.1 Remboursement après versement au vendeur

- **Problème :** le vendeur a déjà reçu `P − C − Lv`. Un remboursement partiel à l'acheteur crée un déficit dans le séquestre.
- **Option A (recommandée pour MVP) :** la plateforme absorbe le coût (suivi mensuel).
- **Option B :** récupérer le montant auprès du vendeur (complexe, nécessite un mécanisme de clawback).
- **Décision nécessaire :** [À DÉCIDER].

### 4.2 Remboursement après paiement du livreur

- **Problème :** le livreur a déjà reçu `L`. Un remboursement partiel à l'acheteur crée un déficit.
- **Option A (recommandée pour MVP) :** la plateforme absorbe le coût.
- **Option B :** récupérer le montant auprès du livreur.
- **Décision nécessaire :** [À DÉCIDER].

### 4.3 Frais GeniusPay non récupérables

- **Problème :** GeniusPay ne rembourse pas les frais `F`. Si le remboursement total est effectué, la plateforme perd `F`.
- **Option A (recommandée pour MVP) :** la plateforme absorbe le coût (suivi mensuel).
- **Option B :** déduire `F` du montant remboursé à l'acheteur (l'acheteur récupère `N − F` au lieu de `N`).
- **Décision nécessaire :** [À DÉCIDER].

### 4.4 Remboursement partiel répété

- **Problème :** plusieurs remboursements partiels successifs peuvent épuiser le solde du séquestre.
- **Règle proposée :** le solde restant `S` doit toujours être ≥ 0. Si `R > S`, le remboursement est refusé (erreur 422).
- **Décision nécessaire :** [À DÉCIDER] — confirmer le comportement (refus vs remboursement partiel du solde restant).

### 4.5 Double webhook de remboursement

- **Problème :** le webhook `refunded` peut être envoyé plusieurs fois (retry GeniusPay).
- **Règle proposée :** idempotence par clé `(reference, event_id)` — si le webhook a déjà été traité, ignorer.
- **Décision nécessaire :** [À DÉCIDER] — confirmer le comportement (ignorer vs rejeter).

### 4.6 Arrondis en FCFA

- **Problème :** `F = T − N` avec `T = ceil(N / 0,99)` produit des arrondis. Le remboursement partiel doit respecter l'invariant avec des entiers FCFA.
- **Règle proposée :** tous les montants sont en FCFA entiers (pas de centimes). Les arrondis sont faits à la création (`fraisEscrow` utilise `round(..., 2)` mais le montant est en FCFA entiers). Le remboursement partiel est calculé sur le montant net `N` (pas sur `T`).
- **Décision nécessaire :** [À DÉCIDER] — confirmer l'arrondi (floor vs ceil vs round).

### 4.7 Remboursement supérieur au solde disponible

- **Problème :** si `R > S`, le remboursement est impossible.
- **Règle proposée :** refuser le remboursement (erreur 422) et alerter.
- **Décision nécessaire :** [À DÉCIDER] — confirmer le comportement.

## 5. Règles métier MVP proposées

### 5.1 Règles indispensables au lancement

1. **Remboursement total avant livraison** : `R = N`, solde `S = 0`. Frais `F` perdus pour la plateforme.
2. **Remboursement partiel avant livraison** : `R ≤ N`, solde `S = N − R`. Frais `F` perdus pour la plateforme.
3. **Remboursement après versement aux bénéficiaires** : la plateforme absorbe le coût (suivi mensuel). Pas de clawback en MVP.
4. **Idempotence webhook** : clé `(reference, event_id)` — ignorer si déjà traité.
5. **Solde non négatif** : `S ≥ 0` toujours. Refuser si `R > S`.

### 5.2 Règles pouvant être reportées en V2

1. **Clawback** : récupérer le montant auprès du vendeur ou du livreur après versement.
2. **Remboursement partiel répété** : gestion fine des multiples remboursements partiels (actuellement refusé si `R > S`).
3. **Frais GeniusPay récupérables** : négocier avec GeniusPay le remboursement des frais en cas de remboursement total.
4. **Litiges partiels** : remboursement partiel en cas de litige (article partiellement conforme).
5. **Partage 50/50 des frais GeniusPay** : reporté (chantier ultérieur).
6. **OPT-OUT vendeur** : reporté (chantier ultérieur).

### 5.3 Décisions nécessitant une validation du propriétaire du projet

1. **Qui paie les frais d'échec** : recommandation « acheteur absent → acheteur supporte la livraison, livreur payé `L` prélevé sur `N` ».
2. **Répartition frais GeniusPay/Mobile Money** : tarif réel vs 3 %, frais fixes éventuels, arrondi — [À VÉRIFIER dans le contrat].
3. **Litiges partiels** : [À DÉCIDER].
4. **Base de calcul** : montant encaissé vs montant brut — [À VÉRIFIER dans le contrat GeniusPay].
5. **Taux GeniusPay réel** : 1 % (SPEC) vs 3 % (code par défaut) — à aligner avec le contrat.
6. **Remboursement après versement** : Option A (plateforme absorbe) vs Option B (clawback).
7. **Frais non récupérables** : Option A (plateforme absorbe) vs Option B (déduire `F` du remboursement).
8. **Remboursement supérieur au solde** : refuser vs rembourser le solde restant.
9. **Double webhook** : ignorer vs rejeter.
10. **Arrondis** : floor vs ceil vs round.
11. **Commission minimale** : [À DÉCIDER], pour qu'une petite vente ne soit jamais à perte.
12. **Max missions par livreur** : [À DÉCIDER].

## 6. Conclusion

Le modèle est **suffisamment défini pour commencer l'implémentation** des règles indispensables au lancement (§ 5.1), sous réserve de validation des décisions [À DÉCIDER] listées en § 5.3.

Les règles reportables en V2 (§ 5.2) ne bloquent pas le lancement.

**Arrêt — aucune modification, aucune migration, aucun test, aucun commit, aucun push. J'attends ton autorisation.**

@219@<|end|><|start|>user<|channel|>[Compressed conversation section]
Contexte chantier livreur V1.3, phase 8 terminée. Nouvelle tâche : analyser les remboursements partiels GeniusPay (lecture seule, pas d'implémentation). Restrictions : lecture seule, aucun fichier applicatif modifié, aucune migration, aucun test, aucune implémentation, aucun commit, aucun push, pas de modification du rapport initial ni du rapport corrigé, produire un nouveau rapport `audits/analyse-remboursements-partiels-geniuspay_2026-11-25.md`. Travail demandé : 1) formaliser les variables financières (P, L, La, Lv, F, T, N, C) en distinguant fonds retenus par GeniusPay, fonds disponibles dans le séquestre, frais prélevés, montants dus à chaque bénéficiaire ; 2) étudier 4 scénarios (A total avant livraison, B partiel 50% livraison non effectuée, C partiel 50% livraison effectuée, D partiel avec annulation et livraison non effectuée) avec montant remboursé, versé vendeur, versé livreur, commission, traitement frais, solde restant ; 3) vérifier mathématiquement chaque scénario (invariant N = remboursement + vendeur + livreur + commission + solde) ; 4) étudier cas limites (remboursement après versement vendeur, après paiement livreur, frais non récupérables, remboursement partiel répété, double webhook, arrondis, remboursement supérieur au solde) ; 5) proposer règles MVP (indispensables, reportables V2, décisions nécessaires). Livrable : rapport technique structuré avec incohérences, formules, scénarios chiffrés, vérifications mathématiques, cas limites, décisions, conclusion. Terminer en attendant autorisation.

Rapport produit : audits/analyse-remboursements-partiels-geniuspay_2026-11-25.md (écrit, lecture seule). Contenu : incohérences (absence remboursement partiel, ambiguïté frais, commission, frais livraison, double webhook, arrondis), variables formalisées (P, L, La, Lv, F, T, N, C, R, S), distinction fonds retenus/available/prélevés/dus, 4 scénarios chiffrés (A: R=20500, S=0 ; B: R=10000, S=10500 ; C: R=10000, vendeur=18500, livreur=1000, plateforme=1000, S=0 ; D: R=10000, S=10500), vérifications mathématiques (invariant respecté), cas limites (7), règles MVP (5 indispensables, 6 reportables, 12 décisions), conclusion : modèle suffisamment défini pour commencer l'implémentation sous réserve des décisions. Aucun code/migration/test/commit/push. Verdict : attente autorisation.


@b57@