"""Suite de tests du CLI « glossaire interdimensionnel ».

Contrat testé (figé) :
- Script : glossaire-interdimensionnel/glossaire.py, invoqué en sous-processus
  via sys.executable, avec --racine DIR pointant toujours sur un
  TemporaryDirectory propre par test. Les vraies données du dépôt ne sont
  jamais touchées. Pour cette même raison, la racine par défaut
  (dossier du script) n'est volontairement pas exercée ici : ce serait
  écrire dans le dépôt réel.
- slugify : minuscules, accents supprimés, [a-z0-9-] seuls, tirets
  fusionnés et trimmés (« Séquestre Mobile Money » -> « sequestre-mobile-money »).
- init : crée donnees/<slug>/projet.json + les 8 .jsonl domaines vides,
  idempotent (ne modifie ni projet.json ni les .jsonl au second appel).
- add : append-only, 1 ligne JSON par entrée, champs
  id,date,projet,domaine,type,titre,contenu,tags,agent,source,gravite.
  Types fermés erreur|connaissance|fonctionnalite|decision|terme|correctif,
  gravité info|mineure|majeure|critique. Type/gravité invalide ou
  titre/contenu vide -> exit 2 sans écriture. Doublon exact
  (insensible casse/accents) ou secret détecté -> exit 3 sans écriture.
- search : insensible casse et accents, filtres projet/domaine/type,
  --json parseable, aucun résultat -> exit 0 + message.
- list / stats : comptent correctement.
- verify : exit 0 si sain, exit 1 + ligne fautive nommée si JSON cassé,
  exit 1 si ids dupliqués.
- rebuild-index : crée donnees/index.json cohérent sans toucher les .jsonl.
- export --format markdown|json : stdout seul, aucun fichier créé/modifié.

Unittest stdlib uniquement, aucun pip requis.
Lancement : python3 glossaire-interdimensionnel/tests/test_glossaire.py
"""

import hashlib
import json
import re
import subprocess
import sys
import tempfile
import unicodedata
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / "glossaire.py"

DOMAINES = [
    "backend",
    "frontend",
    "dba",
    "reseau",
    "securite",
    "deploiement",
    "docs",
    "fullstack",
]

TYPES_VALIDES = {
    "erreur",
    "connaissance",
    "fonctionnalite",
    "decision",
    "terme",
    "correctif",
}

GRAVITES_VALIDES = {"info", "mineure", "majeure", "critique"}

CHAMPS_ENTREE = {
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
}


def normalise(texte):
    """Minuscules + accents supprimés (pour comparaisons insensibles)."""
    sans_accents = (
        unicodedata.normalize("NFKD", str(texte)).encode("ascii", "ignore").decode("ascii")
    )
    return sans_accents.lower()


def slugify_attendu(texte):
    """Slugify de référence, recopié du contrat, pour calculer le chemin attendu."""
    slug = normalise(texte)
    slug = re.sub(r"[^a-z0-9]+", "-", slug)
    slug = re.sub(r"-{2,}", "-", slug).strip("-")
    return slug


def tags_normalises(valeur):
    """Accepte une liste JSON ou, tolérance de représentation, une chaîne 'a,b'."""
    if valeur is None:
        return []
    if isinstance(valeur, list):
        return [str(t).strip() for t in valeur if str(t).strip()]
    if isinstance(valeur, str):
        return [t.strip() for t in valeur.split(",") if t.strip()]
    return [str(valeur)]


def aplatit(obj):
    """Toutes les valeurs scalaires (en str) d'une structure JSON imbriquée."""
    if isinstance(obj, dict):
        for v in obj.values():
            yield from aplatit(v)
    elif isinstance(obj, (list, tuple)):
        for v in obj:
            yield from aplatit(v)
    else:
        yield str(obj)


def entiers_dans(obj):
    """Tous les entiers (valeurs numériques ou chaînes purement numériques)."""
    resultats = []
    if isinstance(obj, bool):
        return resultats
    if isinstance(obj, int):
        resultats.append(obj)
    elif isinstance(obj, float) and obj.is_integer():
        resultats.append(int(obj))
    elif isinstance(obj, str) and re.fullmatch(r"-?\d+", obj.strip()):
        resultats.append(int(obj.strip()))
    elif isinstance(obj, dict):
        for v in obj.values():
            resultats.extend(entiers_dans(v))
    elif isinstance(obj, (list, tuple)):
        for v in obj:
            resultats.extend(entiers_dans(v))
    return resultats


def listes_de_dicts(obj):
    """Toutes les listes composées de dicts dans une structure JSON."""
    trouvees = []
    if isinstance(obj, list):
        if obj and all(isinstance(x, dict) for x in obj):
            trouvees.append(obj)
        for v in obj:
            trouvees.extend(listes_de_dicts(v))
    elif isinstance(obj, dict):
        for v in obj.values():
            trouvees.extend(listes_de_dicts(v))
    return trouvees


