#!/usr/bin/env python3
"""Glossaire interdimensionnel : dictionnaire append-only interrogeable.

Les données vivent sous ``<racine>/donnees/<projet>/<domaine>.jsonl``
(une ligne JSON par entrée, jamais réécrite). L'index reconstruit par
``rebuild-index`` est dérivé : il ne fait jamais foi.

Garde anti-secrets (motifs cherchés dans les champs texte, valeur jamais echo) :
- clé privée : ``PRIVATE[\\s_-]+KEY`` (insensible à la casse, avec ou sans ``BEGIN``) ;
- affectation explicite : ``(?<![A-Za-z0-9])(password|passwd|pwd|mot[_-]?de[_-]?passe|api[_-]?key|secret|token|pin|authorization)["']?\\s*[:=]\\s*\\S+``
  (insensible à la casse ; le lookbehind autorise un préfixe ``_``/``-``
  type ``DB_PASSWORD=`` mais écarte « shipping: », le guillemet optionnel
  couvre ``"password": "..."``) ;
- jeton Bearer : ``\\bbearer\\s+\\S+`` (insensible à la casse) ;
- jeton JWT : ``eyJ[A-Za-z0-9_-]{8,}\\.[A-Za-z0-9_-]{8,}\\.[A-Za-z0-9_-]{8,}`` ;
- PIN de proximité : ``\\bpin\\b[^\\n]{0,24}?\\b\\d{4}\\b`` (insensible à la
  casse ; « PIN à 4 chiffres » sans suite de 4 chiffres reste accepté) ;
- jeton hexadécimal autonome long : ``\\b[0-9a-fA-F]{32,}\\b``.
Champs scannés : ``add`` titre+contenu+source+agent+tags, ``init`` nom+
description, ``verify`` re-scane chaque entrée. Aucun motif base64
générique : trop de faux positifs sur des données légitimes (URLs,
identifiants longs). Les motifs ci-dessus sont ciblés.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import unicodedata
import uuid
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

DOMAINES_DEFAUT = [
    "backend",
    "frontend",
    "dba",
    "reseau",
    "securite",
    "deploiement",
    "docs",
    "fullstack",
]

TYPES = {"erreur", "connaissance", "fonctionnalite", "decision", "terme", "correctif"}
GRAVITES = {"info", "mineure", "majeure", "critique"}

CHAMPS_REQUIS = [
    "id",
    "date",
    "projet",
    "domaine",
    "type",
    "titre",
    "contenu",
    "tags",
    "agent",
    "source",
    "gravite",
]

_MOTIF_SLUG = re.compile(r"[a-z0-9-]+")

# Bornes (alignées sur schema/entree.schema.json).
LONGUEUR_SLUG_MAX = 64
TITRE_MAX = 300
CONTENU_MAX = 10000
AGENT_SOURCE_MAX = 300
TAGS_NB_MAX = 20
TAG_MAX = 50

# Caractères C0 interdits dans titre/contenu (\n et \t autorisés).
_MOTIF_C0 = re.compile(r"[\x00-\x08\x0b-\x1f\x7f]")

# Motifs anti-secrets, documentés dans le docstring du module.
MOTIFS_SECRETS = [
    ("clé privée", re.compile(r"PRIVATE[\s_-]+KEY", re.IGNORECASE)),
    (
        "secret affecté explicitement",
        re.compile(
            r"(?<![A-Za-z0-9])(password|passwd|pwd|mot[_-]?de[_-]?passe|api[_-]?key|secret|token|pin|authorization)[\"']?\s*[:=]\s*\S+",
            re.IGNORECASE,
        ),
    ),
    ("jeton Bearer", re.compile(r"\bbearer\s+\S+", re.IGNORECASE)),
    (
        "jeton JWT",
        re.compile(r"eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}"),
    ),
    (
        "PIN associé à un code numérique",
        re.compile(r"\bpin\b[^\n]{0,24}?\b\d{4}\b", re.IGNORECASE),
    ),
    ("jeton hexadécimal long", re.compile(r"\b[0-9a-fA-F]{32,}\b")),
]


def slugify(texte):
    """Minuscules, sans accents, hors [a-z0-9] -> '-', tirets fusionnés, trim '-'."""
    if texte is None:
        return ""
    sans_accents = "".join(
        caractere
        for caractere in unicodedata.normalize("NFKD", str(texte))
        if not unicodedata.combining(caractere)
    )
    slug = re.sub(r"[^a-z0-9]+", "-", sans_accents.lower())
    return slug.strip("-")


def _sans_accents(texte):
    if texte is None:
        return ""
    return "".join(
        caractere
        for caractere in unicodedata.normalize("NFKD", str(texte))
        if not unicodedata.combining(caractere)
    )


def _normaliser(texte):
    """Normalisation de comparaison : accents retirés, casse, espaces, trim."""
    return " ".join(_sans_accents(texte).lower().split())


def _maintenant_iso():
    return datetime.now(timezone.utc).isoformat().replace("+00:00", "Z")


def _erreur(message):
    print(f"ERREUR: {message}", file=sys.stderr)


def _slug_valide(slug):
    return (
        isinstance(slug, str)
        and bool(slug)
        and len(slug) <= LONGUEUR_SLUG_MAX
        and slug not in (".", "..")
        and _MOTIF_SLUG.fullmatch(slug) is not None
    )


def _texte_a_scanner(*valeurs):
    """Texte joint des champs scannés par la garde anti-secrets (str, None, liste)."""
    morceaux = []
    for valeur in valeurs:
        if valeur is None:
            continue
        if isinstance(valeur, list):
            morceaux.extend(str(item) for item in valeur)
        else:
            morceaux.append(str(valeur))
    return "\n".join(morceaux)


def _motif_secret(texte):
    """Nom du premier motif anti-secret trouvé, ou None (la valeur n'est jamais retournée)."""
    for nom, motif in MOTIFS_SECRETS:
        if motif.search(texte):
            return nom
    return None


def _dossier_donnees(racine):
    return racine / "donnees"


def _fichiers_jsonl(donnees, projet_slug=None, domaine_slug=None):
    """Fichiers .jsonl de <projet>/<domaine>.jsonl, ordre déterministe."""
    if not donnees.is_dir():
        return []
    if projet_slug:
        dossiers = [donnees / projet_slug]
    else:
        dossiers = sorted(d for d in donnees.iterdir() if d.is_dir())
    fichiers = []
    for dossier in dossiers:
        if not dossier.is_dir():
            continue
        if domaine_slug:
            candidat = dossier / f"{domaine_slug}.jsonl"
            if candidat.is_file():
                fichiers.append(candidat)
        else:
            fichiers.extend(sorted(dossier.glob("*.jsonl")))
    return fichiers


def _iter_entrees(racine, projet_slug=None, domaine_slug=None):
    """Yield (entrée dict, chemin, ligne) ; lignes invalides/vides ignorées."""
    donnees = _dossier_donnees(racine)
    for chemin in _fichiers_jsonl(donnees, projet_slug, domaine_slug):
        try:
            with open(chemin, encoding="utf-8", errors="replace") as flux:
                for numero, ligne in enumerate(flux, start=1):
                    if not ligne.strip():
                        continue
                    try:
                        objet = json.loads(ligne)
                    except json.JSONDecodeError:
                        continue
                    if isinstance(objet, dict):
                        yield objet, chemin, numero
        except OSError:
            continue


def _selection(racine, projet_slug=None, domaine_slug=None, type_nom=None):
    entrees = []
    for entree, _chemin, _ligne in _iter_entrees(racine, projet_slug, domaine_slug):
        if type_nom and entree.get("type") != type_nom:
            continue
        entrees.append(entree)
    return entrees


def _filtres(args):
    projet_slug = slugify(args.projet) if getattr(args, "projet", None) else None
    domaine_slug = slugify(args.domaine) if getattr(args, "domaine", None) else None
    type_nom = args.type.strip().lower() if getattr(args, "type", None) else None
    return projet_slug, domaine_slug, type_nom


# --- Commandes -----------------------------------------------------------


def cmd_init(args):
    racine = Path(args.racine)
    slug = slugify(args.projet)
    if not _slug_valide(slug):
        _erreur(f"nom de projet invalide (slug vide ou > {LONGUEUR_SLUG_MAX} caractères) : ajout refusé, rien écrit")
        return 2
    nom = str(args.projet).strip()
    description = (args.description or "").strip()
    # Garde anti-secrets avant tout mkdir/écriture (exit 3, rien écrit).
    nom_motif = _motif_secret(_texte_a_scanner(nom, description))
    if nom_motif:
        _erreur(f"secret potentiel détecté ({nom_motif}) : ajout refusé")
        return 3
    dossier = _dossier_donnees(racine) / slug
    projet_json = dossier / "projet.json"
    dossier.mkdir(parents=True, exist_ok=True)
    if projet_json.is_file():
        print(f"Projet déjà existant : {dossier}")
    else:
        contenu = {
            "slug": slug,
            "nom": nom,
            "description": description,
            "date_creation": _maintenant_iso(),
            "domaines_defaut": list(DOMAINES_DEFAUT),
        }
        # Mode 'x' : jamais d'écrasement, même en cas de course.
        with open(projet_json, "x", encoding="utf-8") as flux:
            flux.write(json.dumps(contenu, ensure_ascii=False, indent=2) + "\n")
            flux.flush()
        print(f"Projet créé : {dossier}")
    for domaine in DOMAINES_DEFAUT:
        # Mode 'a' : crée si absent, ne tronque jamais l'existant.
        with open(dossier / f"{domaine}.jsonl", "a", encoding="utf-8"):
            pass
    return 0


def cmd_add(args):
    racine = Path(args.racine)
    # 1. Validation structurelle (exit 2, rien écrit).
    projet_slug = slugify(args.projet)
    if not _slug_valide(projet_slug):
        _erreur(f"projet invalide (slug vide ou > {LONGUEUR_SLUG_MAX} caractères)")
        return 2
    domaine_slug = slugify(args.domaine)
    if not _slug_valide(domaine_slug):
        _erreur(f"domaine invalide (slug vide, > {LONGUEUR_SLUG_MAX} caractères ou '.'/'..' interdit)")
        return 2
    type_nom = (args.type or "").strip().lower()
    if type_nom not in TYPES:
        _erreur(f"type invalide (attendu : {', '.join(sorted(TYPES))})")
        return 2
    titre = (args.titre or "").strip()
    if not titre:
        _erreur("titre vide")
        return 2
    contenu = (args.contenu or "").strip()
    if not contenu:
        _erreur("contenu vide")
        return 2
    if len(titre) > TITRE_MAX:
        _erreur(f"titre trop long ({TITRE_MAX} caractères maximum)")
        return 2
    if len(contenu) > CONTENU_MAX:
        _erreur(f"contenu trop long ({CONTENU_MAX} caractères maximum)")
        return 2
    if _MOTIF_C0.search(titre) or _MOTIF_C0.search(contenu):
        _erreur("caractère de contrôle interdit dans le titre ou le contenu")
        return 2
    if args.gravite is None:
        gravite = None
    else:
        gravite = str(args.gravite).strip().lower()
        if gravite not in GRAVITES:
            _erreur(f"gravité invalide (attendu : {', '.join(sorted(GRAVITES))} ou absence)")
            return 2
    agent = str(args.agent).strip() if args.agent and str(args.agent).strip() else None
    if agent is not None and len(agent) > AGENT_SOURCE_MAX:
        _erreur(f"agent trop long ({AGENT_SOURCE_MAX} caractères maximum)")
        return 2
    source = str(args.source).strip() if args.source and str(args.source).strip() else None
    if source is not None and len(source) > AGENT_SOURCE_MAX:
        _erreur(f"source trop longue ({AGENT_SOURCE_MAX} caractères maximum)")
        return 2
    # Tags construits avant la garde anti-secrets (ils sont scannés aussi).
    tags = [t.strip() for t in args.tags.split(",") if t.strip()] if args.tags else []
    if len(tags) > TAGS_NB_MAX or any(len(tag) > TAG_MAX for tag in tags):
        _erreur(f"tags invalides ({TAGS_NB_MAX} items de {TAG_MAX} caractères maximum)")
        return 2

    dossier = _dossier_donnees(racine) / projet_slug
    if not (dossier / "projet.json").is_file():
        _erreur(f"projet non initialisé : {projet_slug} (lancer 'init' d'abord)")
        return 2

    # 2. Garde anti-secrets sur titre+contenu+source+agent+tags (exit 3, rien
    # écrit ; le secret n'est jamais echo, seul le nom du motif est affiché).
    nom_motif = _motif_secret(_texte_a_scanner(titre, contenu, source, agent, tags))
    if nom_motif:
        _erreur(f"secret potentiel détecté ({nom_motif}) : ajout refusé")
        return 3

    # 3. Anti-doublon normalisé dans le même projet+domaine (exit 3).
    cle = (_normaliser(type_nom), _normaliser(titre), _normaliser(contenu))
    for existante, _chemin, _ligne in _iter_entrees(racine, projet_slug, domaine_slug):
        cle_existante = (
            _normaliser(existante.get("type")),
            _normaliser(existante.get("titre")),
            _normaliser(existante.get("contenu")),
        )
        if cle_existante == cle:
            _erreur("doublon : entrée déjà présente (même projet, domaine, type, titre, contenu)")
            return 3

    entree = {
        "id": uuid.uuid4().hex,
        "date": _maintenant_iso(),
        "projet": projet_slug,
        "domaine": domaine_slug,
        "type": type_nom,
        "titre": titre,
        "contenu": contenu,
        "tags": tags,
        "agent": agent,
        "source": source,
        "gravite": gravite,
    }
    chemin = dossier / f"{domaine_slug}.jsonl"
    # APPEND d'une seule ligne JSON, flush explicite.
    with open(chemin, "a", encoding="utf-8") as flux:
        flux.write(json.dumps(entree, ensure_ascii=False) + "\n")
        flux.flush()
    print(entree["id"])
    return 0


def cmd_search(args):
    racine = Path(args.racine)
    projet_slug, domaine_slug, type_nom = _filtres(args)
    requete = _normaliser(args.requete)
    resultats = []
    for entree in _selection(racine, projet_slug, domaine_slug, type_nom):
        if requete:
            tags_texte = " ".join(entree.get("tags") or []) if isinstance(entree.get("tags"), list) else ""
            haystacks = [
                _normaliser(entree.get("titre")),
                _normaliser(entree.get("contenu")),
                _normaliser(tags_texte),
            ]
            if not any(requete in haystack for haystack in haystacks):
                continue
        resultats.append(entree)
    if args.json_output:
        print(json.dumps(resultats, ensure_ascii=False, indent=2))
        return 0
    if not resultats:
        print("Aucun résultat.")
        return 0
    for index, entree in enumerate(resultats):
        if index:
            print()
        print(f"[{entree.get('projet', '')}/{entree.get('domaine', '')}/{entree.get('type', '')}] {entree.get('titre', '')}")
        print(f"date: {entree.get('date', '')}")
        print(f"id: {entree.get('id', '')}")
        extrait = " ".join(str(entree.get("contenu", "")).split())
        print(f"extrait: {extrait}")
    return 0


def cmd_list(args):
    racine = Path(args.racine)
    projet_slug, domaine_slug, type_nom = _filtres(args)
    entrees = _selection(racine, projet_slug, domaine_slug, type_nom)
    if args.json_output:
        print(json.dumps(entrees, ensure_ascii=False, indent=2))
        return 0
    print(f"Total : {len(entrees)}")
    if not entrees:
        print("Aucune entrée.")
        return 0
    for entree in entrees:
        id_court = str(entree.get("id", ""))[:8]
        print(
            f"[{entree.get('projet', '')}/{entree.get('domaine', '')}/{entree.get('type', '')}] "
            f"{entree.get('titre', '')} — {entree.get('date', '')} — {id_court}"
        )
    return 0


def cmd_stats(args):
    racine = Path(args.racine)
    entrees = _selection(racine)
    par_projet = dict(sorted(Counter(e.get("projet") for e in entrees if isinstance(e.get("projet"), str)).items()))
    par_domaine = dict(sorted(Counter(e.get("domaine") for e in entrees if isinstance(e.get("domaine"), str)).items()))
    par_type = dict(sorted(Counter(e.get("type") for e in entrees if isinstance(e.get("type"), str)).items()))
    if args.json_output:
        print(
            json.dumps(
                {
                    "total": len(entrees),
                    "par_projet": par_projet,
                    "par_domaine": par_domaine,
                    "par_type": par_type,
                    "projet": par_projet,
                    "domaine": par_domaine,
                    "type": par_type,
                },
                ensure_ascii=False,
                indent=2,
            )
        )
        return 0
    print(f"Total : {len(entrees)}")
    for titre, compteur in (("Par projet :", par_projet), ("Par domaine :", par_domaine), ("Par type :", par_type)):
        print()
        print(titre)
        if not compteur:
            print("  (aucun)")
        else:
            for cle, nombre in compteur.items():
                print(f"  {cle}: {nombre}")
    return 0


def cmd_verify(args):
    racine = Path(args.racine)
    donnees = _dossier_donnees(racine)
    erreurs = []
    ids_vus = {}
    fichiers = _fichiers_jsonl(donnees)
    total = 0
    for chemin in fichiers:
        try:
            flux = open(chemin, encoding="utf-8", errors="replace")
        except OSError as exc:
            erreurs.append(f"{chemin}:0: fichier illisible ({exc.strerror or exc})")
            continue
        with flux:
            for numero, ligne in enumerate(flux, start=1):
                total += 1
                if not ligne.strip():
                    erreurs.append(f"{chemin}:{numero}: ligne vide")
                    continue
                try:
                    objet = json.loads(ligne)
                except json.JSONDecodeError as exc:
                    erreurs.append(f"{chemin}:{numero}: JSON invalide ({exc.msg})")
                    continue
                contexte = f"{chemin}:{numero}"
                if not isinstance(objet, dict):
                    erreurs.append(f"{contexte}: racine JSON non-objet")
                    continue
                for champ in CHAMPS_REQUIS:
                    if champ not in objet:
                        erreurs.append(f"{contexte}: champ requis absent : {champ}")
                if any(champ not in CHAMPS_REQUIS for champ in objet):
                    erreurs.append(f"{contexte}: champ hors schéma présent")
                if "id" in objet:
                    valeur_id = objet["id"]
                    if not isinstance(valeur_id, str) or not valeur_id.strip():
                        erreurs.append(f"{contexte}: id invalide (chaîne non vide attendue)")
                    elif valeur_id in ids_vus:
                        erreurs.append(f"{contexte}: id dupliqué")
                    else:
                        ids_vus[valeur_id] = numero
                if "date" in objet and (not isinstance(objet["date"], str) or not objet["date"].strip()):
                    erreurs.append(f"{contexte}: date invalide (chaîne non vide attendue)")
                for champ in ("projet", "domaine"):
                    if champ in objet:
                        valeur = objet[champ]
                        if not isinstance(valeur, str) or not _slug_valide(valeur):
                            erreurs.append(f"{contexte}: {champ} invalide (slug [a-z0-9-]+ attendu)")
                if "type" in objet and objet["type"] not in TYPES:
                    erreurs.append(f"{contexte}: type invalide (ensemble fermé attendu)")
                for champ in ("titre", "contenu"):
                    if champ in objet and (not isinstance(objet[champ], str) or not objet[champ].strip()):
                        erreurs.append(f"{contexte}: {champ} invalide (chaîne non vide attendue)")
                if isinstance(objet.get("titre"), str) and len(objet["titre"]) > TITRE_MAX:
                    erreurs.append(f"{contexte}: titre invalide (longueur maximale dépassée)")
                if isinstance(objet.get("contenu"), str) and len(objet["contenu"]) > CONTENU_MAX:
                    erreurs.append(f"{contexte}: contenu invalide (longueur maximale dépassée)")
                if "tags" in objet and (
                    not isinstance(objet["tags"], list)
                    or any(not isinstance(t, str) for t in objet["tags"])
                    or len(objet["tags"]) > TAGS_NB_MAX
                    or any(len(t) > TAG_MAX for t in objet["tags"])
                ):
                    erreurs.append(f"{contexte}: tags invalides (liste de chaînes bornée attendue)")
                for champ in ("agent", "source"):
                    if champ in objet and objet[champ] is not None and not isinstance(objet[champ], str):
                        erreurs.append(f"{contexte}: {champ} invalide (chaîne ou null attendu)")
                    elif isinstance(objet.get(champ), str) and len(objet[champ]) > AGENT_SOURCE_MAX:
                        erreurs.append(f"{contexte}: {champ} invalide (longueur maximale dépassée)")
                if "gravite" in objet and objet["gravite"] is not None and objet["gravite"] not in GRAVITES:
                    erreurs.append(f"{contexte}: gravité invalide (ensemble fermé ou null attendu)")
                # Re-scan anti-secrets (générique, sans la valeur détectée).
                texte_scanne = _texte_a_scanner(
                    objet.get("titre") if isinstance(objet.get("titre"), str) else None,
                    objet.get("contenu") if isinstance(objet.get("contenu"), str) else None,
                    objet.get("source") if isinstance(objet.get("source"), str) else None,
                    objet.get("agent") if isinstance(objet.get("agent"), str) else None,
                    objet.get("tags") if isinstance(objet.get("tags"), list) else None,
                )
                if _motif_secret(texte_scanne):
                    erreurs.append(f"{contexte}: secret potentiel détecté")
    if erreurs:
        for erreur in erreurs:
            print(erreur)
        return 1
    print(f"OK : {len(fichiers)} fichier(s), {total} ligne(s) valide(s), ids uniques.")
    return 0


def cmd_rebuild_index(args):
    racine = Path(args.racine)
    donnees = _dossier_donnees(racine)
    donnees.mkdir(parents=True, exist_ok=True)
    entrees_index = []
    totaux = Counter()
    for entree, chemin, numero in _iter_entrees(racine):
        projet = entree.get("projet")
        domaine = entree.get("domaine")
        type_nom = entree.get("type")
        if all(isinstance(v, str) and v for v in (projet, domaine, type_nom)):
            totaux[f"{projet}:{domaine}:{type_nom}"] += 1
        try:
            fichier = chemin.relative_to(racine).as_posix()
        except ValueError:
            fichier = str(chemin)
        entrees_index.append(
            {
                "id": entree.get("id"),
                "projet": projet,
                "domaine": domaine,
                "type": type_nom,
                "titre": entree.get("titre"),
                "tags": entree.get("tags") if isinstance(entree.get("tags"), list) else [],
                "date": entree.get("date"),
                "fichier": fichier,
                "ligne": numero,
            }
        )
    index = {
        "genere_le": _maintenant_iso(),
        "totaux": dict(sorted(totaux.items())),
        "total": len(entrees_index),
        "entrees": entrees_index,
    }
    chemin_index = donnees / "index.json"
    with open(chemin_index, "w", encoding="utf-8") as flux:
        flux.write(json.dumps(index, ensure_ascii=False, indent=2) + "\n")
        flux.flush()
    print(f"Index écrit : {chemin_index} ({len(entrees_index)} entrée(s))")
    return 0


def cmd_export(args):
    racine = Path(args.racine)
    projet_slug = slugify(args.projet) if args.projet else None
    entrees = _selection(racine, projet_slug=projet_slug)
    if args.format == "json":
        print(json.dumps(entrees, ensure_ascii=False, indent=2))
        return 0
    print("# Glossaire interdimensionnel")
    if not entrees:
        print()
        print("Aucune entrée.")
        return 0
    groupes = {}
    for entree in entrees:
        groupes.setdefault(str(entree.get("projet", "")), {}).setdefault(
            str(entree.get("domaine", "")), []
        ).append(entree)
    for projet, domaines in groupes.items():
        print()
        print(f"## {projet}")
        for domaine, liste in domaines.items():
            print()
            print(f"### {domaine}")
            for entree in liste:
                print()
                print(f"#### {entree.get('titre', '')}")
                meta = [
                    f"type : {entree.get('type', '')}",
                    f"date : {entree.get('date', '')}",
                    f"id : {entree.get('id', '')}",
                ]
                if entree.get("gravite"):
                    meta.append(f"gravite : {entree['gravite']}")
                if entree.get("agent"):
                    meta.append(f"agent : {entree['agent']}")
                if entree.get("source"):
                    meta.append(f"source : {entree['source']}")
                if entree.get("tags"):
                    meta.append(f"tags : {', '.join(entree['tags'])}")
                print("- " + " | ".join(meta))
                print()
                print(entree.get("contenu", ""))
    return 0


# --- CLI -----------------------------------------------------------------


def construire_parser():
    script_dir = Path(__file__).resolve().parent
    commun = argparse.ArgumentParser(add_help=False)
    commun.add_argument(
        "--racine",
        default=argparse.SUPPRESS,
        help="dossier racine des données (défaut : dossier du script)",
    )
    parser = argparse.ArgumentParser(
        prog="glossaire.py",
        description="Glossaire interdimensionnel append-only (projet x domaine)",
    )
    parser.add_argument(
        "--racine",
        default=str(script_dir),
        help="dossier racine des données (défaut : dossier du script)",
    )
    sous = parser.add_subparsers(dest="commande", required=True)

    p_init = sous.add_parser("init", parents=[commun], help="créer un projet (idempotent)")
    p_init.add_argument("--projet", required=True, help="nom libre du projet")
    p_init.add_argument("--description", default="", help="description libre")
    p_init.set_defaults(func=cmd_init)

    p_add = sous.add_parser("add", parents=[commun], help="ajouter une entrée (append-only)")
    p_add.add_argument("--projet", required=True)
    p_add.add_argument("--domaine", required=True)
    # Pas de choices argparse ici : la validation manuelle produit 'ERREUR: ...' + exit 2.
    p_add.add_argument("--type", required=True, help=f"parmi : {', '.join(sorted(TYPES))}")
    p_add.add_argument("--titre", required=True)
    p_add.add_argument("--contenu", required=True)
    p_add.add_argument("--tags", default=None, help="liste séparée par des virgules")
    p_add.add_argument("--agent", default=None)
    p_add.add_argument("--source", default=None)
    p_add.add_argument("--gravite", default=None, help=f"parmi : {', '.join(sorted(GRAVITES))}")
    p_add.set_defaults(func=cmd_add)

    p_search = sous.add_parser("search", parents=[commun], help="rechercher (casse/accents ignorés)")
    p_search.add_argument("--requete", default="")
    p_search.add_argument("--projet", default=None)
    p_search.add_argument("--domaine", default=None)
    p_search.add_argument("--type", default=None)
    p_search.add_argument("--json", dest="json_output", action="store_true")
    p_search.set_defaults(func=cmd_search)

    p_list = sous.add_parser("list", parents=[commun], help="lister les titres")
    p_list.add_argument("--projet", default=None)
    p_list.add_argument("--domaine", default=None)
    p_list.add_argument("--type", default=None)
    p_list.add_argument("--json", dest="json_output", action="store_true")
    p_list.set_defaults(func=cmd_list)

    p_stats = sous.add_parser("stats", parents=[commun], help="totaux par projet/domaine/type")
    p_stats.add_argument("--json", dest="json_output", action="store_true")
    p_stats.set_defaults(func=cmd_stats)

    p_verify = sous.add_parser("verify", parents=[commun], help="contrôler l'intégrité des .jsonl")
    p_verify.set_defaults(func=cmd_verify)

    p_rebuild = sous.add_parser("rebuild-index", parents=[commun], help="(ré)écrire donnees/index.json (dérivé)")
    p_rebuild.set_defaults(func=cmd_rebuild_index)

    p_export = sous.add_parser("export", parents=[commun], help="exporter sur stdout")
    p_export.add_argument("--projet", default=None)
    p_export.add_argument("--format", default="markdown", choices=["markdown", "json"])
    p_export.set_defaults(func=cmd_export)

    return parser


def main(argv=None):
    parser = construire_parser()
    args = parser.parse_args(argv)
    return args.func(args)


if __name__ == "__main__":
    sys.exit(main())
