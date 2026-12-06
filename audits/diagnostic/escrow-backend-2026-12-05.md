# Diagnostic lecture seule — fonction escrow Djassa (backend)

- **Date :** 2026-12-05
- **Mission :** audit fonctionnel/qualité, aucune modification de code.
- **Périmètre lu :** `services/escrow-payment-service/app/` en entier, `services/escrow-payment-service/routes/api.php`, contrats `models/schemas/`, `routes/api-gateway.routes.json`, appels internes référencés depuis auth/catalogue/chat, `documents/SPEC-SEQUESTRE-PIN.md`, ADR 0001/0002, `AUDIT_APPLICATION.md`. Les migrations escrow n’ont été consultées que comme preuve croisée des contraintes DB citées au point 2.
- **Skills chargées :** `laravel-microservices`, `formation-backend`.
- **Preuves :** revue statique `fichier:ligne` uniquement. Aucun test exécuté (mission lecture seule) ; les constats de concurrence portent sur le code, pas sur des tests.
- **Note de numérotation SPEC :** dans le fichier actuel, la machine d’états est au **§3** (lignes 25-38), les frais au §10, le journal d’audit au §12. Les renvois « §6 » de la mission correspondent donc au §3/§12 du document lu.

## Synthèse

Le service a une structure globalement prudente sur le payout (saga wallet ADR 0001 largement conforme, voir C1) et sur la consultation (pagination, 503). Mais le **cœur PIN/libération/webhook** contient plusieurs défauts susceptibles de bloquer définitivement des fonds ou de violer les règles de sécurité du PIN : compteur de tentatives annulé par rollback, PIN transmis par e-mail et potentiellement journalisé, acteur PIN incompatible avec le mode `livreur` de la SPEC, appels HTTP dans des transactions PG ouvertes, webhook « consommé » avant traitement réussi, arbitrage `disputed → released` inexistant.

---

## Bloquants

### B1. Le compteur de tentatives PIN est annulé par le rollback — brute-force illimité par transaction
- **Preuve :** `services/escrow-payment-service/app/Services/EscrowService.php:222-228` incrémente `pin_attempts` **dans** `DB::transaction` (ligne 189) puis lève `RuntimeException` ; Laravel rollback la transaction, donc l’incrément est perdu. Le seuil ligne 219 ne sera jamais atteint par ce chemin. Le passage en `disputed` à la 5ᵉ erreur (SPEC ligne 46) est de toute façon absent : lignes 219-220 ne font que refuser.
- **Impact :** une seule limite subsiste, le `RateLimiter` IP (lignes 184-187, 225) — contournable par rotation d’IP, absent sur le chemin interne (`InternalController.php:153` ne passe aucune IP). Contraire à SPEC lignes 45-46 et au critère d’acceptation n°5.
- **Correctif recommandé (non appliqué) :** persister le compteur hors de la transaction qui échoue (update atomique commis avant retour d’erreur, ou `increment` après rollback), implémenter le passage `disputed`/`pin_verrouille` + notification à la 5ᵉ erreur, compteur par compte en plus de l’IP.

### B2. PIN transmis par e-mail et journalisable — contraire à la SPEC ; perte définitive si l’e-mail échoue
- **Preuve :** SPEC ligne 43 : PIN « jamais en clair … dans les logs, e-mails ». Or `BrevoNotificationService.php:117,120` envoie le PIN en paramètre et dans le HTML de l’e-mail ; `BrevoNotificationService.php:28` journalise **tous les paramètres** en mode non configuré (donc le PIN en dev/log). Le webhook appelle cet envoi (`WebhookController.php:163-168`) et ignore son retour booléen. Aucun endpoint ne permet à l’acheteur de relire son PIN (SPEC ligne 54 : lecture par l’acheteur uniquement).
- **Impact :** secret confié à Brevo et à la boîte mail ; si l’envoi échoue ou si le processus meurt entre `marquerHeld` et l’e-mail (B3), le PIN en clair est perdu à jamais alors que `pin_hash` est déjà committé.
- **Correctif recommandé :** ne jamais envoyer le PIN par e-mail ; exposition uniquement dans l’app acheteur quand `held` (SPEC ligne 23) ; ne jamais journaliser les paramètres d’e-mail ; traiter l’échec de notification comme un événement rejouable avec alerte.

### B3. `marquerHeld` non atomique : course entre webhooks/appels parallèles et PIN perdu si l’HTTP catalogue échoue après l’UPDATE
- **Preuve :** `EscrowService.php:62-93` : lecture de l’état en mémoire (64-69), `update` (72-77) **sans transaction ni `lockForUpdate`**, puis appel HTTP `setArticleStatut` (79-81). Deux événements distincts (ou webhook + `hold` interne `InternalController.php:136-142`) peuvent tous deux voir `initiated`, générer deux PIN différents et s’écraser. Si l’appel catalogue lève une exception après l’UPDATE, le statut est déjà `held`, le retry retourne `null` (lignes 64-66) : le PIN n’est plus jamais émis.
- **Impact :** fonds bloqués sans PIN connu jusqu’au litige de délai ; double PIN possible en course.
- **Correctif recommandé :** transition courte avec `lockForUpdate` + vérification `peutTransitionnerVers`, génération du PIN et UPDATE dans la même transaction committée avant tout HTTP, HTTP/e-mail après commit avec rejeu possible (le rejeu ne doit pas régénérer un second PIN si un affichage existe déjà).