class GlossaireTestCase(unittest.TestCase):
    """Base : racine temporaire propre par test, CLI en sous-processus réel."""

    # Placement de --racine accepté par le CLI. Le contrat écrit
    # « option --racine DIR » sans figer sa position (avant ou après la
    # sous-commande) : on essaie la forme globale d'abord, et on ne bascule
    # sur une autre position que si l'erreur d'argparse prouve que --racine
    # est rejeté à cette place (aucune commande n'a alors été exécutée,
    # donc le réessai ne peut pas doubler un effet de bord). Les assertions
    # métier, elles, ne sont jamais assouplies.
    _racine_mode = "global"

    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory(prefix="glossaire-test-")
        self.addCleanup(self._tmp.cleanup)
        self.root = Path(self._tmp.name)
        self.donnees = self.root / "donnees"

    # -- invocation -----------------------------------------------------

    def _commande(self, args, mode):
        base = [sys.executable, str(SCRIPT)]
        if mode == "global":
            return base + ["--racine", str(self.root)] + list(args)
        if mode == "prefixe":
            return base + [args[0], "--racine", str(self.root)] + list(args[1:])
        return base + list(args) + ["--racine", str(self.root)]  # suffixe

    @staticmethod
    def _erreur_racine(proc):
        sortie = ((proc.stdout or "") + (proc.stderr or "")).lower()
        return "--racine" in sortie and (
            "unrecognized" in sortie
            or "unknown argument" in sortie
            or "unexpected argument" in sortie
            or "arguments invalides" in sortie
            or "invalid choice" in sortie and "--racine" in sortie
        )

    def run_cli(self, *args):
        modes = [type(self)._racine_mode]
        for m in ("global", "prefixe", "suffixe"):
            if m not in modes:
                modes.append(m)
        dernier = None
        for mode in modes:
            proc = subprocess.run(
                self._commande(args, mode),
                capture_output=True,
                text=True,
                encoding="utf-8",
                errors="replace",
                timeout=15,
            )
            dernier = proc
            if not self._erreur_racine(proc):
                type(self)._racine_mode = mode
                return proc
            # --racine rejeté à cette position : rien n'a été exécuté
            # (erreur argparse), on peut essayer la position suivante.
        return dernier

    def run_ok(self, *args):
        proc = self.run_cli(*args)
        self.assertEqual(
            proc.returncode,
            0,
            msg="CLI %r devrait réussir (exit 0).\nstdout=%r\nstderr=%r"
            % (args, proc.stdout, proc.stderr),
        )
        return proc

    # -- raccourcis métier ------------------------------------------------

    def init_projet(self, nom, description=None):
        args = ["init", "--projet", nom]
        if description is not None:
            args += ["--description", description]
        return self.run_ok(*args)

    def add_entree(
        self,
        projet,
        domaine="backend",
        type_="terme",
        titre="Titre par defaut",
        contenu="Contenu par defaut",
        tags=None,
        agent=None,
        source=None,
        gravite=None,
        attendre_exit=None,
    ):
        args = [
            "add",
            "--projet", projet,
            "--domaine", domaine,
            "--type", type_,
            "--titre", titre,
            "--contenu", contenu,
        ]
        if tags is not None:
            args += ["--tags", tags]
        if agent is not None:
            args += ["--agent", agent]
        if source is not None:
            args += ["--source", source]
        if gravite is not None:
            args += ["--gravite", gravite]
        proc = self.run_cli(*args)
        if attendre_exit is not None:
            self.assertEqual(
                proc.returncode,
                attendre_exit,
                msg="add %r : exit %d attendu, recu %d.\nstdout=%r\nstderr=%r"
                % (args, attendre_exit, proc.returncode, proc.stdout, proc.stderr),
            )
        return proc

    def add_ok(self, *args, **kwargs):
        kwargs.pop("attendre_exit", None)
        proc = self.add_entree(*args, attendre_exit=0, **kwargs)
        return proc

    # -- lecture des données produites ------------------------------------

    def dir_projet(self, nom):
        return self.donnees / slugify_attendu(nom)

    def fichier_domaine(self, nom_projet, domaine):
        return self.dir_projet(nom_projet) / (domaine + ".jsonl")

    def lignes_brutes(self, nom_projet, domaine):
        path = self.fichier_domaine(nom_projet, domaine)
        self.assertTrue(path.is_file(), msg="Fichier attendu absent : %s" % path)
        return path.read_text(encoding="utf-8").splitlines()

    def entrees(self, nom_projet, domaine):
        path = self.fichier_domaine(nom_projet, domaine)
        self.assertTrue(path.is_file(), msg="Fichier attendu absent : %s" % path)
        resultat = []
        for i, ligne in enumerate(
            path.read_text(encoding="utf-8").splitlines(), start=1
        ):
            if not ligne.strip():
                continue
            try:
                resultat.append(json.loads(ligne))
            except json.JSONDecodeError as exc:
                self.fail("Ligne %d de %s non parseable : %s" % (i, path, exc))
        return resultat

    @staticmethod
    def hash_fichier(path):
        return hashlib.sha256(Path(path).read_bytes()).hexdigest()

    def snapshot_arbre(self):
        """{chemin relatif: sha256} de tous les fichiers sous la racine de test."""
        snap = {}
        for path in sorted(self.root.rglob("*")):
            if path.is_file():
                snap[path.relative_to(self.root).as_posix()] = self.hash_fichier(path)
        return snap

    def hashes_jsonl(self, *noms_projets):
        hashes = {}
        for nom in noms_projets:
            for domaine in DOMAINES:
                path = self.fichier_domaine(nom, domaine)
                if path.is_file():
                    hashes[path.relative_to(self.root).as_posix()] = self.hash_fichier(path)
        return hashes

    # -- assertions transverses -------------------------------------------

    def assert_projet_dans_entree(self, entree, nom_projet):
        """Le champ 'projet' peut valoir le nom libre ou son slug (contrat muet)."""
        valeur = entree.get("projet")
        self.assertTrue(
            valeur == nom_projet or slugify_attendu(str(valeur)) == slugify_attendu(nom_projet),
            msg="Champ projet %r incohérent avec %r / slug %r"
            % (valeur, nom_projet, slugify_attendu(nom_projet)),
        )


# =====================================================================
# slugify (via les effets de init)
# =====================================================================


class TestSlugify(GlossaireTestCase):
    def test_slugify_accents_et_majuscules(self):
        self.init_projet("Séquestre Mobile Money", description="Paiements")
        dossier = self.donnees / "sequestre-mobile-money"
        self.assertTrue(dossier.is_dir(), msg="Dossier slug attendu absent : %s" % dossier)
        self.assertTrue((dossier / "projet.json").is_file())

    def test_slugify_ponctuation_et_tirets_multiples(self):
        self.init_projet("Café — Déjà Vu!!")
        self.assertTrue((self.donnees / "cafe-deja-vu").is_dir())

    def test_slugify_trim_et_fusion_des_tirets(self):
        self.init_projet("  Troc++  Abidjan-- ")
        self.assertTrue((self.donnees / "troc-abidjan").is_dir())

    def test_slugify_underscore_et_chiffres(self):
        self.init_projet("Élève_01 Zone")
        self.assertTrue((self.donnees / "eleve-01-zone").is_dir())

    def test_slugify_apostrophe_et_accents(self):
        self.init_projet("L'Île Naïve")
        self.assertTrue((self.donnees / "l-ile-naive").is_dir())


# =====================================================================
# init
# =====================================================================


