#!/usr/bin/env python3
"""Harnais de tests VEGAPUNK + ARCANE — Djassa Online (Phase 6, lecture seule).

Zéro dépendance externe (bibliothèque standard uniquement). Ce harnais ne
lance aucun agent OpenCode : il contrôle des fichiers (existence, contenu,
frontmatter, sections, isolation des mémoires glossaire, absence de secret
basique, non-régression minimale des composants existants).

Usage :
    python3 audits/vegapunk-arcane/tests/test_vegapunk_arcane.py [--phase vegapunk|arcane|all] [--racine <dépôt>]

Phases :
    vegapunk : contrôles STELLA / skill vegapunk / skill punk-records +
               contrôles communs. Les skills arcane-* absents sont rapportés
               « EN ATTENTE » (pas un échec) ; s'ils sont présents mais
               incomplets, c'est un FAIL.
    arcane   : mêmes contrôles + skills arcane-* exigés (absence = FAIL).
    all      : idem arcane (défaut).

Code de sortie : 0 si aucun FAIL (les « EN ATTENTE » ne font pas échouer),
1 sinon. Chaque contrôle affiche une ligne PASS / FAIL / EN ATTENTE détaillée.
"""

import argparse
import json
import re
import sys
import unicodedata
from pathlib import Path

# --------------------------------------------------------------------------
# Référentiels de contrôle
# --------------------------------------------------------------------------

PERMISSIONS_STELLA = [
    "edit", "shell", "webfetch", "websearch", "subagent",
    "skill", "read", "glob", "grep", "question",
]

SATELLITES = ["SHAKA", "LILITH", "EDISON", "PYTHAGORAS", "ATLAS", "YORK"]

# Correspondance satellite -> agents associés (contrôle souple : le nom du
# satellite et au moins un agent associé dans le même fichier source).
CORRESPONDANCE_SATELLITES = {
    "SHAKA": ["backend"],
    "LILITH": ["cybersecurite"],
    "EDISON": ["frontend-uiux", "deploiement-cloud-ia"],
    "PYTHAGORAS": ["dba"],
    "ATLAS": ["testeur", "backend"],
    "YORK": ["deploiement-cloud-ia"],
}

# Liste attendue des skills arcane-* (sans le préfixe « arcane- »).
ARCANE_ATTENDUS = [
    "invocation", "clone", "grimoire", "alchemy", "barrier",
    "fusion", "chronos", "magic-analysis", "ultimate",
]

# Les 9 agents projet existants (non-régression).
AGENTS_PROJET = [
    "backend", "chef-de-projet", "cybersecurite", "dba",
    "deploiement-cloud-ia", "frontend-uiux", "reseau", "secretaire", "testeur",
]

# Sections requises des skills (recherche souple : mots-clés normalisés,
# insensibles à la casse et aux accents). Chaque entrée = (libellé humain,
# alternatives normalisées acceptées).
SECTIONS_SKILL = [
    ("Nom", ["nom"]),
    ("Catégorie", ["categorie"]),
    ("Description", ["description"]),
    ("Conditions d'activation", ["conditions d'activation", "condition d'activation", "activation"]),
    ("Paramètres", ["parametre"]),
    ("Prérequis", ["prerequis"]),
    ("Actions autorisées", ["actions autorisees", "actions"]),
    ("Restrictions", ["restriction"]),
    ("Résultat attendu", ["resultat attendu", "resultat"]),
    ("Méthode de vérification", ["methode de verification", "verification"]),
    ("Gestion des erreurs", ["gestion des erreurs", "erreurs"]),
]