### B4. HTTP externes dans une transaction PG ouverte sur le chemin de libération (GeniusPay + catalogue + troc)
- **Preuve :** `EscrowService.php:189-281` : `DB::transaction` contient `geniusPay->releaseFunds()` (231), `setArticleStatut` (259), `completeOffre` (262) et `publish` Redis (264), le tout sous `lockForUpdate` (191). Si catalogue/troc lève `RuntimeException` (`InternalApiClient.php:37-44`) après un `releaseFunds` réussi côté fournisseur, la transaction PG rollback vers `held` alors que le fournisseur a libéré.
- **Impact :** violation directe de la règle « saga : aucun HTTP dans une tx ouverte » (formation-backend règle 1) ; verrou de ligne tenu pendant les timeouts (3 s + 8 s) ; divergence locale/fournisseur non rattrapable proprement (le retry rappelle `releaseFunds`, dont l’idempotence est une hypothèse, voir H3).
- **Correctif recommandé :** appliquer le même schéma 4 temps que le payout (C1) : intention/transition locales committées → appel externe hors tx avec clé → transition courte ; l’`inconnu` de `releaseFunds` doit devenir un état explicite, pas un booléen (voir H3).

### B5. Remboursement : appel GeniusPay dans la transaction PG ouverte
- **Preuve :** `EscrowService.php:399-472` : `DB::transaction` + `lockForUpdate` (401), création `demande` (439-448), appel `$this->geniusPay->refund()` (450-455), puis seulement l’application du résultat, le tout dans la même transaction.
- **Impact :** si le fournisseur rembourse puis que le commit échoue, la trace locale `demande` disparaît alors que l’argent est parti ; verrous tenus pendant l’appel. C’est l’inverse de la saga exigée (intention **committée** avant appel).
- **Correctif recommandé :** commiter la `demande` (clé unique) en tx courte, appeler GeniusPay hors tx avec la même `Idempotency-Key`, puis transition courte `reussi/echoue/inconnu` ; l’événement Redis après commit (voir M2).

### B6. Webhook : journal d’idempotence posé avant traitement — les événements « inconnus/incohérents » sont consommés pour toujours
- **Preuve :** `WebhookController.php:81-88` insère le `WebhookLog` avant `process()` ; seul un `Throwable` supprime la ligne (92-96). Un retour 404 « Transaction inconnue » (136-139), un montant incohérent (143-148) ou un reversement inconnu (232-236) gardent le log : tout rejeu du même `event_id` tombe sur `insertOrIgnore === 0` et répond `idempotent` sans jamais retraiter.
- **Impact :** un webhook livré avant que la transaction/GeniusPay soit visible, ou corrigé côté fournisseur, est perdu définitivement. Le statut `held` et le PIN ne sont jamais produits.
- **Correctif recommandé :** ne marquer l’événement comme traité qu’après succès métier connu ; sur 404/incohérence transitoire, supprimer le log (comme sur exception) ou introduire un statut `recu_en_attente`/`traite` avec reprise par la réconciliation.

### B7. Paiement « confirmé » accepté sans montant ni devise vérifiés quand le payload ne les contient pas
- **Preuve :** `WebhookController.php:440-453` retourne `null` si `amount` absent ou `montant_total` null ; l’appelant (141-148) ne rejette que `false`. Aucune vérification de devise dans `WebhookController.php` (le `currency: XOF` n’existe qu’à l’envoi, `GeniusPayService.php:91,281`). La SPEC exige montant **et** devise vérifiés (lignes 31, 128).
- **Impact :** un événement signé mais partiel/sans montant passe la transaction en `held` et déclenche l’e-mail PIN.
- **Correctif recommandé :** exiger `amount` (unité à confirmer, H2) et `currency == XOF` pour tout `payment.completed` ; sinon ignorer + alerte + log non consommé (B6).

### B8. Mode de remise absent : en mode `livreur`, l’acheteur ne peut pas valider le PIN — libération impossible
- **Preuve :** aucun champ `mode_remise` (`Transaction.php:14-23` fillable). `VerifyPinRequest.php:13` n’autorise que `vendeur_id`, et `EscrowService.php:193-194` rejette tout autre validant. La SPEC (lignes 18-21, 53) exige : mode `livreur` → l’**acheteur** valide dans son app ; mode `main_propre` → le vendeur valide. Le contrat gateway dit même l’inverse du code : « Validation PIN remise (acheteur) » (`routes/api-gateway.routes.json:279`).
- **Impact :** toute transaction avec mission livreur ne peut jamais être libérée par PIN ; seul le délai → `disputed` débloque, sans issue `released` (B9).
- **Correctif recommandé :** ajouter `mode_remise` figé à la création, autoriser l’acteur selon le tableau SPEC §2, aligner le contrat gateway, tests par mode (critères 2 et 3 de la SPEC ligne 172-173).

### B9. Litige sans issue `released` : aucun endpoint d’arbitrage administrateur
- **Preuve :** les routes admin ne contiennent que `refund`, `payout`, `webhooks` (`routes/api.php:19-23`). `verifierPin` refuse tout statut autre que `held`/`released` (212-213), et `payerBeneficiaires` exige `released` (635-637). Le remboursement depuis `disputed` existe (418), pas la libération arbitrée. Aucun endpoint d’ouverture de litige par les parties (SPEC §8, lignes 89-90) : seul le cron de délais ouvre un litige.
- **Impact :** un litige ne peut se terminer que par remboursement intégral de l’acheteur, même quand l’arbitrage juste est `released`.
- **Correctif recommandé :** endpoint admin `disputed → released|refunded` avec motif obligatoire et journal d’audit, réutilisant la répartition figée et les crédits wallet idempotents ; endpoint d’ouverture de litige acheteur/vendeur.