class TestInit(GlossaireTestCase):
    def test_init_cree_projet_json_et_les_8_domaines_vides(self):
        self.init_projet("Projet Alpha", description="Description alpha")
        dossier = self.dir_projet("Projet Alpha")
        self.assertTrue(dossier.is_dir())
        projet_json = dossier / "projet.json"
        self.assertTrue(projet_json.is_file(), msg="projet.json absent")
        json.loads(projet_json.read_text(encoding="utf-8"))  # doit être du JSON valide
        for domaine in DOMAINES:
            path = dossier / (domaine + ".jsonl")
            self.assertTrue(path.is_file(), msg=".jsonl absent pour %s" % domaine)
            self.assertEqual(
                path.read_text(encoding="utf-8").strip(),
                "",
                msg="Le .jsonl %s doit être créé vide" % domaine,
            )

    def test_init_projet_json_contient_slug_et_description(self):
        self.init_projet("Projet Alpha", description="Description alpha unique")
        projet_json = self.dir_projet("Projet Alpha") / "projet.json"
        data = json.loads(projet_json.read_text(encoding="utf-8"))
        aplati = " | ".join(aplatit(data))
        self.assertIn("projet-alpha", aplati)
        self.assertIn("Description alpha unique", aplati)

    def test_init_idempotent_second_appel_ne_modifie_rien(self):
        self.init_projet("Projet Alpha", description="Description d'origine")
        dossier = self.dir_projet("Projet Alpha")
        projet_chemin = dossier / "projet.json"
        avant_projet = projet_chemin.read_bytes()
        avant_jsonl = {
            d: (dossier / (d + ".jsonl")).read_bytes() for d in DOMAINES
        }
        # Marqueur écrit entre les deux init : il doit survivre au second.
        marqueur = dossier / "backend.jsonl"
        marqueur.write_text(
            json.dumps({"marqueur": "NE_PAS_EFFACER"}) + "\n", encoding="utf-8"
        )
        avant_avec_marqueur = {d: (dossier / (d + ".jsonl")).read_bytes() for d in DOMAINES}

        self.init_projet("Projet Alpha", description="Autre description quelconque")

        self.assertEqual(
            projet_chemin.read_bytes(),
            avant_projet,
            msg="Le second init ne doit pas modifier projet.json (description d'origine conservée)",
        )
        for domaine in DOMAINES:
            self.assertEqual(
                (dossier / (domaine + ".jsonl")).read_bytes(),
                avant_avec_marqueur[domaine],
                msg="Le second init ne doit pas modifier %s.jsonl" % domaine,
            )
        self.assertIn("NE_PAS_EFFACER", marqueur.read_text(encoding="utf-8"))
        self.assertEqual(avant_jsonl["backend"], b"")

    def test_init_sans_description_reste_valide(self):
        proc = self.init_projet("Projet Beta")
        self.assertEqual(proc.returncode, 0)
        projet_json = self.dir_projet("Projet Beta") / "projet.json"
        self.assertTrue(projet_json.is_file())
        data = json.loads(projet_json.read_text(encoding="utf-8"))
        self.assertIn("projet-beta", " | ".join(aplatit(data)))


# =====================================================================
# add
# =====================================================================


class TestAdd(GlossaireTestCase):
    def test_add_cree_une_entree_complete(self):
        self.init_projet("Projet Alpha")
        self.add_ok(
            "Projet Alpha",
            domaine="backend",
            type_="terme",
            titre="Sequestre Mobile Money",
            contenu="Le sequestre protege le paiement jusqu'a la remise.",
            tags="mobile,argent",
            agent="testeur",
            source="test-unitaire",
            gravite="majeure",
        )
        entrees = self.entrees("Projet Alpha", "backend")
        self.assertEqual(len(entrees), 1)
        entree = entrees[0]
        self.assertTrue(
            CHAMPS_ENTREE.issubset(entree.keys()),
            msg="Champs manquants : %s (recu %s)"
            % (sorted(CHAMPS_ENTREE - set(entree.keys())), sorted(entree.keys())),
        )
        self.assertNotIn(entree["id"], (None, ""))
        self.assertIsInstance(entree["id"], (str, int))
        self.assertTrue(str(entree["date"]).strip(), msg="date vide")
        self.assert_projet_dans_entree(entree, "Projet Alpha")
        self.assertEqual(entree["domaine"], "backend")
        self.assertEqual(entree["type"], "terme")
        self.assertEqual(entree["titre"], "Sequestre Mobile Money")
        self.assertEqual(
            entree["contenu"], "Le sequestre protege le paiement jusqu'a la remise."
        )
        self.assertEqual(tags_normalises(entree["tags"]), ["mobile", "argent"])
        self.assertEqual(entree["agent"], "testeur")
        self.assertEqual(entree["source"], "test-unitaire")
        self.assertEqual(entree["gravite"], "majeure")

    def test_add_optionnels_par_defaut(self):
        self.init_projet("Projet Alpha")
        self.add_ok("Projet Alpha", titre="Sans optionnels", contenu="Contenu simple")
        entree = self.entrees("Projet Alpha", "backend")[0]
        self.assertTrue(CHAMPS_ENTREE.issubset(entree.keys()))
        self.assertEqual(tags_normalises(entree["tags"]), [])
        self.assertIn(entree.get("agent"), (None, ""))
        self.assertIn(entree.get("source"), (None, ""))
        # Le contrat rend --gravite optionnelle sans figer la valeur stockée
        # en son absence : soit elle est absente (None), soit elle appartient
        # à l'ensemble fermé. Une valeur non nulle hors ensemble est un échec.
        if entree.get("gravite") is not None:
            self.assertIn(
                entree.get("gravite"),
                GRAVITES_VALIDES,
                msg="gravite %r hors ensemble fermé" % (entree.get("gravite"),),
            )

    def test_add_append_only_strict(self):
        self.init_projet("Projet Alpha")
        self.add_ok("Projet Alpha", titre="Premier titre", contenu="Premier contenu")
        lignes_apres_1 = self.lignes_brutes("Projet Alpha", "backend")
        self.assertEqual(len(lignes_apres_1), 1)

        self.add_ok("Projet Alpha", titre="Deuxieme titre", contenu="Deuxieme contenu")
        lignes_apres_2 = self.lignes_brutes("Projet Alpha", "backend")
        self.assertEqual(len(lignes_apres_2), 2)
        self.assertEqual(
            lignes_apres_2[0],
            lignes_apres_1[0],
            msg="La première ligne ne doit jamais être réécrite (append-only strict)",
        )
        entrees = self.entrees("Projet Alpha", "backend")
        self.assertNotEqual(str(entrees[0]["id"]), str(entrees[1]["id"]))

    def test_add_tous_les_types_fermes_acceptes(self):
        self.init_projet("Projet Alpha")
        for i, type_ in enumerate(sorted(TYPES_VALIDES)):
            with self.subTest(type=type_):
                self.add_ok(
                    "Projet Alpha",
                    type_=type_,
                    titre="Entree type %s" % type_,
                    contenu="Contenu pour le type %s numero %d" % (type_, i),
                )
        entrees = self.entrees("Projet Alpha", "backend")
        self.assertEqual(len(entrees), len(TYPES_VALIDES))
        self.assertEqual({e["type"] for e in entrees}, TYPES_VALIDES)

    def test_add_toutes_les_gravites_acceptees(self):
        self.init_projet("Projet Alpha")
        for gravite in sorted(GRAVITES_VALIDES):
            with self.subTest(gravite=gravite):
                self.add_ok(
                    "Projet Alpha",
                    titre="Entree gravite %s" % gravite,
                    contenu="Contenu gravite %s" % gravite,
                    gravite=gravite,
                )
        entrees = self.entrees("Projet Alpha", "backend")
        self.assertEqual(len(entrees), len(GRAVITES_VALIDES))
        self.assertEqual({e["gravite"] for e in entrees}, GRAVITES_VALIDES)

    def test_add_type_invalide_exit2_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            type_="invalide",
            titre="Ne doit pas etre ecrit",
            contenu="Contenu refuse",
            attendre_exit=2,
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_gravite_invalide_exit2_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="Ne doit pas etre ecrit",
            contenu="Contenu refuse",
            gravite="catastrope",
            attendre_exit=2,
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_titre_vide_exit2_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha", titre="", contenu="Contenu sans titre", attendre_exit=2
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_contenu_vide_exit2_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha", titre="Titre sans contenu", contenu="", attendre_exit=2
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_doublon_exact_exit3_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        self.add_ok(
            "Projet Alpha",
            titre="Titre unique",
            contenu="Contenu unique a dupliquer",
        )
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="Titre unique",
            contenu="Contenu unique a dupliquer",
            attendre_exit=3,
        )
        self.assertEqual(path.read_bytes(), avant)
        self.assertEqual(len(self.entrees("Projet Alpha", "backend")), 1)

    def test_add_doublon_casse_accents_exit3_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        self.add_ok(
            "Projet Alpha",
            titre="Séquestre Mobile Money",
            contenu="Le Séquestre protège l'argent.",
        )
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="sequestre mobile money",
            contenu="le sequestre protege l'argent.",
            attendre_exit=3,
        )
        self.assertEqual(path.read_bytes(), avant)
        self.assertEqual(len(self.entrees("Projet Alpha", "backend")), 1)

    def test_add_secret_password_exit3_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="Secret password",
            contenu="password=hunter2 a ne jamais stocker",
            attendre_exit=3,
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_secret_cle_privee_rsa_exit3_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="Secret cle privee",
            contenu="-----BEGIN RSA PRIVATE KEY----- abcdef",
            attendre_exit=3,
        )
        self.assertEqual(path.read_bytes(), avant)

    def test_add_secret_variante_casse_exit3_rien_ecrit(self):
        self.init_projet("Projet Alpha")
        path = self.fichier_domaine("Projet Alpha", "backend")
        avant = path.read_bytes()
        self.add_entree(
            "Projet Alpha",
            titre="Secret casse",
            contenu="Password=HUNTER2",
            attendre_exit=3,
        )
        self.assertEqual(path.read_bytes(), avant)