# Regex secrets basiques (motif secret/PIN simple : on cherche des valeurs
# ressemblant à des secrets, pas le mot « secret » ou « PIN » seul, qui
# apparaît légitimement dans les règles « jamais de secret »).
MOTIF_CLE_PRIVEE = re.compile(r"BEGIN .*PRIVATE KEY")
MOTIF_CLE_API = re.compile(r"sk-[A-Za-z0-9]{20,}")
MOTIF_MOT_DE_PASSE = re.compile(r"(?i)password\s*=\s*(\S+)")
VALEURS_VIDES = {
    "", '""', "''", "vide", "vides", "null", "none", "exemple", "example",
    "xxx", "xxxx", "xxxxx", "***", "...", "<vide>", "[vide]",
}


# --------------------------------------------------------------------------
# Petits utilitaires
# --------------------------------------------------------------------------

def sans_accents(texte: str) -> str:
    """Minuscules sans accents, pour recherches souples."""
    decompose = unicodedata.normalize("NFD", texte)
    sans_marques = "".join(c for c in decompose if unicodedata.category(c) != "Mn")
    return sans_marques.lower()


def lire(chemin: Path) -> str:
    try:
        return chemin.read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""


def extraire_frontmatter(texte: str) -> str:
    """Retourne le bloc frontmatter (entre les deux premiers ---), ou ''."""
    lignes = texte.splitlines()
    if not lignes or lignes[0].strip() != "---":
        return ""
    bloc = []
    for ligne in lignes[1:]:
        if ligne.strip() == "---":
            return "\n".join(bloc)
        bloc.append(ligne)
    return ""


def est_mention_regle(ligne: str) -> bool:
    """True si la ligne énonce la règle « jamais de secret » (pas une valeur)."""
    normalisee = sans_accents(ligne)
    parle_secret = "secret" in normalisee or "pin" in normalisee
    parle_interdiction = (
        "jamais" in normalisee or "interdit" in normalisee
        or "interdiction" in normalisee or "aucun secret" in normalisee
    )
    return parle_secret and parle_interdiction


def trouver_secrets(texte: str):
    """Retourne (faux_positifs_exclus, vrais_motifs) ligne par ligne.

    Les mentions de la règle « jamais de secret » et les exemples vides
    (password= suivi d'une valeur vide ou d'un placeholder) sont exclus.
    """
    exclus = []
    trouves = []
    for numero, ligne in enumerate(texte.splitlines(), start=1):
        motifs = []
        if MOTIF_CLE_PRIVEE.search(ligne):
            motifs.append("clé privée")
        if MOTIF_CLE_API.search(ligne):
            motifs.append("clé API probable (sk-...)")
        match = MOTIF_MOT_DE_PASSE.search(ligne)
        if match:
            valeur = match.group(1).strip("\"'")
            if valeur.lower() not in VALEURS_VIDES and not valeur.startswith("<"):
                motifs.append("password=<valeur>")
        if not motifs:
            continue
        if est_mention_regle(ligne):
            exclus.append((numero, ", ".join(motifs)))
        else:
            trouves.append((numero, ", ".join(motifs)))
    return exclus, trouves


class Rapport:
    """Accumule les contrôles et affiche PASS / FAIL / EN ATTENTE."""

    def __init__(self):
        self.controles = []  # (statut, libellé, détail)

    def _ajouter(self, statut, libelle, detail=""):
        self.controles.append((statut, libelle, detail))
        suffixe = f" — {detail}" if detail else ""
        print(f"[{statut}] {libelle}{suffixe}")

    def ok(self, libelle, detail=""):
        self._ajouter("PASS", libelle, detail)

    def echec(self, libelle, detail=""):
        self._ajouter("FAIL", libelle, detail)

    def attente(self, libelle, detail=""):
        self._ajouter("EN ATTENTE", libelle, detail)

    def bilan(self):
        passes = sum(1 for s, _, _ in self.controles if s == "PASS")
        echecs = sum(1 for s, _, _ in self.controles if s == "FAIL")
        attentes = sum(1 for s, _, _ in self.controles if s == "EN ATTENTE")
        total = len(self.controles)
        print()
        print("=== Résumé ===")
        print(f"PASS       : {passes}")
        print(f"FAIL       : {echecs}")
        print(f"EN ATTENTE : {attentes}")
        print(f"Total      : {total} contrôles")
        if echecs:
            print(f"Résultat   : ÉCHEC ({echecs} FAIL) — code de sortie 1")
        elif attentes:
            print("Résultat   : SUCCÈS avec éléments en attente — code de sortie 0")
        else:
            print("Résultat   : SUCCÈS — code de sortie 0")
        return 1 if echecs else 0