### B10. Réconciliation : un reversement confirmé `echoue` chez GeniusPay n’est jamais compensé au wallet
- **Preuve :** `ReconcilierEscrow.php:410-433` marque le reversement `echoue` sans appeler `compenserReversementEchoue`. Le chemin webhook, lui, compense (`WebhookController.php:290-292` → `EscrowService.php:849-878`).
- **Impact :** bénéficiaire débité du wallet (B4 ADR 0001) sans payout ni recrédit : perte sèche du montant.
- **Correctif recommandé :** faire passer la correction `echoue` de la réconciliation par la même compensation idempotente que le webhook, hors transaction.

### B11. États `inconnu` (remboursement/payout) irrécupérables automatiquement
- **Preuve :** sur timeout/5xx, `resultatMouvement` retourne `reference = null` (`GeniusPayService.php:453-457`) ; les lignes `inconnu` n’ont donc aucune référence fournisseur stockée. La réconciliation exige une référence non vide (`ReconcilierEscrow.php:282-289` remboursements, `368-377` reversements) et de toute façon les gabarits de consultation sont vides faute de documentation (`config/services.php:18-22`, `GeniusPayService.php:303-312`).
- **Impact :** tout mouvement `inconnu` reste bloqué en vérification manuelle chez le fournisseur ; ni le webhook ni la commande ne peuvent trancher seuls.
- **Correctif recommandé :** stocker la référence locale/idempotency-key émise (déjà déterministe pour le payout, `EscrowService.php:784`) et l’utiliser comme clé de consultation dès que l’endpoint fournisseur est confirmé ; documenter la procédure manuelle fournisseur en attendant.

### B12. Deux acheteurs peuvent séquestrer le même article « published »
- **Preuve :** `PaymentController.php:46-59` vérifie `statut == published` à l’initiation, sans réservation ni verrou ; `marquerHeld` ne re-vérifie pas le statut de l’article avant de le passer `reserved` (`EscrowService.php:79-81`). Aucune contrainte d’unicité « une transaction active par article » dans le modèle.
- **Impact :** deux `checkout` concurrents → deux `held` pour un même objet ; le second webhook écrase `reserved` sans alerte.
- **Correctif recommandé :** réservation atomique côté catalogue au premier checkout (statut conditionnel) ou contrainte/index unique partiel côté escrow sur les transactions actives par `article_id`, avec refus propre du second.

### B13. Remboursement après `released` sans clawback : le vendeur peut encore être payé après remboursement de l’acheteur
- **Preuve :** `EscrowService.php:421-425,497-501` autorise un remboursement « trésorerie » depuis `released` (statut terminal dans la SPEC ligne 38 et `Transaction.php:66`), plafonné aux commissions **toutes transactions confondues** (`tresorerieDisponible`, 885-897). Ce remboursement n’incrémente pas `rembourse` (504-513, source séquestre uniquement) et ne bloque pas le payout : `payerBeneficiaires` reste possible puisque le statut reste `released` (635) et la répartition effective ignore les remboursements trésorerie.
- **Impact :** l’acheteur est remboursé par la plateforme **et** le vendeur peut recevoir son payout pour le même droit — exactement le double règlement que l’ADR 0001 voulait rendre impossible.
- **Correctif recommandé :** trancher ce cas produit (est-ce un geste commercial plateforme ?) : soit interdire le remboursement trésorerie au-delà des commissions de la transaction concernée avec clawback wallet, soit le modéliser comme avance plateforme explicite bloquant tout payout ultérieur.

---

## Majeurs

### M1. Transitions d’état : la table modèle n’est appliquée que partiellement ; la contrainte DB ne protège pas le graphe
- **Preuve :** `Transaction.php:62-75` définit les transitions SPEC, mais seul `ouvrirLitige` l’utilise (`EscrowService.php:157`) ; `marquerHeld` (62-69), `marquerEchec` (929-940, sans verrou) et `marquerRemiseRequise` (100-109) testent l’état en mémoire sans `lockForUpdate`. Les CHECK migrations ne portent que sur les **valeurs** de statut (preuve croisée : `2026_11_22_000000_create_transactions_table.php:34`, `2026_11_24_000000_add_disputed_...php:26`), pas sur les couples ancien→nouveau : un `released → held` direct passerait la contrainte.
- **Correctif recommandé :** `lockForUpdate` + `peutTransitionnerVers` dans **toutes** les transitions ; trigger/contrainte DB sur le graphe si la SPEC « refusée par la base » (ligne 38) est maintenue.

### M2. Pas d’outbox : publications Redis best-effort, parfois avant commit, retour ignoré partout
- **Preuve :** `RedisStreamPublisher.php:10,22-52` documente le best-effort et retourne `false` sans file de reprise ; tous les sites d’appel ignorent le booléen (ex. `EscrowService.php:84,131,167,264,516`). Plusieurs publications sont **dans** la transaction (131, 167, 264, 516) : un rollback après publication produit un événement fantôme ; une panne Redis perd l’événement sans trace rejouable.
- **Correctif recommandé :** intention committée en base comme outbox + relais at-least-once ; consommateurs idempotents par clé (formation-backend : « jamais un publish direct »).

### M3. Aucune queue : tout le travail lent est synchrone dans la requête
- **Preuve :** aucun `Job`, `ShouldQueue` ni `dispatch` dans `app/` (recherche exhaustive). E-mails Brevo dans le webhook (`WebhookController.php:166-168`), crédits wallet en boucle dans la requête PIN (`EscrowService.php:288-298`), notifications séquentielles acheteur puis vendeur dans le cron de délais (`VerifierDelaisEscrow.php:194-229`). La réconciliation n’est même pas schedulée dans le code : seul `escrow:delais --appliquer` l’est (`bootstrap/app.php:27-32`, hors périmètre strict mais seul point de planification) ; la réconciliation dépend d’un crontab hôte documenté au README, non prouvé ici.
- **Correctif recommandé :** jobs Redis `afterCommit` pour e-mails/crédits/compensations avec `tries`/backoff explicites ; scheduler `escrow:reconcilier --corriger` dans le code.

