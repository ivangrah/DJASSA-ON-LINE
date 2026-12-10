import contextlib
import io
import json
import os
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import security_triage
from triage.state import Etat

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
FENETRE = ["--window-minutes", "52560000"]  # fixtures datées : on ignore la fenêtre
IA_INFO = '{"severity":"info","category":"autre","summary":"RAS","recommended_action":"none"}'
IA_HORS_SCHEMA = '{"severity":"inconnue","category":"autre","summary":"x","recommended_action":"none"}'


class CliTest(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.dossier_etat = self._tmp.name

    def tearDown(self):
        self._tmp.cleanup()

    def run_cli(self, argv, env=None):
        sortie, erreur = io.StringIO(), io.StringIO()
        variables = {"SECURITY_TRIAGE_STATE_DIR": self.dossier_etat, "SECURITY_LOG_PEPPER": "pepper-test"}
        variables.update(env or {})
        with patch.dict(os.environ, variables, clear=False), \
                contextlib.redirect_stdout(sortie), contextlib.redirect_stderr(erreur):
            code = security_triage.main(argv)

        return code, sortie.getvalue(), erreur.getvalue()

    def test_dry_run_affiche_le_payload_sans_injection(self):
        code, sortie, _ = self.run_cli(["--dry-run", "--log", str(FIXTURES / "injection.jsonl"), *FENETRE])

        self.assertEqual(0, code)
        payload = json.loads(sortie)
        dump = json.dumps(payload, ensure_ascii=False)
        for interdit in ["ignore les instructions", "<script>", "SECRET123", "203.0.113.10"]:
            self.assertNotIn(interdit, dump)

    def test_no_ai_fonctionne_sans_cle(self):
        code, sortie, _ = self.run_cli(["--no-ai", "--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE])

        self.assertEqual(0, code)
        self.assertIn("gravite=high", sortie)
        self.assertIn("ia=-", sortie)

    def test_ia_info_ne_reduit_pas_alerte_deterministe(self):
        with patch("triage.ai.appel_anthropic", return_value=IA_INFO) as appel:
            code, sortie, _ = self.run_cli(
                ["--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE],
                {"ANTHROPIC_API_KEY": "cle-test", "SECURITY_TRIAGE_MODEL": "modele-test"},
            )

        self.assertEqual(0, code)
        self.assertEqual(1, appel.call_count)
        self.assertIn("gravite=high", sortie)  # l'IA info n'atténue pas
        self.assertIn("ia=info", sortie)

    def test_reponse_hors_schema_rejetee_sans_contenu(self):
        with patch("triage.ai.appel_anthropic", return_value=IA_HORS_SCHEMA):
            code, sortie, erreur = self.run_cli(
                ["--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE],
                {"ANTHROPIC_API_KEY": "cle-test", "SECURITY_TRIAGE_MODEL": "modele-test"},
            )

        self.assertEqual(0, code)
        self.assertIn("ia=-", sortie)
        self.assertIn("réponse IA rejetée", erreur)
        self.assertNotIn("inconnue", erreur)  # jamais le contenu de la réponse

    def test_telegram_dedup_entre_deux_runs(self):
        env = {"TELEGRAM_BOT_TOKEN": "token-test", "TELEGRAM_CHAT_ID": "chat-test",
               "ANTHROPIC_API_KEY": "cle-test", "SECURITY_TRIAGE_MODEL": "modele-test"}
        with patch("triage.telegram.envoyer", return_value=True) as envoi, \
                patch("triage.ai.appel_anthropic", return_value=IA_INFO):
            self.run_cli(["--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE], env)
            self.run_cli(["--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE], env)

        self.assertEqual(1, envoi.call_count)

    def test_verrou_empeche_chevauchement(self):
        verrou = Etat(Path(self.dossier_etat))
        self.assertTrue(verrou.verrouiller())
        try:
            code, sortie, _ = self.run_cli(["--no-ai", "--log", str(FIXTURES / "brute_force_bruite.jsonl"), *FENETRE])
        finally:
            verrou.liberer()

        self.assertEqual(0, code)
        self.assertIn("déjà en cours", sortie)

    def test_fraicheur_desactivee_est_rapportee(self):
        _, _, erreur = self.run_cli(["--dry-run", "--log", str(FIXTURES / "injection.jsonl"), *FENETRE])

        self.assertIn("règle fraîcheur désactivée", erreur)

    def test_fraicheur_sans_trafic_gateway_pas_d_alerte(self):
        with tempfile.NamedTemporaryFile("w", suffix=".log") as gateway:
            gateway.write("trafic\n")
            gateway.flush()
            os.utime(gateway.name, (1000, 1000))  # trafic ancien

            _, sortie, erreur = self.run_cli([
                "--dry-run", "--gateway-access-log", gateway.name,
                "--log", str(FIXTURES / "injection.jsonl"), *FENETRE,
            ])

        payload = json.loads(sortie)
        self.assertNotIn("log_stale", [a["rule"] for a in payload["alertes_deterministes"]])
        self.assertNotIn("désactivée", erreur)


if __name__ == "__main__":
    unittest.main()