# =====================================================================
# Isolation entre projets
# =====================================================================


class TestIsolationProjets(GlossaireTestCase):
    def test_projet_B_ne_modifie_pas_projet_A(self):
        self.init_projet("Projet Alpha", description="Alpha")
        self.add_ok(
            "Projet Alpha",
            titre="Titre alpha",
            contenu="Contenu alpha protege",
        )
        dossier_a = self.dir_projet("Projet Alpha")
        avant_projet = (dossier_a / "projet.json").read_bytes()
        avant_backend = (dossier_a / "backend.jsonl").read_bytes()

        self.init_projet("Projet Beta", description="Beta")
        self.add_ok(
            "Projet Beta",
            titre="Titre beta",
            contenu="Contenu beta distinct",
        )

        self.assertEqual((dossier_a / "projet.json").read_bytes(), avant_projet)
        self.assertEqual((dossier_a / "backend.jsonl").read_bytes(), avant_backend)
        entrees_a = self.entrees("Projet Alpha", "backend")
        self.assertEqual(len(entrees_a), 1)
        self.assertEqual(entrees_a[0]["titre"], "Titre alpha")

    def test_donnees_de_B_absentes_des_fichiers_de_A(self):
        self.init_projet("alpha")
        self.init_projet("beta")
        self.add_ok("alpha", titre="Seulement alpha", contenu="Dans alpha")
        self.add_ok("beta", titre="Seulement beta", contenu="Dans beta")
        titres_alpha = [e["titre"] for e in self.entrees("alpha", "backend")]
        titres_beta = [e["titre"] for e in self.entrees("beta", "backend")]
        self.assertEqual(titres_alpha, ["Seulement alpha"])
        self.assertEqual(titres_beta, ["Seulement beta"])


# =====================================================================
# search
# =====================================================================