### M4. Sémantique d’erreur : exceptions de connexion non traduites (500) et `inconnu` présentés en 422
- **Preuve :** `InternalApiClient.php:29-46` ne capture pas `ConnectionException` ; les contrôleurs n’attrapent que `RuntimeException` et répondent systématiquement 422 (`TransactionController.php:107-111,160-162,177-179`, `InternalController.php:234-236,265-267`). Un débit wallet « réponse inconnue » (503) ressort donc en 422 métier, et une panne auth après libération committée ressort en 500 (crédits `EscrowService.php:288-298` hors du `try` Runtime du contrôleur). `PaymentController.php:47,61,115` n’attrape rien : article introuvable ou GeniusPay down → 500.
- **Impact :** le client ne peut pas distinguer « refus net » de « état inconnu, réessayez » ; contredit la règle formation « `inconnu` ≠ `echoue` » côté API, alors que l’état local est correct.
- **Correctif recommandé :** traduire `ConnectionException` en `RuntimeException` code 503 dans le client interne ; mapper 503 dans les contrôleurs ; ne jamais présenter un `inconnu` comme un échec définitif.

### M5. Montants en flottant PHP partout dans les calculs, malgré `decimal:2` en base
- **Preuve :** casts `decimal:2` (`Transaction.php:30-35`, `Remboursement.php:32-35`, `Reversement.php:34-35`) mais signatures `float` systématiques : répartition (`EscrowService.php:307-357` avec `round(...,2)`), frais (`FraisService.php:32-42,74-77`), frontières (`GeniusPayService.php:47-58`, `InternalApiClient.php:107-110` double arrondi), remboursements en `numeric` validés puis castés float (`EscrowRefundRequest.php:28`, `TransactionController.php:154`, `InternalController.php:219,228`). La SPEC ligne 127 exige « francs entiers, aucun flottant, une seule règle d’arrondi ».
- **Impact :** risque faible aux montants FCFA usuels mais non-conformité explicite ; les validations `numeric` acceptent des montants fractionnaires arbitraires.
- **Correctif recommandé :** arithmétique entière en centimes (ou francs entiers) dans `FraisService`/`EscrowService`, conversion unique aux frontières déjà préparée côté auth (`montant_centimes` entier, voir C1), validation `integer` pour l’argent.

### M6. Remboursement : un `inconnu` ne réserve pas les fonds — un second remboursement peut réutiliser le même disponible
- **Preuve :** le disponible séquestre vaut `montant - rembourse` (`EscrowService.php:420`), et `rembourse` n’augmente qu’à la confirmation réussie (504-506). Après un `inconnu` committé, un second remboursement avec une autre clé peut donc rembourser à nouveau la même tranche ; à la confirmation tardive, `appliquerRemboursementReussi` additionne sans plafond (506) : `rembourse` peut dépasser `montant`.
- **Correctif recommandé :** inclure `demande`/`inconnu` dans le montant engagé comme pour la trésorerie (891-894), et borner `rembourse <= montant` par contrainte/application.

### M7. Confirmation de remboursement par webhook sans contrôle de montant, avec repli « dernier remboursement en attente »
- **Preuve :** `traiterRemboursement` (`WebhookController.php:190-214`) ne vérifie jamais le montant du payload ; `confirmerRemboursementParWebhook` (`EscrowService.php:549-555`) prend, faute de référence concordante, le plus récent `demande`/`inconnu` de la transaction.
- **Impact :** avec plusieurs remboursements en vol, le webhook peut confirmer le mauvais ; un montant fournisseur divergent n’est jamais détecté.
- **Correctif recommandé :** correspondance par référence/idempotency-key fournisseur exigée, contrôle du montant en centimes, aucun repli chronologique.

### M8. Checkout : idempotence fragile, session fournisseur sans clé d’idempotence, orphelins `initiated`
- **Preuve :** `PaymentController.php:29-33` : sans header, une clé UUID neuve est générée à chaque appel (aucune déduplication) ; avec header, déduplication par `first()` non atomique (le second parallèle heurte l’unique DB en 500). Le rejeu idempotent rend `payment_url: null` (35-41), contraire au schéma (`models/schemas/checkout.schema.json:11-14` exige une chaîne non vide). La transaction est créée (88-111) **avant** `initiate` (115) sans clé d’idempotence fournisseur (headers `GeniusPayService.php:82-97` sans `Idempotency-Key`) : si l’appel timeout après création de session, l’orphelin `initiated` sans `geniuspay_ref` reste, et l’`update` ligne 119 peut perdre une session créée.
- **Correctif recommandé :** clé obligatoire côté client, création par `firstOrCreate`/upsert sur clé unique avec rejeu renvoyant la session retrouvée par référence déterministe, `Idempotency-Key` = référence locale chez GeniusPay, marquage `failed` propre sur refus confirmé et état « initiation inconnue » sur timeout.