# --------------------------------------------------------------------------
# Contrôles unitaires réutilisables
# --------------------------------------------------------------------------

def controler_sections(texte: str, prefixe: str, rapport: Rapport):
    normalise = sans_accents(texte)
    for libelle_section, alternatives in SECTIONS_SKILL:
        trouve = any(alt in normalise for alt in alternatives)
        libelle = f"{prefixe} — section « {libelle_section} »"
        if trouve:
            rapport.ok(libelle)
        else:
            rapport.echec(libelle, "aucun mot-clé correspondant (recherche souple)")


def controler_frontmatter(texte: str, prefixe: str, rapport: Rapport):
    bloc = extraire_frontmatter(texte)
    if not bloc:
        rapport.echec(f"{prefixe} — frontmatter", "bloc --- … --- introuvable en tête de fichier")
        rapport.echec(f"{prefixe} — frontmatter name", "absent (pas de frontmatter)")
        rapport.echec(f"{prefixe} — frontmatter description", "absent (pas de frontmatter)")
        return
    for champ in ("name", "description"):
        if re.search(rf"(?m)^\s*{champ}\s*:\s*\S+", bloc):
            rapport.ok(f"{prefixe} — frontmatter {champ}")
        else:
            rapport.echec(f"{prefixe} — frontmatter {champ}", f"champ « {champ}: » absent ou vide")


def controler_secret_fichier(chemin: Path, prefixe: str, rapport: Rapport):
    """Un contrôle PASS/FAIL par fichier présent (les absents sont déjà FAIL)."""
    if not chemin.is_file():
        return
    texte = lire(chemin)
    exclus, trouves = trouver_secrets(texte)
    libelle = f"secret — {prefixe}"
    if trouves:
        detail = "; ".join(f"ligne {n} ({m})" for n, m in trouves[:5])
        rapport.echec(libelle, f"motif(s) suspect(s) : {detail}")
    else:
        detail = f"aucun motif secret basique dans {chemin.name}"
        if exclus:
            detail += f" ({len(exclus)} mention(s) de règle « jamais de secret » exclue(s))"
        rapport.ok(libelle, detail)


# --------------------------------------------------------------------------
# Blocs de contrôles
# --------------------------------------------------------------------------

def controler_stella(chemin: Path, prefixe: str, rapport: Rapport):
    """Retourne le texte de STELLA s'il est présent, sinon None."""
    if not chemin.is_file():
        rapport.echec(f"{prefixe} — existe", f"fichier absent : {chemin}")
        return None
    rapport.ok(f"{prefixe} — existe", str(chemin))
    texte = lire(chemin)
    bloc = extraire_frontmatter(texte)
    zone_permissions = bloc if bloc else texte

    if re.search(r"(?m)^\s*mode\s*:\s*all\s*$", texte):
        rapport.ok(f"{prefixe} — mode: all présent")
    else:
        rapport.echec(f"{prefixe} — mode: all présent", "ligne « mode: all » introuvable")
    if re.search(r"(?m)^\s*mode\s*:\s*primary\b", texte):
        rapport.echec(f"{prefixe} — mode: primary absent", "mode: primary présent (interdit pour STELLA)")
    else:
        rapport.ok(f"{prefixe} — mode: primary absent")

    for action in PERMISSIONS_STELLA:
        if re.search(rf"action\s*:\s*{re.escape(action)}\b", zone_permissions):
            rapport.ok(f"{prefixe} — permission « {action} »")
        elif re.search(rf"(?m)^\s*-\s*{re.escape(action)}\s*$", zone_permissions):
            rapport.ok(f"{prefixe} — permission « {action} »")
        elif re.search(rf"\b{re.escape(action)}\b", zone_permissions):
            rapport.ok(f"{prefixe} — permission « {action} »", "(mot présent dans le frontmatter)")
        else:
            rapport.echec(f"{prefixe} — permission « {action} »", "action absente du frontmatter")

    normalise = sans_accents(texte)
    for section in ("Collaboration entre agents", "Compétence Plan"):
        if sans_accents(section) in normalise:
            rapport.ok(f"{prefixe} — section « {section} »")
        else:
            rapport.echec(f"{prefixe} — section « {section} »", "section introuvable")

    for satellite in SATELLITES:
        if re.search(rf"\b{satellite}\b", texte, flags=re.IGNORECASE):
            rapport.ok(f"{prefixe} — satellite {satellite} mentionné")
        else:
            rapport.echec(f"{prefixe} — satellite {satellite} mentionné", "nom absent du fichier")
    return texte