class TestSearch(GlossaireTestCase):
    def _jeu_alpha_beta(self):
        """alpha = slug == nom (filtre --projet non ambigu) ; beta idem."""
        self.init_projet("alpha")
        self.init_projet("beta")
        self.add_ok(
            "alpha",
            domaine="backend",
            type_="terme",
            titre="Séquestre Mobile Money",
            contenu="Le séquestre protège le paiement.",
        )
        self.add_ok(
            "alpha",
            domaine="backend",
            type_="erreur",
            titre="Séquestre bloqué",
            contenu="Le séquestre est bloqué en attente.",
        )
        self.add_ok(
            "alpha",
            domaine="frontend",
            type_="terme",
            titre="Séquestre côté interface",
            contenu="Affichage du séquestre dans le frontend.",
        )
        self.add_ok(
            "beta",
            domaine="backend",
            type_="terme",
            titre="Séquestre distant",
            contenu="Autre séquestre dans beta.",
        )

    def test_search_insensible_aux_accents_requete_sans_accents(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "sequestre")
        sortie_norm = normalise(proc.stdout + proc.stderr)
        self.assertIn("sequestre mobile money", sortie_norm)

    def test_search_insensible_a_la_casse(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "SEQUESTRE")
        sortie_norm = normalise(proc.stdout + proc.stderr)
        self.assertIn("sequestre mobile money", sortie_norm)

    def test_search_insensible_aux_accents_requete_accentuee(self):
        self.init_projet("alpha")
        self.add_ok(
            "alpha",
            titre="Sequestre sans accent",
            contenu="Titre volontairement non accentue.",
        )
        proc = self.run_ok("search", "--requete", "séquestre")
        self.assertIn("Sequestre sans accent", proc.stdout + proc.stderr)

    def test_search_trouve_dans_le_contenu_insensible_accents(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "protege")
        sortie = proc.stdout + proc.stderr
        self.assertIn("Séquestre Mobile Money", sortie)
        self.assertNotIn("Séquestre bloqué", sortie)

    def test_search_filtre_domaine(self):
        self._jeu_alpha_beta()
        proc = self.run_ok(
            "search", "--requete", "sequestre", "--domaine", "backend"
        )
        sortie = proc.stdout + proc.stderr
        self.assertIn("Séquestre Mobile Money", sortie)
        self.assertNotIn("Séquestre côté interface", sortie)

    def test_search_filtre_type(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "sequestre", "--type", "terme")
        sortie = proc.stdout + proc.stderr
        self.assertIn("Séquestre Mobile Money", sortie)
        self.assertNotIn("Séquestre bloqué", sortie)

    def test_search_filtre_projet(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "sequestre", "--projet", "alpha")
        sortie = proc.stdout + proc.stderr
        self.assertIn("Séquestre Mobile Money", sortie)
        self.assertNotIn("Séquestre distant", sortie)

    def test_search_json_parseable_et_contient_l_entree(self):
        self._jeu_alpha_beta()
        proc = self.run_ok("search", "--requete", "sequestre", "--json")
        try:
            data = json.loads(proc.stdout)
        except json.JSONDecodeError as exc:
            self.fail(
                "--json non parseable (%s).\nstdout=%r" % (exc, proc.stdout[:500])
            )
        aplati = " | ".join(aplatit(data))
        self.assertIn("Séquestre Mobile Money", aplati)
        listes = listes_de_dicts(data)
        self.assertTrue(
            any(
                any("Séquestre Mobile Money" == str(v) for v in aplatit(e))
                for liste in listes
                for e in liste
            ),
            msg="Aucune entrée JSON ne contient le titre attendu",
        )

    def test_search_aucun_resultat_exit0_avec_message(self):
        self._jeu_alpha_beta()
        proc = self.run_cli("search", "--requete", "requete-inexistante-xyz")
        self.assertEqual(
            proc.returncode,
            0,
            msg="Aucun résultat doit rester exit 0, recu %d.\nstdout=%r\nstderr=%r"
            % (proc.returncode, proc.stdout, proc.stderr),
        )
        self.assertTrue(
            (proc.stdout + proc.stderr).strip(),
            msg="Un message doit signaler l'absence de résultat",
        )


# =====================================================================
# list / stats
# =====================================================================


class TestListStats(GlossaireTestCase):
    def _jeu_comptage(self):
        """4 entrées : alpha/backend x2, alpha/frontend x1, beta/backend x1."""
        self.init_projet("alpha")
        self.init_projet("beta")
        self.add_ok("alpha", domaine="backend", titre="Alpha backend un", contenu="Contenu un alpha")
        self.add_ok("alpha", domaine="backend", titre="Alpha backend deux", contenu="Contenu deux alpha")
        self.add_ok("alpha", domaine="frontend", titre="Alpha frontend", contenu="Contenu frontend alpha")
        self.add_ok("beta", domaine="backend", titre="Beta backend", contenu="Contenu beta")

    @staticmethod
    def _entiers_texte(texte):
        return [int(x) for x in re.findall(r"\d+", texte)]

    def test_list_compte_correctement(self):
        self._jeu_comptage()
        proc = self.run_ok("list")
        sortie = proc.stdout + proc.stderr
        sortie_norm = normalise(sortie)
        self.assertIn("alpha", sortie_norm)
        self.assertIn("beta", sortie_norm)
        self.assertIn(
            4,
            self._entiers_texte(sortie),
            msg="list doit afficher le total 4. Sortie=%r" % sortie,
        )

    def test_stats_compte_correctement(self):
        self._jeu_comptage()
        proc = self.run_ok("stats")
        sortie = proc.stdout + proc.stderr
        sortie_norm = normalise(sortie)
        self.assertIn("alpha", sortie_norm)
        self.assertIn("beta", sortie_norm)
        self.assertIn("backend", sortie_norm)
        self.assertIn("frontend", sortie_norm)
        entiers = self._entiers_texte(sortie)
        self.assertIn(4, entiers, msg="stats : total 4 attendu. Sortie=%r" % sortie)
        self.assertIn(3, entiers, msg="stats : 3 entrées pour alpha attendues. Sortie=%r" % sortie)
        self.assertIn(1, entiers, msg="stats : 1 entrée pour beta attendue. Sortie=%r" % sortie)
        # Comptages rattachés à leur clé (une inversion alpha/beta doit échouer).
        lignes = sortie.splitlines()
        for cle, attendu in (("alpha", 3), ("beta", 1), ("backend", 3), ("frontend", 1)):
            lignes_cle = [
                l for l in lignes if l.strip().lower().startswith(cle + ":")
            ]
            self.assertTrue(
                lignes_cle,
                msg="stats : aucune ligne pour %r. Sortie=%r" % (cle, sortie),
            )
            self.assertIn(
                attendu,
                self._entiers_texte(" ".join(lignes_cle)),
                msg="stats : compteur %r != %d. Sortie=%r" % (cle, attendu, sortie),
            )

    def test_list_stats_apres_ajout_supplementaire(self):
        self._jeu_comptage()
        self.add_ok("beta", domaine="frontend", titre="Beta frontend", contenu="Contenu beta frontend")
        proc_stats = self.run_ok("stats")
        self.assertIn(5, self._entiers_texte(proc_stats.stdout + proc_stats.stderr))
        proc_list = self.run_ok("list")
        self.assertIn(5, self._entiers_texte(proc_list.stdout + proc_list.stderr))


# =====================================================================
# verify
# =====================================================================


