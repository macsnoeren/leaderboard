"""Client voor api.php: URL, methode, header X-API-Token en body; 409 bij claim = False; bij een 401 de key
opnieuw inlezen."""
import os
import sqlite3
import tempfile
import unittest
from unittest import mock

from agentic.api import ApiClient, ApiError, MaintenanceError, read_api_key


def response(status=200, data=None):
    r = mock.Mock()
    r.status_code = status
    r.json.return_value = data if data is not None else {"status": "success"}
    return r


class ApiTest(unittest.TestCase):
    def setUp(self):
        self.session = mock.Mock()
        self.api = ApiClient("http://app/api.php", "geheim", "agent-1", session=self.session)

    def last(self):
        args, kwargs = self.session.request.call_args
        return args, kwargs

    def test_get_pending(self):
        self.session.request.return_value = response(data=[{"team_id": 1}])
        self.assertEqual(self.api.get_pending(), [{"team_id": 1}])
        (method, url), kwargs = self.last()
        self.assertEqual((method, url), ("GET", "http://app/api.php"))
        self.assertEqual(kwargs["params"], {"action": "get_pending"})
        self.assertEqual(kwargs["headers"]["X-API-Token"], "geheim")

    def test_get_pending_limit(self):
        self.session.request.return_value = response(data=[])
        self.api.get_pending(limit=5)
        self.assertEqual(self.last()[1]["params"], {"limit": 5, "action": "get_pending"})

    def test_claim_task(self):
        self.session.request.return_value = response()
        self.assertTrue(self.api.claim_task(5))
        (method, _), kwargs = self.last()
        self.assertEqual(method, "POST")
        self.assertEqual(kwargs["params"], {"action": "claim_task"})
        self.assertEqual(kwargs["json"], {"team_id": 5, "agent_id": "agent-1"})

    def test_claim_conflict_is_false(self):
        self.session.request.return_value = response(409, {"error": "Task already claimed"})
        self.assertFalse(self.api.claim_task(5))
        self.assertFalse(self.api.claim_design(5))

    def test_submit_evaluation(self):
        self.session.request.return_value = response(data={"status": "success", "decision": "suggest"})
        self.assertEqual(self.api.submit_evaluation({"team_id": 1, "decision": "suggest"})["decision"], "suggest")
        _, kwargs = self.last()
        self.assertEqual(kwargs["params"], {"action": "submit_evaluation"})
        self.assertEqual(kwargs["json"]["agent_id"], "agent-1")
        self.assertEqual(kwargs["json"]["team_id"], 1)

    def test_submit_error_raises(self):
        self.session.request.return_value = response(400, {"error": "Ongeldige intent"})
        with self.assertRaises(ApiError) as ctx:
            self.api.submit_evaluation({"team_id": 1})
        self.assertEqual(ctx.exception.status, 400)

    def test_heartbeat_model_ok(self):
        self.session.request.return_value = response()
        self.api.heartbeat(False)
        _, kwargs = self.last()
        self.assertEqual(kwargs["params"], {"action": "heartbeat"})
        self.assertEqual(kwargs["json"], {"model_ok": False, "agent_id": "agent-1"})

    def test_unauthorized(self):
        self.session.request.return_value = response(401, {"error": "Unauthorized"})
        with self.assertRaises(ApiError):
            self.api.get_pending()

    def test_design_actions(self):
        self.session.request.return_value = response(data=[{"assignment_id": 3}])
        self.assertEqual(self.api.get_design_jobs(), [{"assignment_id": 3}])
        self.session.request.return_value = response()
        self.assertTrue(self.api.claim_design(3))
        self.assertEqual(self.last()[1]["json"], {"assignment_id": 3, "agent_id": "agent-1"})
        self.api.submit_design({"assignment_id": 3, "questions": ["Vraag?"]})
        self.assertEqual(self.last()[1]["params"], {"action": "submit_design"})

    def test_learn_actions(self):
        self.session.request.return_value = response(data={"job": {"job_id": 4}})
        self.assertEqual(self.api.claim_learn(), {"job_id": 4})
        self.assertEqual(self.last()[1]["params"], {"action": "claim_learn"})
        self.session.request.return_value = response(409, {"error": "niet van jou"})
        self.assertFalse(self.api.learn_progress(4, 50, "Opdracht 1"))
        self.session.request.return_value = response()
        self.api.submit_learn(4, html="<p>r</p>", proposals=[{"assignment_number": 1}], questions=[])
        self.assertEqual(self.last()[1]["json"], {"job_id": 4, "html": "<p>r</p>", "proposals": [{"assignment_number": 1}],
                                                  "questions": [], "agent_id": "agent-1"})
        self.api.submit_learn(4, error="kapot")
        self.assertEqual(self.last()[1]["json"], {"job_id": 4, "error": "kapot", "agent_id": "agent-1"})

    def test_token_not_in_url(self):
        self.session.request.return_value = response(data=[])
        self.api.get_pending()
        _, kwargs = self.last()
        self.assertNotIn("token", kwargs["params"])

    def test_unregister(self):
        self.session.request.return_value = response()
        self.api.unregister_agent()
        self.assertEqual(self.last()[1]["params"], {"action": "unregister_agent"})