def controler_correspondance_satellites(candidats, rapport: Rapport):
    """candidats : liste de (libellé, texte) des fichiers sources présents."""
    presents = [(lib, txt) for lib, txt in candidats if txt is not None]
    if not presents:
        rapport.echec(
            "correspondance satellites — source présente",
            "aucun des fichiers sources (stella projet/global, skill vegapunk) n'existe",
        )
        return
    for satellite, agents in CORRESPONDANCE_SATELLITES.items():
        # Contrôle souple : satellite + au moins un agent associé dans le même fichier.
        source_ok = None
        for libelle_source, texte in presents:
            if not re.search(rf"\b{satellite}\b", texte, flags=re.IGNORECASE):
                continue
            for agent in agents:
                if re.search(rf"\b{re.escape(agent)}\b", texte, flags=re.IGNORECASE):
                    source_ok = (libelle_source, agent)
                    break
            if source_ok:
                break
        libelle = f"correspondance satellite {satellite} -> {'/'.join(agents)}"
        if source_ok:
            rapport.ok(libelle, f"satellite et agent « {source_ok[1]} » dans {source_ok[0]}")
        else:
            rapport.echec(
                libelle,
                "satellite et agent associé jamais réunis dans un même fichier source",
            )


def controler_skill(chemin: Path, prefixe: str, rapport: Rapport):
    """Retourne le texte du skill s'il est présent, sinon None (1 FAIL)."""
    if not chemin.is_file():
        rapport.echec(f"{prefixe} — existe", f"fichier absent : {chemin}")
        return None
    rapport.ok(f"{prefixe} — existe", str(chemin))
    texte = lire(chemin)
    controler_frontmatter(texte, prefixe, rapport)
    controler_sections(texte, prefixe, rapport)
    return texte


def controler_vegapunk(texte, rapport: Rapport):
    if texte is None:
        return
    for version in ("V1", "V2", "V3", "V4", "V5", "V6"):
        if re.search(rf"\b{version}\b", texte, flags=re.IGNORECASE):
            rapport.ok(f"skill vegapunk — mention {version}")
        else:
            rapport.echec(f"skill vegapunk — mention {version}", "étape absente du skill")


def controler_punk_records(texte, rapport: Rapport):
    if texte is None:
        return
    normalise = sans_accents(texte)
    if "glossaire" in normalise:
        rapport.ok("skill punk-records — mention glossaire interdimensionnel")
    else:
        rapport.echec("skill punk-records — mention glossaire interdimensionnel", "mot « glossaire » absent")
    if "append-only" in normalise or "append only" in normalise:
        rapport.ok("skill punk-records — append-only mentionné")
    else:
        rapport.echec("skill punk-records — append-only mentionné", "ni « append-only » ni « append only »")
    secret_interdit = "secret" in normalise and any(
        mot in normalise for mot in ("interdit", "interdiction", "jamais", "aucun")
    )
    if secret_interdit:
        rapport.ok("skill punk-records — interdiction de secret mentionnée")
    else:
        rapport.echec(
            "skill punk-records — interdiction de secret mentionnée",
            "mention « secret » + interdiction (jamais/interdit) introuvable",
        )