class TestVerify(GlossaireTestCase):
    def test_verify_exit0_sur_donnees_saines(self):
        self.init_projet("alpha")
        self.add_ok("alpha", titre="Entree saine un", contenu="Contenu sain un")
        self.add_ok("alpha", titre="Entree saine deux", contenu="Contenu sain deux")
        proc = self.run_cli("verify")
        self.assertEqual(
            proc.returncode,
            0,
            msg="verify sur données saines doit valoir exit 0.\nstdout=%r\nstderr=%r"
            % (proc.stdout, proc.stderr),
        )

    def test_verify_exit0_apres_init_seul(self):
        self.init_projet("alpha")
        proc = self.run_cli("verify")
        self.assertEqual(proc.returncode, 0, msg=proc.stdout + proc.stderr)

    def test_verify_json_casse_exit1_ligne_nommee(self):
        self.init_projet("alpha")
        self.add_ok("alpha", titre="Ligne un", contenu="Contenu ligne un")
        self.add_ok("alpha", titre="Ligne deux", contenu="Contenu ligne deux")
        self.add_ok("alpha", titre="Ligne trois", contenu="Contenu ligne trois")
        path = self.fichier_domaine("alpha", "backend")
        lignes = path.read_text(encoding="utf-8").splitlines()
        self.assertEqual(len(lignes), 3)
        lignes[1] = "{ceci n'est pas du json"
        path.write_text("\n".join(lignes) + "\n", encoding="utf-8")

        proc = self.run_cli("verify")
        self.assertEqual(
            proc.returncode,
            1,
            msg="verify avec JSON cassé doit valoir exit 1.\nstdout=%r\nstderr=%r"
            % (proc.stdout, proc.stderr),
        )
        sortie = proc.stdout + proc.stderr
        self.assertIn(
            "backend.jsonl",
            sortie,
            msg="La sortie doit nommer le fichier fautif. Sortie=%r" % sortie,
        )
        self.assertTrue(
            re.search(r"(?<!\d)2(?!\d)", sortie),
            msg="La sortie doit nommer la ligne fautive (ligne 2). Sortie=%r" % sortie,
        )

    def test_verify_ids_dupliques_exit1(self):
        self.init_projet("alpha")
        self.add_ok("alpha", titre="Entree originale", contenu="Contenu original")
        path = self.fichier_domaine("alpha", "backend")
        premiere = json.loads(path.read_text(encoding="utf-8").splitlines()[0])
        copie = dict(premiere)
        copie["titre"] = "Autre titre mais meme id"
        with path.open("a", encoding="utf-8") as fh:
            fh.write(json.dumps(copie, ensure_ascii=False) + "\n")

        proc = self.run_cli("verify")
        self.assertEqual(
            proc.returncode,
            1,
            msg="verify avec ids dupliqués doit valoir exit 1.\nstdout=%r\nstderr=%r"
            % (proc.stdout, proc.stderr),
        )
        sortie = proc.stdout + proc.stderr
        sortie_norm = normalise(sortie)
        self.assertTrue(
            str(premiere["id"]) in sortie
            or "doublon" in sortie_norm
            or "dupliqu" in sortie_norm
            or "duplicate" in sortie_norm,
            msg="La sortie doit signaler le doublon d'id. Sortie=%r" % sortie,
        )


# =====================================================================
# rebuild-index
# =====================================================================


class TestRebuildIndex(GlossaireTestCase):
    def test_rebuild_index_cree_un_index_coherent(self):
        self.init_projet("alpha")
        self.init_projet("beta")
        self.add_ok("alpha", titre="Titre index alpha", contenu="Contenu index alpha")
        self.add_ok("alpha", domaine="frontend", titre="Titre index frontend", contenu="Contenu index frontend")
        self.add_ok("beta", titre="Titre index beta", contenu="Contenu index beta")

        proc = self.run_cli("rebuild-index")
        self.assertEqual(
            proc.returncode,
            0,
            msg="rebuild-index doit réussir.\nstdout=%r\nstderr=%r" % (proc.stdout, proc.stderr),
        )
        index_path = self.donnees / "index.json"
        self.assertTrue(index_path.is_file(), msg="donnees/index.json absent")
        data = json.loads(index_path.read_text(encoding="utf-8"))
        aplati = " | ".join(aplatit(data))
        for titre in ("Titre index alpha", "Titre index frontend", "Titre index beta"):
            self.assertIn(titre, aplati, msg="Titre %r absent de l'index" % titre)
        # Cohérence arithmétique de l'index : la somme des totaux (un entier
        # global, ou la somme d'un dictionnaire de compteurs par clé) doit
        # égaler le nombre d'entrées listées, soit 3 ici.
        def cherche_totaux(obj):
            if isinstance(obj, dict):
                for cle, valeur in obj.items():
                    cle_norm = normalise(cle)
                    if "total" in cle_norm or cle_norm == "totaux":
                        if isinstance(valeur, bool):
                            continue
                        if isinstance(valeur, int):
                            return valeur
                        if isinstance(valeur, dict):
                            return sum(
                                v for v in valeur.values() if isinstance(v, int)
                            )
                    trouve = cherche_totaux(valeur)
                    if trouve is not None:
                        return trouve
            elif isinstance(obj, list):
                for valeur in obj:
                    trouve = cherche_totaux(valeur)
                    if trouve is not None:
                        return trouve
            return None

        total_index = cherche_totaux(data)
        self.assertIsNotNone(
            total_index,
            msg="Aucun champ totaux dans l'index. Contenu=%r"
            % (index_path.read_text(encoding="utf-8")[:500],),
        )
        listes = listes_de_dicts(data)
        self.assertTrue(listes, msg="Aucune liste d'entrées dans l'index")
        nombre_entrees_listees = max(len(l) for l in listes)
        self.assertEqual(
            total_index,
            nombre_entrees_listees,
            msg="Index incohérent : totaux=%r mais %d entrées listées"
            % (total_index, nombre_entrees_listees),
        )
        self.assertEqual(total_index, 3)

    def test_rebuild_index_ne_modifie_pas_les_jsonl(self):
        self.init_projet("alpha")
        self.init_projet("beta")
        self.add_ok("alpha", titre="Alpha avant rebuild", contenu="Contenu alpha")
        self.add_ok("beta", titre="Beta avant rebuild", contenu="Contenu beta")
        avant = self.hashes_jsonl("alpha", "beta")
        self.assertTrue(avant)

        self.run_ok("rebuild-index")

        apres = self.hashes_jsonl("alpha", "beta")
        self.assertEqual(
            apres,
            avant,
            msg="rebuild-index ne doit modifier aucun .jsonl (hash avant/après identiques)",
        )
        self.assertTrue((self.donnees / "index.json").is_file())


# =====================================================================
# export
# =====================================================================


class TestExport(GlossaireTestCase):
    def _jeu_export(self):
        self.init_projet("alpha")
        self.add_ok("alpha", titre="Titre exportable un", contenu="Contenu exportable un")
        self.add_ok(
            "alpha",
            domaine="frontend",
            titre="Titre exportable deux",
            contenu="Contenu exportable deux",
        )

    def test_export_markdown_contient_les_titres(self):
        self._jeu_export()
        proc = self.run_ok("export", "--format", "markdown")
        self.assertIn("Titre exportable un", proc.stdout)
        self.assertIn("Titre exportable deux", proc.stdout)

    def test_export_json_parseable_contient_les_titres(self):
        self._jeu_export()
        proc = self.run_ok("export", "--format", "json")
        try:
            data = json.loads(proc.stdout)
        except json.JSONDecodeError as exc:
            self.fail("export json non parseable (%s).\nstdout=%r" % (exc, proc.stdout[:500]))
        aplati = " | ".join(aplatit(data))
        self.assertIn("Titre exportable un", aplati)
        self.assertIn("Titre exportable deux", aplati)

    def test_export_ne_cree_ni_ne_modifie_aucun_fichier(self):
        self._jeu_export()
        avant = self.snapshot_arbre()
        self.assertTrue(avant)

        self.run_ok("export", "--format", "markdown")
        self.run_ok("export", "--format", "json")

        apres = self.snapshot_arbre()
        self.assertEqual(
            apres,
            avant,
            msg="export doit aller au stdout seul : aucun fichier créé/modifié dans la racine de test",
        )