### M9. Détection « vendeur Pro » par heuristique sur le payload catalogue
- **Preuve :** `PaymentController.php:131-140` : Pro si `boutique_id` non vide ou `role/is_pro/vendeur_pro` présents dans la réponse catalogue. Les champs ne sont pas dans le contrat de schéma de l’article.
- **Impact :** si le catalogue ne renvoie pas ces champs, la commission Pro (5 %, min 100) tombe à 0 silencieusement ; inversement un champ parasite la déclenche.
- **Correctif recommandé :** statut Pro lu depuis le contrat catalogue versionné (ou service auth) avec test de contrat ; défaut fail-closed (commission Pro si boutique présente dans le domaine catalogue, jamais deviné).

### M10. Frais : répartition de livraison contraire à la SPEC ; imputabilité du remboursement sans effet sur les frais F
- **Preuve :** `FraisService.php:88-93` met **tout** `L` à la charge de l’acheteur (`Lv = 0`), alors que la SPEC validée dit « frais de livraison partagés » (ligne 103) et `Lv = floor(L/2)`, `La = L − Lv` (ligne 136). Le `livreur_id` fourni par le client n’est jamais vérifié (existence/rôle) : `PaymentController.php:78,108`. Par ailleurs `imputabilite` est stockée (`EscrowService.php:446`) mais ne change jamais le montant remboursé ni le sort de `F` (SPEC ligne 138 : `F` rendu si faute du vendeur, perdu si annulation acheteur ; le contrôle « frais webhook vs calculé, alerte > 1 FCFA » de la ligne 156 est absent).
- **Correctif recommandé :** aligner `repartitionLivraison` sur la règle validée ou faire évoluer la SPEC/ADR en connaissance de cause ; valider le livreur via auth ; décider et implémenter le sort de `F` au remboursement.

### M11. Relibération sur PIN rejouée : un PIN **faux** est accepté après `released` et les crédits wallet sont rejoués sans job de rattrapage
- **Preuve :** `EscrowService.php:196-210` retourne les crédits avant tout contrôle du PIN (le contrôle est ligne 222) ; le contrôleur répond alors « Code PIN valide » (`TransactionController.php:113-116`). Si le crédit initial échoue (auth down), rien ne rejoue hors d’un nouvel appel PIN manuel : aucun job, aucune réconciliation wallet (M3).
- **Impact :** message trompeur et surface d’erreur ; un crédit livreur perdu reste perdu jusqu’à ce que le vendeur retape un code.
- **Correctif recommandé :** vérifier le PIN même en rejeu (ou renvoyer un statut « déjà libéré » distinct), et persister les crédits à rejouer (outbox/job) plutôt que de dépendre d’un rejeu manuel.

### M12. Payout concurrent : l’anti-double-payout repose entièrement sur les déduplications aval, sans verrou local d’exécution
- **Preuve :** entre la phase 1 committée (`EscrowService.php:677-708`) et le débit, deux requêtes parallèles avec la même clé peuvent parcourir ensemble les étapes 2-3 (728-786) : seul le débit auth dédupliqué par clé (`:debit`) et l’`Idempotency-Key` fournisseur empêchent le doublon. Si l’étape 3 d’un bénéficiaire lève une exception non-422, le lot s’arrête après un premier bénéficiaire déjà payé et le contrôleur répond 422 global (`TransactionController.php:177-179`) alors qu’un versement a réussi.
- **Correctif recommandé :** revendication locale (`demande → en_cours` avec jeton/version) avant le débit, réponse partielle structurée par bénéficiaire avec statut HTTP agrégé explicite (503 si un `inconnu` subsiste).

### M13. Endpoints internes dangereux ou hors domaine
- **Preuve :** `hold` interne force `held` sans preuve de paiement et **jette le PIN généré** (`InternalController.php:136-142`, retour de `marquerHeld` ignoré → PIN irrécupérable, voir B2/B3). Le checkout d’abonnement réutilise la table escrow avec un vendeur UUID nul (`InternalController.php:53-59`) et aucun contrôle de montant au webhook `DJASSA-PRO-` (`WebhookController.php:107-123`, publication du payload complet ligne 116, activation par événement best-effort M2). `logWebhook` permet à tout service signé de pré-consommer un `(reference, event_id)` (`InternalController.php:196-208`).
- **Correctif recommandé :** retirer ou sécuriser `hold` (preuve de paiement exigée, PIN jamais généré sans canal de délivrance), isoler les transactions d’abonnement ou les marquer explicitement, contrôler montant/devise aussi sur `DJASSA-PRO-`, verrouiller `logWebhook` aux seuls webhooks vérifiés.

### M14. Journal d’audit SPEC absent
- **Preuve :** aucun modèle/table des transitions (acteur, rôle, IP, motif, ancien/nouvel état — SPEC lignes 165-167). Seuls `acteur_id` des remboursements/reversements et des logs applicatifs existent ; les tentatives PIN ne sont pas journalisées durablement (B1). Le rebond « qui a déclenché `hold`/`release` interne » n’est pas tracé.
- **Correctif recommandé :** table append-only des transitions alimentée dans chaque tx courte de transition, sans PIN ni secret.

### M15. Expirations et cas SPEC non livrés : `initiated` sans délai, troc à confirmation unique, annulation absente
- **Preuve :** `VerifierDelaisEscrow` ne traite que `held` (`app/Console/Commands/VerifierDelaisEscrow.php:136`) ; aucun passage `initiated → failed` par délai (SPEC ligne 78), aucun endpoint d’annulation/retour de paiement. Le troc avec soulte ne crée qu’**une** transaction à un seul PIN (`PaymentController.php:60-69`, libération sur le seul `verifierPin`), alors que la SPEC §9 (lignes 96-97) exige les deux confirmations. Un article `reserved` n’est jamais republié en cas de remboursement total (aucun appel catalogue dans `rembourser`).
- **Correctif recommandé :** délai d’expiration `initiated` dans la commande de délais, double confirmation modélisée pour les trocs (ou décision ADR contraire), libération de l’article sur remboursement total.