def controler_arcane(home: Path, phase: str, rapport: Rapport):
    """En phase vegapunk, l'absence = EN ATTENTE ; présent incomplet = FAIL."""
    for nom in ARCANE_ATTENDUS:
        chemin = home / ".config" / "opencode" / "skills" / f"arcane-{nom}" / "SKILL.md"
        prefixe = f"skill arcane-{nom}"
        if not chemin.is_file():
            if phase == "vegapunk":
                rapport.attente(f"{prefixe} — existe", f"pas encore livré (phase vegapunk) : {chemin}")
            else:
                rapport.echec(f"{prefixe} — existe", f"fichier absent : {chemin}")
            continue
        rapport.ok(f"{prefixe} — existe", str(chemin))
        texte = lire(chemin)
        controler_frontmatter(texte, prefixe, rapport)
        controler_sections(texte, prefixe, rapport)
        controler_secret_fichier(chemin, prefixe, rapport)


def controler_isolation_memoires(racine: Path, rapport: Rapport):
    donnees = racine / "glossaire-interdimensionnel" / "donnees"
    slug_projet = "djassa-online"
    dossier_projet = donnees / slug_projet

    # Découverte dynamique des autres slugs (slug global vegapunk-arcane…).
    autres_slugs = []
    if donnees.is_dir():
        autres_slugs = sorted(
            p.name for p in donnees.iterdir()
            if p.is_dir() and p.name != slug_projet
        )

    def lire_projet(slug):
        chemin = donnees / slug / "projet.json"
        if not chemin.is_file():
            return None, chemin
        return lire(chemin), chemin

    contenu_projet, chemin_projet = lire_projet(slug_projet)
    if contenu_projet is None:
        rapport.echec(f"isolation mémoires — {slug_projet}/projet.json existe", f"absent : {chemin_projet}")
    else:
        rapport.ok(f"isolation mémoires — {slug_projet}/projet.json existe", str(chemin_projet))

    if not autres_slugs:
        rapport.echec(
            "isolation mémoires — slug global distinct découvert",
            "aucun dossier sous glossaire-interdimensionnel/donnees/ autre que djassa-online",
        )
    else:
        rapport.ok(
            "isolation mémoires — slug global distinct découvert",
            f"autre(s) slug(s) : {', '.join(autres_slugs)}",
        )

    def canonique(texte_json):
        try:
            return json.dumps(json.loads(texte_json), sort_keys=True, ensure_ascii=False)
        except (ValueError, TypeError):
            return texte_json

    for slug in autres_slugs:
        contenu, chemin = lire_projet(slug)
        if contenu is None:
            rapport.echec(f"isolation mémoires — {slug}/projet.json existe", f"absent : {chemin}")
            continue
        rapport.ok(f"isolation mémoires — {slug}/projet.json existe", str(chemin))
        if contenu_projet is not None and canonique(contenu) != canonique(contenu_projet):
            rapport.ok(f"isolation mémoires — projet.json distincts ({slug_projet} vs {slug})")
        elif contenu_projet is not None:
            rapport.echec(
                f"isolation mémoires — projet.json distincts ({slug_projet} vs {slug})",
                "contenus JSON identiques",
            )

    # Aucun motif secret basique dans les jsonl d'aucun slug découvert.
    slugs_a_balayer = [slug_projet, *autres_slugs]
    for slug in slugs_a_balayer:
        dossier = donnees / slug
        fichiers = sorted(dossier.glob("*.jsonl")) if dossier.is_dir() else []
        if not dossier.is_dir():
            rapport.echec(f"isolation mémoires — jsonl {slug}", f"dossier absent : {dossier}")
            continue
        suspects = []
        for fichier in fichiers:
            _, trouves = trouver_secrets(lire(fichier))
            suspects.extend((fichier.name, n, m) for n, m in trouves)
        if suspects:
            detail = "; ".join(f"{f}:{n} ({m})" for f, n, m in suspects[:5])
            rapport.echec(f"isolation mémoires — aucun secret dans les jsonl {slug}", detail)
        else:
            rapport.ok(
                f"isolation mémoires — aucun secret dans les jsonl {slug}",
                f"{len(fichiers)} fichier(s) jsonl balayé(s), motifs basiques uniquement",
            )

    # Comptage de lignes > 0 pour djassa-online.
    if dossier_projet.is_dir():
        total_lignes = 0
        for fichier in sorted(dossier_projet.glob("*.jsonl")):
            total_lignes += sum(1 for ligne in lire(fichier).splitlines() if ligne.strip())
        if total_lignes > 0:
            rapport.ok("isolation mémoires — lignes jsonl djassa-online > 0", f"{total_lignes} ligne(s) non vides")
        else:
            rapport.echec("isolation mémoires — lignes jsonl djassa-online > 0", "0 ligne non vide")
    else:
        rapport.echec("isolation mémoires — lignes jsonl djassa-online > 0", f"dossier absent : {dossier_projet}")