# =====================================================================
# Revue cybersécurité : B1 (garde anti-secrets élargie)
# =====================================================================


class TestGardeSecretsElargieB1(GlossaireTestCase):
    """B1 : motifs élargis -> exit 3, et le .jsonl reste à 0 ligne."""

    def setUp(self):
        super().setUp()
        self.init_projet("alpha")

    def assert_refus_secret(self, contenu, titre="Titre innocent"):
        self.add_entree(
            "alpha", titre=titre, contenu=contenu, attendre_exit=3
        )
        self.assertEqual(
            self.lignes_brutes("alpha", "backend"),
            [],
            msg="Un secret doit être refusé sans rien écrire (0 ligne)",
        )
        self.assertEqual(self.entrees("alpha", "backend"), [])

    def test_b1_db_password_underscore_refuse(self):
        # Préfixe underscore : un \b devant « password » rate ce cas.
        self.assert_refus_secret("DB_PASSWORD=xxxfictif dans la config")

    def test_b1_mon_api_key_refuse(self):
        self.assert_refus_secret("MON_API_KEY=xxxfictif renseignee dans l'env")

    def test_b1_snippet_json_password_refuse(self):
        # Guillemet avant ':' : le motif « password\s*[:=] » nu rate ce cas.
        self.assert_refus_secret('extrait de config : {"password": "xxxfictif"}')

    def test_b1_passwd_et_pwd_refuses(self):
        for contenu in ("passwd=xxxfictif", "pwd=xxxfictif"):
            with self.subTest(contenu=contenu.split("=")[0]):
                self.assert_refus_secret("valeur %s dans un fichier" % contenu)

    def test_b1_authorization_bearer_refuse(self):
        self.assert_refus_secret(
            "Authorization: Bearer jetonfictifsecurite0a1b2c"
        )

    def test_b1_jwt_fictif_refuse(self):
        # JWT entièrement inventé pour ce test : eyJ<8+>.<8+>.<8+>.
        jwt_invente = (
            "eyJhbGciOiJIUzI1NiJ9"
            ".eyJmaWN0aWYiOiJzZXNzaW9uLXRlc3QifQ"
            ".signaturefictive0a1b2c3d4e5f"
        )
        self.assert_refus_secret("jeton vu dans un log : %s" % jwt_invente)

    def test_b1_private_key_tiret_underscore_refuses(self):
        # Sans en-tête BEGIN : underscore et tiret doivent être détectés.
        for mention in ("PRIVATE_KEY", "PRIVATE-KEY"):
            with self.subTest(mention=mention):
                self.assert_refus_secret(
                    "la mention %s figure dans ce texte" % mention
                )

    def test_b1_pin_proximite_refuse(self):
        # Code à 4 chiffres près du mot PIN (valeur fictive de test).
        self.assert_refus_secret(
            "le PIN est 1234", titre="Code de confirmation"
        )

    def test_b1_acceptation_entree_seed_pin_bcrypt_pepper(self):
        # Entrée seed réelle n°5 : parle du PIN sans révéler aucun code.
        titre = (
            "PIN à 4 chiffres : bcrypt + pepper, 5 tentatives max, "
            "jamais stocké en clair"
        )
        contenu = (
            "Le PIN n'est jamais stocké en clair ni renvoyé après sa "
            "création : hachage bcrypt plus secret serveur (pepper). "
            "Le détenteur du PIN est l'acheteur ; le vendeur ne le saisit "
            "qu'après remise de l'objet."
        )
        self.add_ok("alpha", titre=titre, contenu=contenu)
        entrees = self.entrees("alpha", "backend")
        self.assertEqual(len(entrees), 1)
        self.assertEqual(entrees[0]["titre"], titre)
        self.assertEqual(entrees[0]["contenu"], contenu)


# =====================================================================
# Revue cybersécurité : M1 (scan de tous les champs libres)
# =====================================================================


class TestScanTousChampsM1(GlossaireTestCase):
    def setUp(self):
        super().setUp()
        self.init_projet("alpha")

    def test_m1_secret_dans_tags_refuse(self):
        self.add_entree(
            "alpha",
            titre="Tags innocents",
            contenu="Contenu innocent",
            tags="password=xxxfictif",
            attendre_exit=3,
        )
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m1_secret_dans_agent_refuse(self):
        self.add_entree(
            "alpha",
            titre="Agent innocent",
            contenu="Contenu innocent",
            agent="agent password=xxxfictif",
            attendre_exit=3,
        )
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m1_secret_dans_source_refuse(self):
        self.add_entree(
            "alpha",
            titre="Source innocente",
            contenu="Contenu innocent",
            source="password=xxxfictif",
            attendre_exit=3,
        )
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m1_secret_dans_description_init_refuse_rien_cree(self):
        avant = self.snapshot_arbre()
        proc = self.run_cli(
            "init",
            "--projet", "Projet Secret",
            "--description", "password=xxxfictif dans la description",
        )
        self.assertEqual(
            proc.returncode,
            3,
            msg="init avec secret en description : exit 3 attendu, recu %d.\n"
            "stdout=%r\nstderr=%r" % (proc.returncode, proc.stdout, proc.stderr),
        )
        dossier = self.dir_projet("Projet Secret")
        self.assertFalse(
            dossier.exists(),
            msg="init refusé ne doit créer aucun dossier projet : %s" % dossier,
        )
        self.assertFalse((dossier / "projet.json").exists())
        self.assertEqual(
            self.snapshot_arbre(),
            avant,
            msg="init refusé ne doit créer/modifier aucun fichier",
        )


# =====================================================================
# Revue cybersécurité : M2 (verify rescane, aucun écho de canary)
# =====================================================================


