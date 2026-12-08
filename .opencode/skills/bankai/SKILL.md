---
name: bankai
description: Mode « puissance maximale » de résolution. Une tâche engagée sous bankai n'est rendue que lorsqu'elle est résolue, confirmée, testée, approuvée, re-testée et ré-approuvée par les agents concernés et le testeur ; sinon on continue de résoudre. Se déclenche quand on dit bankai, puissance maximale, « ne lâche pas », « continue jusqu'à résolution », après deux échecs consécutifs sur la même tâche, ou quand un lot critique doit être bouclé sans place pour le doute.
---

# Bankai

## Nom

`bankai` — mode puissance maximale : boucle de résolution fermée par l'approbation re-testée.

## Catégorie

Méthode de travail / contrôle qualité en boucle.

## Description

Bankai change la condition d'arrêt d'une tâche. Normalement on s'arrête quand
la réponse est produite ; sous bankai on ne s'arrête que quand la tâche est
**résolue, confirmée, testée, approuvée, re-testée et ré-approuvée** par les
agents concernés. Chaque tour de boucle produit des preuves fraîches ; une
objection rouvre un tour ; le silence sur un point ouvert n'est jamais une
approbation.

## Conditions d'activation

- L'utilisateur ou le chef demande explicitement « bankai », « puissance
  maximale », « ne lâche pas tant que ce n'est pas résolu ».
- Deux échecs consécutifs sur la même tâche (même erreur ou même test rouge).
- Lot critique ou irréversible (séquestre, PIN, auth, migration) où un doute
  non levé coûte plus cher qu'un tour de plus.

Ne pas charger bankai pour une tâche triviale déjà vérifiée : la boucle coûte
des tours et des agents.

## La boucle

1. **Tour 1..N documentés.** Chaque tour est numéroté et trace : problème visé,
   hypothèse, action faite, preuves produites, verdict. Un tour sans preuve ne
   compte pas.
2. **Preuves fraîches à chaque tour.** Une preuve d'un tour antérieur n'est
   jamais recopiée : les commandes sont rejouées (tests, build, requêtes réelles,
   diff vérifié).
3. **Approbation par les agents concernés (option A).** L'auteur de la
   modification ET les spécialistes du périmètre touché donnent chacun leur
   verdict ; le **testeur est obligatoire à chaque tour**, même si les autres
   sont verts.
4. **Re-test et ré-approbation.** Après corrections, le même lot est re-testé
   puis ré-approuvé ; une approbation obtenue avant une correction ne vaut
   plus après elle.
5. **Sortie seulement quand tout est vert.** Résolu + confirmé + testé +
   approuvé + re-testé + ré-approuvé. Sinon, on continue de résoudre.
6. **Plafond de 5 tours.** Au-delà, escalade au chef de projet avec l'état
   exact, les preuves accumulées, les objections ouvertes et les hypothèses
   déjà écartées.

## Paramètres

| Paramètre | Signification | Défaut |
|---|---|---|
| Tâche visée | Objectif vérifiable unique | Obligatoire |
| Agents concernés | Spécialistes dont le périmètre est touché | Déduit des fichiers modifiés |
| Testeur | Approbation de test à chaque tour | Obligatoire |
| Plafond | Nombre de tours avant escalade | 5 |

## Prérequis

- Une tâche dont l'élimination peut être prouvée (test, build, requête).
- Les agents concernés disponibles ; sinon bankai continue avec les agents
  présents et l'écrit noir sur blanc dans le journal.
- Aucun statut demandé sans commande exécutée dans le tour courant.

## Actions autorisées

- Relancer les preuves, corriger dans le périmètre, re-tester.
- Consulter les agents concernés et le testeur, tour après tour, par le même
  canal de délégation que d'habitude.
- Écarter une hypothèse après l'avoir testée, en la documentant comme écartée.
- Escalader au chef au plafond.

## Restrictions

- Ne jamais élargir le périmètre pour « faire passer » la boucle.
- Ne jamais déclarer une tâche terminée sur un rapport d'agent seul : la preuve
  est rejouée par celui qui valide.
- Ne jamais ignorer une objection : elle rouvre un tour, ou elle est escaladée.
- Aucun commit, push ou déploiement sans autorisation explicite.
- Jamais de secret, PIN, clé ou donnée client dans le journal, les preuves ou
  les messages.
- Bankai ne remplace aucun skill spécialisé : il s'applique par-dessus.

## Résultat attendu

Un journal de tours court et daté, la liste des objections levées, les preuves
finales rejouées du dernier tour, et un verdict explicite : terminé (tout vert)
ou escaladé au chef avec le point de blocage.

## Méthode de vérification

- [ ] Chaque tour a des preuves produites dans ce tour.
- [ ] Le testeur a donné un verdict à chaque tour.
- [ ] Une correction a été suivie d'un re-test et d'une ré-approbation.
- [ ] Aucune objection ouverte n'a disparu sans être levée ou escaladée.
- [ ] Le périmètre initial n'a pas été élargi en silence.

## Gestion des erreurs

| Erreur fréquente | Traitement |
|---|---|
| Boucle qui tourne à vide (même correctif retenté) | Écrire l'hypothèse écartée, changer d'approche au tour suivant, ou escalader |
| Agent concerné indisponible | Continuer avec les présents, l'écrire dans le journal, compenser par une preuve plus stricte |
| Preuve impossible à automatiser | Preuve manuelle documentée (commande, sortie, capture) acceptée seulement si explicite |
| Testeur en désaccord | La tâche reste ouverte ; corriger ou escalader, jamais passer outre |
| Plafond atteint | Escalade au chef avec l'état exact et les pistes restantes |
