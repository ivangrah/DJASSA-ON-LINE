# ADR 0004 — Livreur payant (5 000 FCFA/mois) et paiement à la livraison tracé en Mobile Money

- **Statut :** Acceptée (décision utilisateur 2026-12-06)
- **Date :** 2026-12-06

## Contexte

L'instantané de référence au moment de la rédaction est daté et borné : branche `main` @ `1cfdd19`, arbre de travail non committé. Les références `fichier:ligne` ci-dessous décrivent cet état de l'arbre de travail, vérifié par lectures du code le 2026-12-06 — elles ne prétendent pas décrire un état committé.

**Existant vérifié dans le dépôt :**

- **Abonnement Pro à 5 000 FCFA.** Le modèle ne connaît que deux formules (`gratuit`, `pro`) et un seul prix (`Abonnement::PRIX_PRO = 5000`) : `services/auth-subscription-service/app/Models/Abonnement.php:12-19`. Aucune formule ni aucun prix « livreur » n'existe.
- **Chaîne d'abonnement Pro complète côté backend, pensée pour le seul Pro.** Routes `formules` / `me` / `upgrade` / `cancel` (`services/auth-subscription-service/routes/api.php:72-75`) ; `upgrade` crée un abonnement `pending` à référence `DJASSA-PRO-…` puis délègue le checkout au service escrow par le port interne signé et renvoie le `payment_url` (`AbonnementController.php:52-62`, `:69-73`, client `InternalApiClient.php:36-55`) ; l'escrow initie via GeniusPay (`InternalController.php:60-63`, route interne `services/escrow-payment-service/routes/api.php:39`) ; le webhook GeniusPay publie `payment.succeeded` de type `abonnement` pour les références `DJASSA-PRO-` (`WebhookController.php:106-124`) ; `ConsumeAuthEvents` active l'abonnement pour un mois, de façon idempotente (`ConsumeAuthEvents.php:46-65`). Deux limites codées en dur : le libellé GeniusPay est « Abonnement Pro » (`InternalController.php:61`), le préfixe scindant est `DJASSA-PRO-` (`WebhookController.php:107`), et l'activation ne promeut jamais un livreur ni un admin (`ConsumeAuthEvents.php:66-74`).
- **Chaîne inaccessible aux clients aujourd'hui.** Aucune occurrence de « abonnements » dans `frontend/` (recherche vérifiée le 2026-12-06) : aucun frontend n'appelle la chaîne ci-dessus. La carte gateway ne déclare que `/auth/select-plan`, avec la note « Choix initial uniquement ; n'accorde pas d'entitlement Pro » (`routes/api-gateway.routes.json:33-38`), et aucune route `/abonnements/*` (recherche vérifiée le 2026-12-06).
- **Livreur actuellement exempté de tout plan (V1.3).** `needs_plan` exclut explicitement le livreur, avec le commentaire « Livreur exempt du choix de plan (V1.3) » (`AbonnementController.php:32-33`, doublé dans `UserResource.php:18`), et la résiliation ne dégrade jamais un livreur (`AbonnementController.php:85-88`). Le test `LivreurPlanAccessTest.php:111,116` fige `needs_plan = false` pour un livreur.
- **Candidature et approbation admin déjà en place.** Dépôt de candidature dès l'inscription (`routes/api.php:60-62` côté service auth ; `routes/api-gateway.routes.json:54-66`), gestion admin des candidatures (`routes/api.php:43-50` ; approbation déclarée `routes/api-gateway.routes.json:132-139`), promotion au rôle `livreur` après validation admin (`CandidatureLivreurService.php:103-104`). Le middleware livreur exige rôle `livreur`, candidature `APPROVED` et compte `actif` — aucun contrôle d'abonnement (`EnsureLivreurApproved.php:25-33`).
- **Aucune section livreur côté mobile.** Aucune occurrence de « livreur » dans `frontend/mobile/src` (recherche vérifiée le 2026-12-06) : la page d'inscription mobile n'offre aujourd'hui aucun parcours livreur.
- **Livraison facturée dans le séquestre ≠ paiement à la livraison.** L'escrow facture déjà une livraison (part à la charge de l'acheteur) et refuse en 422 toute livraison facturée sans livreur désigné (`PaymentController.php:71-81`, test `LivraisonCheckoutTest.php:74`). En revanche, aucune occurrence « COD » ni « paiement à la livraison » n'a été trouvée dans `frontend/mobile/src` ni dans le service escrow (recherches vérifiées le 2026-12-06) : il n'existe ni choix de paiement au checkout, ni mode hors séquestre.
- **Séquestre non prêt pour la production.** Le diagnostic escrow conclut « NO-GO production pour le circuit escrow en l'état », avec un plan P0 (PIN, webhook, concurrence, mouvements d'argent, contrat GeniusPay réel) avant tout déploiement réel (`audits/diagnostic/escrow-synthese-2026-12-05.md:12`, `:161-169`). Le présent ADR est une décision produit : il ne prétend pas que l'escrow est prêt pour la production.