class TestVerifyRescanM2(GlossaireTestCase):
    CANARY = "CANARYFICTIF9Z8X7W"

    def _entrees_manuellement_modifiees(self, modifications):
        """2 entrées légitimes, la 2e modifiée à la main avant verify."""
        self.init_projet("alpha")
        self.add_ok("alpha", titre="Entree legitime un", contenu="Contenu legitime un")
        self.add_ok("alpha", titre="Entree legitime deux", contenu="Contenu legitime deux")
        path = self.fichier_domaine("alpha", "backend")
        objets = [
            json.loads(l) for l in path.read_text(encoding="utf-8").splitlines() if l.strip()
        ]
        self.assertEqual(len(objets), 2)
        objets[1].update(modifications)
        path.write_text(
            "".join(json.dumps(o, ensure_ascii=False) + "\n" for o in objets),
            encoding="utf-8",
        )
        return path

    def test_m2_verify_rescanne_les_secrets_sans_echo_canary(self):
        self._entrees_manuellement_modifiees(
            {"contenu": "password=" + self.CANARY}
        )
        proc = self.run_cli("verify")
        self.assertEqual(
            proc.returncode,
            1,
            msg="verify doit rescanner et refuser la ligne (exit 1).\n"
            "stdout=%r\nstderr=%r" % (proc.stdout, proc.stderr),
        )
        sortie = proc.stdout + proc.stderr
        self.assertIn("backend.jsonl", sortie)
        self.assertTrue(
            re.search(r"(?<!\d)2(?!\d)", sortie),
            msg="La sortie doit nommer la ligne fautive (ligne 2). Sortie=%r" % sortie,
        )
        self.assertNotIn(
            self.CANARY, sortie, msg="La canary ne doit jamais fuiter dans la sortie"
        )
        self.assertNotIn(self.CANARY.lower(), sortie.lower())

    def test_m2_verify_refuse_champ_inconnu(self):
        self._entrees_manuellement_modifiees({"champ_pirate": "x"})
        proc = self.run_cli("verify")
        self.assertEqual(
            proc.returncode,
            1,
            msg="verify doit refuser un champ inconnu (exit 1).\n"
            "stdout=%r\nstderr=%r" % (proc.stdout, proc.stderr),
        )
        self.assertTrue((proc.stdout + proc.stderr).strip())

    def test_m2_type_invalide_canary_non_echoee(self):
        self.init_projet("alpha")
        canary = "type" + self.CANARY
        proc = self.add_entree(
            "alpha",
            type_=canary,
            titre="Type invalide",
            contenu="Contenu innocent",
        )
        self.assertEqual(proc.returncode, 2)
        self.assertNotIn(canary, proc.stderr + proc.stdout)
        self.assertNotIn(canary.lower(), (proc.stderr + proc.stdout).lower())
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m2_gravite_invalide_canary_non_echoee(self):
        self.init_projet("alpha")
        canary = "gravite" + self.CANARY
        proc = self.add_entree(
            "alpha",
            titre="Gravite invalide",
            contenu="Contenu innocent",
            gravite=canary,
        )
        self.assertEqual(proc.returncode, 2)
        self.assertNotIn(canary, proc.stderr + proc.stdout)
        self.assertNotIn(canary.lower(), (proc.stderr + proc.stdout).lower())
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])


# =====================================================================
# Revue cybersécurité : m2 (bornes) et m3 (contrôles C0)
# =====================================================================


class TestBornesM2M3(GlossaireTestCase):
    def setUp(self):
        super().setUp()
        self.init_projet("alpha")

    def test_m2_titre_301_caracteres_refuse_exit2(self):
        self.add_entree(
            "alpha",
            titre="T" * 301,
            contenu="Contenu innocent",
            attendre_exit=2,
        )
        self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m2_titre_300_caracteres_accepte(self):
        titre = "T" * 300
        self.add_ok("alpha", titre=titre, contenu="Contenu innocent")
        entrees = self.entrees("alpha", "backend")
        self.assertEqual(len(entrees), 1)
        self.assertEqual(len(entrees[0]["titre"]), 300)

    def test_m2_domaine_slug_65_refuse_add_ou_init(self):
        # Spécification « refusé à l'add (exit 2) et/ou init » : au moins l'un
        # des deux chemins doit refuser un slug de 65 caractères.
        domaine_long = "a" * 65
        proc_add = self.add_entree(
            "alpha",
            domaine=domaine_long,
            titre="Domaine trop long",
            contenu="Contenu innocent",
        )
        proc_init = self.run_cli("init", "--projet", domaine_long)
        self.assertTrue(
            proc_add.returncode == 2 or proc_init.returncode == 2,
            msg="Slug de 65 caracteres accepte partout : add exit=%d, init exit=%d"
            % (proc_add.returncode, proc_init.returncode),
        )
        if proc_add.returncode == 2:
            self.assertEqual(self.lignes_brutes("alpha", "backend"), [])
            fichier_long = self.fichier_domaine("alpha", domaine_long)
            self.assertTrue(
                not fichier_long.exists()
                or fichier_long.read_text(encoding="utf-8").strip() == ""
            )
        else:
            # Refus seulement à l'init : rien ne doit avoir été créé pour
            # le projet au slug trop long.
            self.assertEqual(proc_init.returncode, 2)
            self.assertFalse(self.dir_projet(domaine_long).exists())

    def test_m2_domaine_slug_64_accepte(self):
        domaine = "a" * 64
        self.add_ok(
            "alpha", domaine=domaine, titre="Domaine borne haute", contenu="Contenu innocent"
        )
        self.assertEqual(len(self.entrees("alpha", domaine)), 1)

    def test_m3_contenu_c0_refuse_exit2(self):
        for nom, caractere in (
            ("ESC", chr(0x1B)),
            ("SOH", chr(0x01)),
            ("BEL", chr(0x07)),
        ):
            with self.subTest(controle=nom):
                self.add_entree(
                    "alpha",
                    titre="Contenu avec controle C0",
                    contenu="avant" + caractere + "apres",
                    attendre_exit=2,
                )
                self.assertEqual(self.lignes_brutes("alpha", "backend"), [])

    def test_m3_contenu_avec_newline_interne_accepte_une_ligne_json(self):
        contenu = "premiere ligne" + chr(10) + "deuxieme ligne"
        self.add_ok("alpha", titre="Contenu multiligne", contenu=contenu)
        self.assertEqual(
            len(self.lignes_brutes("alpha", "backend")),
            1,
            msg="Un \\n interne reste une seule ligne JSON dans le .jsonl",
        )
        entrees = self.entrees("alpha", "backend")
        self.assertEqual(len(entrees), 1)
        self.assertEqual(entrees[0]["contenu"], contenu)


if __name__ == "__main__":
    unittest.main(verbosity=2)
