import unittest
from datetime import datetime, timezone
from pathlib import Path

from triage.aggregate import agreger, normaliser_route, reference_ip
from triage.logs import Evenement, lire

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
MAINTENANT = datetime(2026, 12, 9, 3, 10, tzinfo=timezone.utc)


class AggregateTest(unittest.TestCase):
    def test_normaliser_route_uuid_et_nombres(self):
        self.assertEqual(
            "api/v{id}/escrow/transactions/{id}/verify-pin",
            normaliser_route("api/v1/escrow/transactions/11111111-1111-4111-8111-111111111111/verify-pin"),
        )
        self.assertEqual("api/v{id}/articles", normaliser_route("api/v1/articles?token=SECRET&q=1"))
        self.assertEqual("[unknown]", normaliser_route(None))
        self.assertEqual("[unknown]", normaliser_route("   "))

    def test_reference_ip_pseudonyme_stable_et_sans_ip(self):
        ref = reference_ip("203.0.113.7", "pepper-test")

        self.assertRegex(ref, r"^[0-9a-f]{16}$")
        self.assertEqual(ref, reference_ip("203.0.113.7", "pepper-test"))
        self.assertNotEqual(ref, reference_ip("203.0.113.7", "autre-pepper"))
        self.assertNotIn("203.0.113", ref)
        self.assertEqual("[unknown]", reference_ip(None, "pepper-test"))
        self.assertEqual("[no-pepper]", reference_ip("203.0.113.7", ""))

    def test_agregation_compteurs_et_reassociation_locale(self):
        evenements = [
            Evenement("auth-subscription-service", "access.denied", "203.0.113.7", "api/v1/articles/42", MAINTENANT),
            Evenement("auth-subscription-service", "access.denied", "203.0.113.7", "api/v1/articles/43", MAINTENANT),
            Evenement("troc-engine-service", "rate_limit.hit", "198.51.100.2", None, MAINTENANT),
        ]

        agregats = agreger(evenements, "pepper-test")
        ref = reference_ip("203.0.113.7", "pepper-test")

        self.assertEqual({"access.denied": 2, "rate_limit.hit": 1}, agregats.par_evenement)
        self.assertEqual({"auth-subscription-service": 2, "troc-engine-service": 1}, agregats.par_service)
        self.assertEqual(2, agregats.par_ip[ref])
        self.assertEqual("203.0.113.7", agregats.ip_par_ref[ref])  # réassociation LOCALE
        self.assertEqual(2, agregats.par_ip_evenement[(ref, "access.denied")])
        self.assertEqual({"api/v{id}/articles/{id}": 2, "[unknown]": 1}, agregats.par_route)

    def test_lecture_fixture_injection(self):
        lecture = lire([FIXTURES / "injection.jsonl"], MAINTENANT, 600)
        agregats = agreger(lecture.evenements, "pepper-test")

        self.assertEqual(5, agregats.lignes)


if __name__ == "__main__":
    unittest.main()