### M16. Statistiques admin : chargement complet en mémoire et sommes en flottant
- **Preuve :** `InternalController.php:120-133` : `select` explicite mais `->get()` sans borne (admin sans filtre = toutes les transactions), sommes `(float)` en PHP.
- **Impact :** mémoire/temps proportionnels au volume ; contredit les règles 14/20 (pagination/sélection) et M5.
- **Correctif recommandé :** agrégats SQL (`SUM`/`GROUP BY escrow_status`) en `decimal`, éventuellement cache Redis comme les autres lectures chaudes.

### M17. Frontière d’identification externe : les routes « externes » font confiance aux headers sans vérification service
- **Preuve :** `PaymentController.php:25-26`, `TransactionController.php:98,203,209-212`, `EscrowPayoutRequest.php:19` lisent `X-User-Id`/`X-User-Role` injectés par le gateway ; `routes/api.php:10-24` n’a aucun middleware d’authentification propre. Le modèle est celui de l’AGENTS.md (gateway seul émetteur), mais toute compromission d’un conteneur du réseau interne permet de forger `admin`.
- **Correctif recommandé :** à minima restreindre le port du service au gateway (réseau/compose), idéalement jeton interne signé bout-à-bout ; documenter l’hypothèse réseau comme exigence de déploiement (voir H5).

### M18. Pepper PIN : exigé seulement en production, non lié à la transaction ; rotation = PIN existants perdus
- **Preuve :** `AppServiceProvider.php:49-87` ne bloque le boot que si `app.env === production`. Hors production, `hashPin` concate le pepper même vide (`EscrowService.php:34-39`) alors que `checkPin` refuse si vide (45-53) : un PIN créé sans pepper devient invérifiable dès qu’un pepper est configuré. Le pepper n’est pas lié à l’`id` de transaction comme l’exige la SPEC ligne 43.
- **Correctif recommandé :** pepper ≥ 32 caractères exigé dans tous les environnements non-test, lié à l’identifiant de transaction, procédure de rotation documentée.

### M19. Ordre de verrouillage inversé sur la réconciliation des remboursements (risque d’interblocage)
- **Preuve :** `ReconcilierEscrow.php:324-340` verrouille le remboursement puis appelle `confirmerRemboursementParWebhook`, qui verrouille la transaction puis le remboursement (`EscrowService.php:541,574`) — ordre inverse du chemin webhook direct.
- **Impact :** deadlock possible détecté par PostgreSQL, rollback d’un des deux chemins argent.
- **Correctif recommandé :** toujours verrouiller transaction d’abord, remboursement ensuite ; ne pas imbriquer une seconde `DB::transaction` dans la première.

---

## Mineurs

- **m1. Code mort et variables inutiles :** `$total` calculé jamais utilisé (`EscrowService.php:437`) ; `FraisService::invariantRespecte` (99-102) jamais appelé dans `app/` ; méthodes Brevo `offreTrocEmail`/`boutiqueVerifieeSms`/`sendSms` sans appelant escrow ; `MaintenanceService::enable/disable` sans endpoint dans ce service. *Correctif :* supprimer ou brancher, pour ne pas entretenir de double chemin.
- **m2. Contrats incomplets :** aucun schéma `models/schemas/` pour refund/payout (requêtes et réponses) ; `webhook_payload.schema.json:17-37` ne connaît ni `refunded` ni `payout.*`, ni devise, ni unité de montant ; le JSON gateway ne déclare pas les routes internes `stats/checkout/hold/release/logWebhook/souhait-match-email` présentes dans `routes/api.php:37-49`. *Correctif :* compléter les schémas et la carte gateway (règle 4 des règles d’or).
- **m3. Surface webhook redondante :** trois chemins exposent le même contrôleur (`routes/api.php:16,31,34`) et la résolution de transaction accepte l’UUID extrait d’une référence locale (`WebhookController.php:387-392`) sans exiger la concordance avec `geniuspay_ref` stockée. *Correctif :* un seul chemin d’entrée gateway, correspondance stricte sur la référence fournisseur.
- **m4. Horodatage webhook optionnel :** `GeniusPayService.php:156-160` accepte l’absence de timestamp (rétro-compatibilité assumée lignes 150-155). La déduplication par `event_id` limite le rejeu, mais un événement rejoué avec un nouvel `event_id` et le même contenu passerait. *Correctif :* exiger le timestamp dès que le fournisseur en émet un (H2), sinon dédupliquer aussi sur `payload_hash`.
- **m5. Numéro Mobile Money non normalisé avant envoi au fournisseur :** la règle valide le format ivoirien avec indicatif (`MobileMoneyIvoirien.php:23-40`) mais le numéro brut est transmis tel quel (`GeniusPayService.php:286`). *Correctif :* envoyer la forme normalisée attendue par le contrat fournisseur (H1).
- **m6. `RedisStreamPublisher` sans timeout de lecture :** `fsockopen` borne la connexion (0,5 s, ligne 36) mais `fgets` (43) n’a pas de `stream_set_timeout`. *Correctif :* timeout de lecture explicite.
- **m7. Taux aberrants masqués au lieu d’échouer :** `FraisService.php:36` borne silencieusement le taux cumulé à 99 % ; un défaut de configuration passe inaperçu. *Correctif :* exception de démarrage/configuration plutôt que clamp.
- **m8. Reçu PDF minimal et synchrone :** `ReceiptService.php:12-21` n’affiche que le montant bloqué `N` (ni `T`, ni `F`, ni parts) et l’admin ne peut pas le télécharger (`TransactionController.php:119-124` + `isParty` 194-199 exclut l’admin, alors que `show` l’autorise ligne 90). *Correctif :* reçu complet depuis `detailFinancier`, job si le volume le justifie.
- **m9. Mode MOCK non fidèle aux invariants :** chaque appel mock génère une référence aléatoire nouvelle (`GeniusPayService.php:70,224,263`) ; un rejeu ne retrouve pas la même référence. Limité à local/testing par `isMock` (30-37), mais les tests fondés sur ce fake ne prouvent pas l’idempotence fournisseur. *Correctif :* références mock déterministes dérivées de la clé d’idempotence.
- **m10. Charte dans les e-mails héritée :** gabarit Brevo avec ancien rouge `#E11D48` (`BrevoNotificationService.php:136,197`). *Correctif :* aligner sur les tokens `#780000` lors du prochain lot touchant ces gabarits.
- **m11. Vérification livreur partielle :** le rôle `livreur` est bloqué sur `verify-pin` et `release` interne (`TransactionController.php:98`, `InternalController.php:148`) mais pas explicitement sur `checkout`/`index`/`show` ; l’effet reste nul car la consultation filtre acheteur/vendeur (`TransactionConsultationService.php:37-40`), mais la SPEC ligne 55 demande 403 sur toutes les routes escrow. *Correctif :* garde de rôle homogène en tête de chaque contrôleur externe.