## Décision

Décisions de l'utilisateur du 2026-12-06, avec l'arbitrage du chef de projet pour le point 4 (recommandation acceptée par l'utilisateur) :

1. **Le livreur paie un abonnement obligatoire de 5 000 FCFA/mois.** Une section livreur est ajoutée à la page d'inscription. Le parcours est : inscription → candidature → paiement GeniusPay → approbation admin → livreur actif. Sans abonnement actif, le livreur ne reçoit aucune mission. L'exemption livreur V1.3 est réversée : elle cesse de faire foi pour l'accès aux missions.
2. **GeniusPay devient le canal de paiement des abonnements (Pro et livreur) dans l'application mobile**, en réutilisant et étendant la chaîne backend existante décrite au contexte.
3. **Au checkout, l'acheteur choisit** entre « payer sur la plateforme » (séquestre escrow + PIN, inchangé) et « payer à la livraison ». Le paiement à la livraison n'est proposé que si un livreur Djassa est assigné à la transaction ; sans livreur assigné, seul le paiement sur la plateforme est possible.
4. **Le paiement à la livraison est encaissé en Mobile Money avec une référence Djassa tracée, à usage unique.** L'argent va de l'acheteur directement au vendeur par Mobile Money ; le livreur constate la référence, sans jamais recevoir ni transporter d'argent ni d'espèces. Le livreur ne constate pas un paiement : il constate une référence présentée par l'acheteur. Ce mode est **hors séquestre** : aucun fonds n'est bloqué par Djassa, aucun PIN n'est émis, aucune libération n'est déclenchée par Djassa.

## À mettre en place

Les points suivants sont des décisions prises, **pas** des éléments existants :

- **Formule et entitlement livreur côté auth** : formule livreur à 5 000 FCFA/mois, réversement de l'exemption V1.3 (`needs_plan`, résiliation), et contrôle « abonnement actif » ajouté aux gardes livreur et à l'attribution de missions, en plus du contrôle d'approbation existant.
- **Extension de la chaîne GeniusPay aux livreurs** : références livreur distinctes des références `DJASSA-PRO-` codées en dur (préfixe webhook, libellé, promotion), activation d'un entitlement livreur daté dans `ConsumeAuthEvents`, sans jamais promouvoir un livreur en `vendeur_pro`.
- **Déclaration gateway des routes d'abonnement** (`/abonnements/*`) dans la carte des routes et leur exposition, aujourd'hui absentes.
- **Parcours mobile** : section livreur sur la page d'inscription (inscription → candidature → paiement), paiement d'abonnement GeniusPay dans l'app (Pro et livreur), et choix du mode de paiement au checkout conditionné à l'assignation d'un livreur.
- **Mode paiement à la livraison hors séquestre** : référence Djassa à usage unique, statut de transaction distinct du séquestre, constat de la référence par le livreur assigné, et garde « livreur Djassa assigné » sur la seule option COD — sur le modèle du refus 422 déjà en place pour la livraison facturée.

## Conséquences

- **Positive :** le livreur devient un acteur contributeur et filtré — l'abonnement obligatoire précède l'approbation admin et l'accès aux missions, ce qui aligne le livreur sur le vendeur Pro (même prix, même canal GeniusPay).
- **Positive :** le paiement à la livraison reste tracé (référence Djassa à usage unique, argent en Mobile Money) sans jamais mettre d'espèces entre les mains du livreur : le risque de détournement en tournée ne naît pas.
- **Réversibilité de l'exemption V1.3 :** le changement est volontairement cassant pour le rôle livreur — `needs_plan`, la résiliation et le test `LivreurPlanAccessTest` devront être repris dans le lot backend, et le sort des livreurs déjà approuvés sous l'exemption n'est pas tranché ici (voir « Pas décidé »). Le retour à l'exemption resterait possible, mais par un nouvel ADR référençant celui-ci, pas par une réécriture silencieuse.
- **Risque COD — refus à la porte :** hors séquestre, Djassa ne détient aucun fonds à libérer ou à retenir. Si l'acheteur refuse la marchandise ou ne paie pas sur place, le vendeur et le livreur supportent le déplacement ; la référence à usage unique limite le rejeu d'une même référence, elle ne garantit ni le paiement effectif ni la qualité de la remise.
- **Risque COD — pas d'arbitrage de fonds :** un litige sur un achat payé à la livraison ne peut pas être arbitré par blocage ou reversement de fonds séquestrés, puisqu'aucun fonds n'a transité par Djassa. Seule la trace (référence, mission, constat du livreur) est mobilisable.
- **Dépendance au lot escrow P0 :** le canal GeniusPay des abonnements et le mode séquestre du checkout reposent sur le circuit que le diagnostic escrow place en NO-GO production (`audits/diagnostic/escrow-synthese-2026-12-05.md:12`, plan P0 `:161-169`, contrat GeniusPay réel `:169`). Cet ADR ne vaut pas feu vert production : la mise en production reste conditionnée à la clôture prouvée du P0.
- **Lots d'implémentation séquencés :** (1) backend auth + escrow (formule livreur, entitlement, extension de la chaîne GeniusPay, mode COD hors séquestre), (2) gateway (déclaration et exposition des routes d'abonnement), (3) mobile (inscription livreur, paiement d'abonnement, choix au checkout). Chaque lot garde ses tests ; aucun de ces lots n'est présenté comme livré par le présent ADR.

## Pas décidé

- **L'encaissement en espèces est explicitement écarté** : jamais d'espèces confiées au livreur, sous quelque forme que ce soit. Ce point est tranché, pas différé.
- **Candidature rejetée après paiement** : remboursement, crédit ou conservation de l'entitlement en cas de rejet admin post-paiement — non tranché.
- **Transition des livreurs déjà approuvés** sous l'exemption V1.3 : délai de grâce, bascule immédiate ou maintien temporaire — non tranché.
- **Économie du paiement à la livraison** : commission plateforme éventuelle, part de livraison, montant exact de la référence (prix seul ou prix + livraison), frais Mobile Money — non tranchés ici.
- **Preuve et contestation COD** : valeur probante du constat de référence, échec du paiement Mobile Money après remise, preuve de remise sans PIN, politique en cas de refus répétés à la porte — non tranchés.
- **Expiration d'abonnement livreur** : sort des missions en cours à l'expiration, renouvellement anticipé, suspension pour non-paiement — non tranchés.
- **Périmètre web** : la décision vise l'application mobile pour le paiement des abonnements ; l'inscription livreur et le choix COD côté web ne sont pas actés par le présent ADR.

## Sources

- Décisions : décision de l'utilisateur du 2026-12-06 et arbitrage du chef de projet (recommandation sur le point 4 acceptée par l'utilisateur), telles que consignées dans la mission de rédaction du présent ADR ; aucun fichier source dans le dépôt ne les porte avant cette création.
- Prix Pro et formules : `services/auth-subscription-service/app/Models/Abonnement.php:12-19`.
- Chaîne d'abonnement Pro : `services/auth-subscription-service/routes/api.php:72-75` ; `AbonnementController.php:39-74` ; `InternalApiClient.php:36-55` ; `services/escrow-payment-service/routes/api.php:37-39` ; `InternalController.php:33-34`, `:60-63` ; `WebhookController.php:106-124` ; `ConsumeAuthEvents.php:46-75`.
- Inaccessibilité côté clients : recherches « abonnements » sans occurrence dans `frontend/` et « livreur » sans occurrence dans `frontend/mobile/src` (vérifiées le 2026-12-06) ; `routes/api-gateway.routes.json:33-38` (`/auth/select-plan` seul déclaré pour les plans).
- Exemption livreur V1.3 : `AbonnementController.php:32-33`, `:85-88` ; `UserResource.php:18` ; `tests/Feature/LivreurPlanAccessTest.php:111,116`.
- Candidature et approbation : `services/auth-subscription-service/routes/api.php:43-50`, `:60-62` ; `routes/api-gateway.routes.json:54-66`, `:132-139` ; `CandidatureLivreurService.php:103-104` ; garde livreur `EnsureLivreurApproved.php:25-33`.
- Livraison facturée existante et garde livreur désigné : `services/escrow-payment-service/app/Http/Controllers/PaymentController.php:71-81` ; `tests/Feature/LivraisonCheckoutTest.php:74`.
- Verdict production de l'escrow : `audits/diagnostic/escrow-synthese-2026-12-05.md:12` (NO-GO), `:161-169` (plan P0).
- Format aligné sur `documents/adr/0001-registre-wallet-unique.md`, `documents/adr/0002-base-frais-t.md` et `documents/adr/0003-administration-mobile-backoffice.md` (titre, statut, date, contexte en existant vérifié, décision, à mettre en place, conséquences, sources).
