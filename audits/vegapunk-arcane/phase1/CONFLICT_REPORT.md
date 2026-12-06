# CONFLICT_REPORT — Phase 1 VEGAPUNK + ARCANE ENGINE

> Conflits, recouvrements et risques identifiés entre les systèmes demandés et l'architecture existante. **Aucun point ci-dessous ne bloque une Phase 2 additive** ; ceux marqués « autorisation » exigent une décision explicite avant toute modification d'un composant existant.

## 1. Conflits structurels

| # | Conflit | Gravité | Traitement proposé (Phase 2) |
|---|---|---|---|
| C1 | **Double orchestrateur** : STELLA (central complémentaire) face à `chef-de-projet` (primary existant) — deux « centres » peuvent se contredire sur qui décide | Moyenne | STELLA en `mode: all`, jamais primary par défaut, jamais dans `default_agent` ; invoqué explicitement par le chef ou l'utilisateur. Le chef reste l'arbitre des livraisons |
| C2 | **Satellites vs spécialistes existants** : SHAKA≈backend, LILITH≈cybersecurite, EDISON≈frontend/déploiement, PYTHAGORAS≈dba/chef, ATLAS≈backend/testeur en exécution, YORK≈déploiement — créer 6 agents dédiés dupliquerait les rôles et diluerait les responsabilités | Moyenne | Alias documentés sur les agents existants ; nouveaux agents uniquement si un manque est prouvé par un test (Phase 6) |
| C3 | **Triple mémoire** : glossaire (append-only) + audits datés + mémoire volatile du bridge agence — PUNK RECORDS ne doit pas devenir une 4ᵉ mémoire concurrente | Moyenne | PUNK RECORDS = convention d'usage du glossaire (mémoire projet existante + slug global pour les procédures communes) ; audits et bridge conservent leurs rôles |
| C4 | **Chemins de skills globaux absolus et spécifiques à Djassa** dans `~/.config/opencode/opencode.jsonc` (`skills:` pointe sur `/home/aizen/DJASSA ON LINE/.opencode/skills` et `.../skills/`) : la « globalité » actuelle dépend de ce checkout ; sur une autre machine, ces chemins seraient morts | Moyenne | Ne pas étendre le patron ; les skills VEGAPUNK/ARCANE vivront dans le dossier skills **global** (`~/.config/opencode/skills/`). Le nettoyage des chemins absolus = modification de config existante → **autorisation requise** (lot séparé) |
| C5 | **Dérive projet ↔ global** : les agents existent en deux copies (projet + global) ; toute édition future d'un seul côté crée deux vérités (déjà régie par `install-global.sh` avec sauvegardes datées) | Faible | Procédure : éditer le projet, relancer `install-global.sh` ; STELLA suivra la même procédure |

## 2. Conflits de mécanismes

| # | Point | Détail | Traitement |
|---|---|---|---|
| C6 | **Commandes `/invoke`, `/ultimate` non prouvées** | Aucune commande personnalisée n'existe dans cet environnement (ni dossier `commands/`, ni champ `command`) ; la documentation V2 décrit un mécanisme, mais ce build ne l'a pas démontré localement | Vérification en projet temporaire en Phase 2 (doc officielle relue) ; si non supporté : repli skills `arcane-invocation`/`arcane-ultimate`, jamais de documentation mensongère |
| C7 | **Barrier vs permissions actuelles** | Les 9 agents ont `edit`/`shell` en allow sur `*` ; une vraie barrière (deny sur `.env`, configs, suppressions) exige de durcir des fichiers d'agents **existants** | Proposition Phase 2 (règles ordonnées V2 par ressource) ; application = **autorisation requise** (modification d'instructions existantes) |
| C8 | **Espace de noms des skills saturé** | 428 skills inventoriés (242 projet + 168 `.agents` + 14 globaux + 4 racine) : risque de mauvaise activation et de collisions de noms | Préfixe obligatoire `arcane-` / `vegapunk-` ; descriptions déclencheuses précises ; aucun skill toujours-actif ajouté aux corps d'agents existants |
| C9 | **Profondeur de délégation = 1** | Une chaîne STELLA → spécialiste → sous-agent est refusée par la plateforme (observé pendant la formation) | Coordination plate : STELLA/chef dispatchent directement les spécialistes ; Ultimate ne promet pas d'imbrication |
| C10 | **Quota modèle gratuit par défaut** | `provider.free-limit` (429) observé sur le modèle par défaut pendant les lots agence ; contournement actuel : repli `opencode/tinsel-alpha-free` | Ultimate/Clone en headless doivent prévoir le repli modèle explicite ; ne jamais promettre une exécution longue sans ce garde-fou |

## 3. Risques de sécurité liés à l'extension

- **MCP/plugins/dépendances** : aucun n'est installé par les systèmes demandés en v1 additive ; toute installation future = Niveau 3 (autorisation explicite, revue cybersecurite préalable — recommandation déjà actée : ne rien installer sans évaluation).
- **Mémoire** : PUNK RECORDS ne doit jamais contenir de secret/PIN/donnée client ; le glossaire refuse déjà les motifs secrets en `add` (exit 2 vérifié à la lecture du CLI) — la convention Phase 2 le rappelle et l'étend aux deux systèmes.
- **Automatisation** : une incantation (`/ultimate`, `agence`) ne vaut jamais autorisation générale — les niveaux de sécurité Phase 5 de la mission restent la règle (suppressions, configs, migrations destructives, dépendances = autorisation explicite).

## 4. Points non conflictuels confirmés

- Aucun agent ou skill existant n'a besoin d'être supprimé, remplacé ou modifié pour la Phase 2 minimale (nouveaux fichiers uniquement).
- Aucune intégration Ollama n'existe → rien à préserver ni à casser de ce côté.
- Le glossaire couvre déjà le besoin « mémoire séparée par projet » ; les audits couvrent la traçabilité.
- L'agence virtuelle (bridge/UI) est un consommateur du CLI, pas un concurrent de l'orchestration : VEGAPUNK/ARCANE s'y brancheront comme des capacités supplémentaires du chef, pas comme un second runtime.

## 5. Décisions demandées à l'utilisateur (arbitrage Phase 1)

1. **D1 — STELLA** : valider un agent complémentaire `mode: all` (recommandé) plutôt que six satellites dédiés ; satellites = alias sur les agents existants.
2. **D2 — Commandes slash** : autoriser la vérification du mécanisme de commandes personnalisées en projet temporaire ; si non supporté, accepter le repli skills (recommandé).
3. **D3 — Barrier** : autoriser la *proposition* de règles deny (Phase 2, lecture seule) ; l'*application* aux agents existants fera l'objet d'une demande séparée.
4. **D4 — Chemins de skills globaux absolus** : différer leur nettoyage (modification de config) à un lot dédié sur autorisation.