---

## Conforme vérifié

- **C1. Payout = retrait du wallet, saga en 4 temps (ADR 0001).** Intention `demande` committée sous clé unique (phase 1, `EscrowService.php:677-708`), débit wallet **avant** l’appel fournisseur avec refus net 422 sans payout (728-765), appel GeniusPay hors tx avec la même clé (780-786), transition courte depuis `demande` uniquement (795-808), compensation **uniquement** sur échec confirmé, jamais sur `inconnu` (790-804, 811-815), reprise de compensation interrompue au rejeu (717-721). Côté auth, crédit/débit wallet vérifiés atomiques et idempotents par clé, montants en centimes entiers (`auth-subscription-service/.../InternalController.php:123-185,194-250`, lu en preuve croisée).
- **C2. Anti-double-libération nominal.** `verifierPin` verrouille la ligne (191) et ne rappelle pas `releaseFunds` si déjà `released` (196-210) ; les crédits wallet sont rejoués avec la même clé `(transaction, rôle)` (283-298) ; `confirmerRemise` et `ouvrirLitige` sont idempotents sous `lockForUpdate` (118-127, 152-165) ; les reversements ont une intention unique par `(transaction, rôle)` actif (685-692) appuyée par les index uniques des migrations. (Réserves : B3/B4 sur l’amont, M11 sur le rejeu.)
- **C3. Webhook : signature avant tout traitement.** HMAC-SHA256 sur le corps brut, comparaison `hash_equals`, rejet sans signature (`GeniusPayService.php:122-146`, `WebhookController.php:48-55`) ; secret absent refusé hors mock (126-137) ; déduplication `(fournisseur, référence, event_id)` par `insertOrIgnore` (80-88) appuyée par l’unique DB ; remboursement déjà `reussi` jamais recompté, `echoue` jamais requalifié (`EscrowService.php:576-590`).
- **C4. Frais ADR 0002.** Majoration `T = ceil((N + fixe) / (1 − taux))` avec 1 % + 100 XOF + taux opérateur (`FraisService.php:28-52`, `config/services.php:29-47`, grille `audits/tarifs-geniuspay-confirme_2026-12-04.md:5-19`) ; commission 0 % particulier / 5 % min 100 Pro (`FraisService.php:68-78`, config 50-52) ; montants stockés `NUMERIC(12,2)` avec CHECK de non-négativité et `montant_total >= montant` (casts `Transaction.php:30-35`, migrations croisées 000000/000008). (Réserves : M5 flottants de calcul, M10 répartition livraison.)
- **C5. Timeouts stricts (règle 18).** `connectTimeout(3)` / `timeout(8)` sur GeniusPay (`GeniusPayService.php:86-87,198-199,238-239,277-278,346-347`), appels internes signés (`InternalApiClient.php:33-34`) et Brevo (`BrevoNotificationService.php:48-49,90-91`).
- **C6. Consultation conforme.** Liste paginée (défaut 20, max 100 validé), colonnes explicites, filtrage acheteur/vendeur pour les non-admins (`TransactionConsultationService.php:17-43`, `TransactionController.php:42-62`) ; détail avec 403 pour un tiers (`TransactionController.php:90`) ; dépendance en panne → **503**, jamais 500, sur liste et détail (63-67, 84-88), conforme au critère SPEC n°10 côté escrow ; journal webhook admin paginé sur projection minimale sans payload brut (130-146).
- **C7. Délais sans libération automatique.** La commande ne fait que passer `held → disputed` (jamais `released`), lecture seule par défaut, sélection explicite bornée à 500, notifications après commit du litige sans rollback en cas d’échec d’envoi (`VerifierDelaisEscrow.php:66-100,129-153,194-229`), planifiée horaire (`bootstrap/app.php:31`).
- **C8. Réconciliation prudente (hors B10/B11).** Lecture seule par défaut, `chunkById(100)`, divergence de montant → vérification manuelle sans correction, aucune émission de mouvement d’argent (`ReconcilierEscrow.php:113-162,190-234`), rapport persisté sans PIN ni secret (474-517).
- **C9. Confidentialité du PIN dans les projections.** `pin_hash` en `$hidden` (`Transaction.php:25`), `pin_visible: false` (`TransactionResource.php:21`), génération CSPRNG `random_int` (`EscrowService.php:28-31`), PIN absent des événements Redis (vérifié sur tous les `publish` du service), destination de reversement masquée `****` + 4 derniers chiffres (`EscrowService.php:700,915-921`), pepper ≥ 32 exigé au boot en production (`AppServiceProvider.php:63-79`). (Réserves : B1/B2/M18.)
- **C10. Isolation Database-per-Service.** Aucune relation/requête vers les bases des autres services dans `app/` : les modèles ne portent que des UUID logiques (`Transaction.php:9-23`), tout effet croisé passe par `InternalApiClient` signé HMAC (`InternalApiClient.php:20-47`) ou Redis Streams. Les appels entrants authentifiés sont bien là : auth → `remise-requise/remise-confirmee/checkout` (`auth-subscription-service/app/Services/InternalApiClient.php:38,87,93`), catalogue → `stats`/`souhait-match-email` signés, chat → consommation `escrow.released` (`notification-chat-service/app/Console/Commands/ConsumeChatEvents.php:33`). Aucun appel direct chat→escrow relevé.
- **C11. Boot fail-closed en production (partiel).** Clés GeniusPay exigées (54-61) et secrets ≥ 32 caractères (63-79) dans `AppServiceProvider`, mode mock cantonné à local/testing (`GeniusPayService.php:30-37`) — correction du finding B5 de `AUDIT_APPLICATION.md:97-101` effectivement présente dans le code actuel.
- **C12. `preventLazyLoading` hors production** actif (`AppServiceProvider.php:39`), ressources sans relation chargée à la sérialisation (`TransactionResource.php:11-32`) : pas de N+1 constaté sur les listes (les seuls `get()` non bornés sont M16 et un `get()` borné par transaction au webhook, `WebhookController.php:421-429`).