class MaintenanceApiTest(unittest.TestCase):
    def test_503_raises_maintenance(self):
        session = mock.Mock()
        session.request.return_value = response(503, {"error": "maintenance"})
        api = ApiClient("http://app/api.php", "geheim", "agent-1", session=session)
        with self.assertRaises(MaintenanceError):
            api.get_pending()


class KeyReloadTest(unittest.TestCase):
    def setUp(self):
        self.session = mock.Mock()
        self.keys = ["geheim"]
        self.api = ApiClient("http://app/api.php", "geheim", "agent-1", session=self.session,
                             key_loader=lambda: self.keys[-1])

    def sent_keys(self):
        return [c.kwargs["headers"]["X-API-Token"] for c in self.session.request.call_args_list]

    def test_new_key_after_401(self):
        # Na een restore: de oude key werkt niet meer, de database heeft een nieuwe
        self.keys.append("nieuw")
        self.session.request.side_effect = [response(401, {"error": "Unauthorized"}), response(data=[])]
        self.assertEqual(self.api.get_pending(), [])
        self.assertEqual(self.sent_keys(), ["geheim", "nieuw"])
        self.assertEqual(self.api.api_key, "nieuw")
        # Daarna gaat de nieuwe key gewoon mee
        self.session.request.side_effect = None
        self.session.request.return_value = response(data=[])
        self.api.get_pending()
        self.assertEqual(self.sent_keys()[-1], "nieuw")

    def test_same_key_is_not_retried(self):
        self.session.request.return_value = response(401, {"error": "Unauthorized"})
        with self.assertRaises(ApiError) as ctx:
            self.api.get_pending()
        self.assertEqual(ctx.exception.status, 401)
        self.assertEqual(self.session.request.call_count, 1)

    def test_new_key_also_refused_retries_once(self):
        self.session.request.return_value = response(401, {"error": "Unauthorized"})
        keys = iter(["nieuw", "nog-nieuwer"])
        self.api.key_loader = lambda: next(keys)
        with self.assertRaises(ApiError):
            self.api.get_pending()
        self.assertEqual(self.sent_keys(), ["geheim", "nieuw"])

    def test_loader_failure_or_empty_keeps_401(self):
        self.session.request.return_value = response(401, {"error": "Unauthorized"})
        for loader in (lambda: None, lambda: "", mock.Mock(side_effect=RuntimeError("weg"))):
            self.api.key_loader = loader
            with self.assertRaises(ApiError):
                self.api.get_pending()
        self.assertEqual(self.api.api_key, "geheim")

    def test_without_loader(self):
        self.api.key_loader = None
        self.session.request.return_value = response(401, {"error": "Unauthorized"})
        with self.assertRaises(ApiError):
            self.api.get_pending()
        self.assertEqual(self.session.request.call_count, 1)


class ReadApiKeyTest(unittest.TestCase):
    def test_reads_key_by_name(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "leaderboard.db")
            db = sqlite3.connect(path)
            db.execute("CREATE TABLE api_keys (id INTEGER PRIMARY KEY, key_name TEXT, api_key TEXT)")
            db.execute("INSERT INTO api_keys (key_name, api_key) VALUES ('ander', 'x'), ('docker-agent', 'sleutel')")
            db.commit()
            db.close()
            self.assertEqual(read_api_key(path, "docker-agent"), "sleutel")
            self.assertIsNone(read_api_key(path, "bestaat-niet"))

    def test_missing_database(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.assertIsNone(read_api_key(os.path.join(tmp, "geen.db"), "docker-agent"))


if __name__ == "__main__":
    unittest.main()