def controler_non_regression(racine: Path, rapport: Rapport, home: Path = None):
    for nom in AGENTS_PROJET:
        chemin = racine / ".opencode" / "agents" / f"{nom}.md"
        if chemin.is_file():
            rapport.ok(f"non-régression — agent projet {nom} existe")
        else:
            rapport.echec(f"non-régression — agent projet {nom} existe", f"absent : {chemin}")

    # Agence virtuelle : décision utilisateur « l'agence appartient à
    # OpenCode, pas au projet ». L'autorité est le template global
    # ~/.config/opencode/agence-virtuelle/ ; la copie projet est un runtime
    # régénéré, donc absente-ou-présente sont deux états légitimes. Un FAIL
    # ne doit jamais sanctionner l'absence de la copie projet.
    racine_home = home if home is not None else Path.home()
    global_server = racine_home / ".config" / "opencode" / "agence-virtuelle" / "server.js"
    global_public = racine_home / ".config" / "opencode" / "agence-virtuelle" / "public"
    projet_server = racine / "agence-virtuelle" / "server.js"
    projet_public = racine / "agence-virtuelle" / "public"

    if global_server.is_file():
        rapport.ok("non-régression — agence virtuelle globale server.js existe (template OpenCode)", f"{global_server}")
    else:
        rapport.echec("non-régression — agence virtuelle globale server.js existe (template OpenCode)", f"absent : {global_server}")

    if global_public.is_dir():
        rapport.ok("non-régression — agence virtuelle globale public/ existe (template OpenCode)", f"{global_public}")
    else:
        rapport.echec("non-régression — agence virtuelle globale public/ existe (template OpenCode)", f"absent : {global_public}")

    # Tolérance copie projet : PASS dès que le template global fait autorité,
    # que la copie projet soit absente (état normal) ou présente (runtime
    # régénéré). FAIL seulement si aucune des deux sources n'existe.
    if global_server.is_file():
        etat = "présente (runtime régénéré, toléré)" if projet_server.is_file() else "absente (état normal, template global fait foi)"
        rapport.ok("non-régression — copie projet agence server.js tolérée absente-ou-présente", etat)
    else:
        rapport.echec("non-régression — copie projet agence server.js tolérée absente-ou-présente", "ni template global ni copie projet")

    if global_public.is_dir():
        etat = "présente (runtime régénéré, toléré)" if projet_public.is_dir() else "absente (état normal, template global fait foi)"
        rapport.ok("non-régression — copie projet agence public/ tolérée absente-ou-présente", etat)
    else:
        rapport.echec("non-régression — copie projet agence public/ tolérée absente-ou-présente", "ni template global ni copie projet")

    glossaire = racine / "glossaire-interdimensionnel" / "glossaire.py"
    if glossaire.is_file():
        rapport.ok("non-régression — glossaire-interdimensionnel/glossaire.py présent")
    else:
        rapport.echec("non-régression — glossaire-interdimensionnel/glossaire.py présent", f"absent : {glossaire}")


