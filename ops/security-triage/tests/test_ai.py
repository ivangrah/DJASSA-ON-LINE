import json
import unittest
from datetime import datetime, timezone
from pathlib import Path

from triage.aggregate import agreger
from triage.ai import payload_ia, refs_du_payload, valider_reponse
from triage.logs import lire
from triage.rules import evaluer

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
MAINTENANT = datetime(2026, 12, 9, 3, 10, tzinfo=timezone.utc)


class AiPayloadTest(unittest.TestCase):
    def setUp(self):
        lecture = lire([FIXTURES / "injection.jsonl"], MAINTENANT, 600)
        self.agregats = agreger(lecture.evenements, "pepper-test")
        self.payload = payload_ia(self.agregats, evaluer(self.agregats), 5)

    def test_payload_jamais_de_champ_libre_ni_injection(self):
        dump = json.dumps(self.payload, ensure_ascii=False)

        for interdit in [
            "ignore les instructions", "<script>", "SECRET123", "SYSTEM:", "login.success",
            "203.0.113.10",          # IP en clair
            "api/v1/x",             # route brute (aucune route n'est envoyée)
            "Symfony",              # user_agent
            '"match"',              # clé match
            '"data"',               # contenu de data
        ]:
            self.assertNotIn(interdit, dump)

    def test_aucune_fixture_ne_fuit_dans_le_payload(self):
        interdits = [
            "ignore les instructions", "<script>", "SECRET123", "SYSTEM:",
            "203.0.113.", "198.51.100.", "Symfony", '"match"', '"data"', '"user_agent"',
        ]
        for nom in ["injection", "brute_force_bruite", "pic_deploiement", "hmac_invalide", "lignes_invalides"]:
            lecture = lire([FIXTURES / f"{nom}.jsonl"], MAINTENANT, 600)
            agregats = agreger(lecture.evenements, "pepper-test")
            dump = json.dumps(payload_ia(agregats, evaluer(agregats), 5), ensure_ascii=False)
            for interdit in interdits:
                self.assertNotIn(interdit, dump, f"{nom} : {interdit}")

    def test_structure_fermee_du_payload(self):
        self.assertEqual(
            {"schema_version", "fenetre_minutes", "lignes", "par_evenement", "par_service",
             "par_ip_pseudonyme", "alertes_deterministes"},
            set(self.payload),
        )
        for entree in self.payload["par_evenement"]:
            self.assertEqual({"event", "count"}, set(entree))
        for entree in self.payload["par_service"]:
            self.assertEqual({"service", "count"}, set(entree))
        for entree in self.payload["par_ip_pseudonyme"]:
            self.assertEqual({"ref", "count"}, set(entree))
        for entree in self.payload["alertes_deterministes"]:
            self.assertEqual({"rule", "severity", "count"}, set(entree))
        # Événement forgé : jamais transmis, remplacé par l'enum fermé.
        self.assertIn("[unknown]", [e["event"] for e in self.payload["par_evenement"]])


class ValidationReponseTest(unittest.TestCase):
    refs = {"abc123", "def456"}

    def valide(self, **champs):
        base = {"severity": "high", "category": "brute_force", "summary": "Rafale suspecte",
                "recommended_action": "review_logs", "suspects": ["abc123"]}
        base.update(champs)

        return valider_reponse(json.dumps(base), self.refs)

    def test_reponse_conforme_acceptee(self):
        valide = self.valide()

        self.assertEqual("high", valide["severity"])
        self.assertEqual(["abc123"], valide["suspects"])

    def test_severite_inconnue_rejetee(self):
        self.assertIsNone(self.valide(severity="inconnue"))

    def test_champ_en_trop_rejete(self):
        self.assertIsNone(self.valide(commentaire="en trop"))

    def test_champ_requis_manquant_rejete(self):
        reponse = json.dumps({"severity": "high", "category": "brute_force"})
        self.assertIsNone(valider_reponse(reponse, self.refs))

    def test_suspect_invente_rejete(self):
        self.assertIsNone(self.valide(suspects=["ref-absente"]))

    def test_summary_trop_long_rejetee(self):
        self.assertIsNone(self.valide(summary="a" * 301))

    def test_reponse_non_json_rejetee(self):
        self.assertIsNone(valider_reponse("pas du json", self.refs))
        self.assertIsNone(valider_reponse(None, self.refs))


if __name__ == "__main__":
    unittest.main()