---

## Hypothèses fournisseur / contrats non vérifiables ici

À distinguer des faits vérifiés ci-dessus : les points suivants dépendent de la documentation Marchand GeniusPay ou des autres services, absente du périmètre. Le code le reconnaît pour la consultation (`GeniusPayService.php:303-312` : « aucun chemin n’est donc codé en dur… TODO »).

- **H1. Endpoints et payloads GeniusPay inventés de façon défensive mais non confirmés :** `POST /payments` (montant en **centimes**, `currency: XOF`, réponse `reference|id`, `payment_url|checkout_url` — `GeniusPayService.php:88-116`), `POST /payments/{ref}/release` **et sa sémantique** (verse-t-il au bénéficiaire ou débloque-t-il vers la plateforme ? — le docblock ligne 182 dit « vers le portefeuille vendeur », point critique pour l’ADR 0001 : si le fournisseur paie déjà le vendeur, le crédit wallet + payout ultérieur doubleraient le règlement), `POST /payments/{ref}/refund`, `POST /payouts` (forme `recipient`), gabarits de consultation vides (`config/services.php:18-22`).
- **H2. Format webhook supposé :** headers `X-GeniusPay-Signature`/`X-GeniusPay-Timestamp`, vocabulaire d’événements/statuts (`WebhookController.php:36-37,315-335`), champ `amount` interprété en **centimes** (442-452) alors que `webhook_payload.schema.json` ne définit ni unité ni devise. Si l’unité réelle est le FCFA, tout paiement légitime serait rejeté « montant incohérent » (avec le log consommé, B6).
- **H3. Idempotence fournisseur supposée :** `Idempotency-Key` respectée sur refund/payout (en-têtes émis `GeniusPayService.php:235,274`) et `/release` renvoyant 200 si déjà libéré (docblock 182-183) ; `releaseFunds` ne distingue pas `inconnu` (booléen, 185-208) contrairement à `refund`/`payout`.
- **H4. Taux opérateur par défaut :** ceux de `config/services.php:35-46` recoupent la grille du 04/12 pour Wave/Paystack/Carte/CinetPay/PaiementPro/Stripe/PayPal/PAL/PawaPay ; Orange/MTN/Moov à 3,5 % ne figurent pas dans ce document (seuls opérateurs retenus listés ligne 27 du document tarifs, sans taux).
- **H5. Chaîne gateway :** les headers `X-User-*` ne sont pas falsifiables par le client et le port du service n’est pas exposé hors gateway (M17) ; le préfixe `/internal` signé par `InternalApiClient.php:27` est cohérent avec les `verify()` des services pairs, mais le stripping éventuel d’un préfixe par la gateway ne se vérifie pas dans ce périmètre.
- **H6. Double confirmation troc et effets annexes mission :** un second leg de troc ou un traitement des échecs de livraison (§6 SPEC) pourraient vivre dans troc/auth ; dans le périmètre escrow lu, rien ne les matérialise (M15).

---

## Risques résiduels et ordre de correction recommandé

1. **Avant toute mise en production :** B1, B2, B3, B8 (PIN et modes), B6/B7 (webhook), B4/B5 (HTTP en tx), B13 (double règlement post-release), H1/H2 confirmés par contrat fournisseur écrit.
2. **Ensuite :** B9 (arbitrage), B10/B11 (réconciliation complète), M2/M3 (outbox + jobs), M8/M12 (idempotence checkout/payout concurrent), M5 (entiers centimes).
3. **Enfin :** M10/M15 (alignement SPEC frais/troc/expirations ou ADR explicites), M14 (audit), M16/M17, mineurs.
4. Aucune de ces corrections n’a été appliquée : ce rapport est le seul fichier écrit de la mission, conformément au périmètre lecture seule.