# --------------------------------------------------------------------------
# Programme principal
# --------------------------------------------------------------------------

def racine_par_defaut() -> Path:
    # audits/vegapunk-arcane/tests/test_vegapunk_arcane.py -> racine = parents[3]
    candidat = Path(__file__).resolve().parents[3]
    if (candidat / "glossaire-interdimensionnel").is_dir():
        return candidat
    return Path.cwd()


def main(argv=None) -> int:
    parseur = argparse.ArgumentParser(
        description="Harnais de tests VEGAPUNK + ARCANE (lecture seule, zéro dépendance, aucun agent lancé)."
    )
    parseur.add_argument(
        "--phase", choices=["vegapunk", "arcane", "all"], default="all",
        help="vegapunk : arcane-* absents = EN ATTENTE ; arcane/all : arcane-* absents = FAIL (défaut : all)",
    )
    parseur.add_argument(
        "--racine", type=Path, default=None,
        help="racine du dépôt (défaut : déduite de l'emplacement de ce fichier)",
    )
    arguments = parseur.parse_args(argv)

    racine = arguments.racine.resolve() if arguments.racine else racine_par_defaut()
    home = Path.home()
    rapport = Rapport()

    print(f"Harnais VEGAPUNK+ARCANE — phase={arguments.phase} racine={racine} home={home}")
    print("(contrôles de fichiers uniquement — aucun agent lancé)")
    print()

    # --- STELLA (projet + copie globale) ---
    stella_projet = racine / ".opencode" / "agents" / "stella.md"
    stella_global = home / ".config" / "opencode" / "agents" / "stella.md"
    texte_stella_projet = controler_stella(stella_projet, "STELLA projet (.opencode/agents/stella.md)", rapport)
    texte_stella_global = controler_stella(stella_global, "STELLA global (~/.config/opencode/agents/stella.md)", rapport)

    # --- Skills vegapunk / punk-records (globaux) ---
    skill_vegapunk = home / ".config" / "opencode" / "skills" / "vegapunk" / "SKILL.md"
    skill_punk = home / ".config" / "opencode" / "skills" / "punk-records" / "SKILL.md"
    texte_vegapunk = controler_skill(skill_vegapunk, "skill vegapunk", rapport)
    controler_vegapunk(texte_vegapunk, rapport)
    texte_punk = controler_skill(skill_punk, "skill punk-records", rapport)
    controler_punk_records(texte_punk, rapport)

    # --- Correspondance satellites (stella.md ou skill vegapunk) ---
    controler_correspondance_satellites(
        [
            ("stella.md projet", texte_stella_projet),
            ("stella.md global", texte_stella_global),
            ("skill vegapunk", texte_vegapunk),
        ],
        rapport,
    )

    # --- Skills arcane-* (globaux) ---
    controler_arcane(home, arguments.phase, rapport)

    # --- Aucun secret dans les nouveaux fichiers contrôlés ---
    fichiers_controles = [
        (stella_projet, "STELLA projet"),
        (stella_global, "STELLA global"),
        (skill_vegapunk, "skill vegapunk"),
        (skill_punk, "skill punk-records"),
    ]
    for chemin, prefixe in fichiers_controles:
        controler_secret_fichier(chemin, prefixe, rapport)

    # --- Isolation des mémoires + non-régression ---
    controler_isolation_memoires(racine, rapport)
    controler_non_regression(racine, rapport, home)

    return rapport.bilan()


if __name__ == "__main__":
    sys.exit(main())
