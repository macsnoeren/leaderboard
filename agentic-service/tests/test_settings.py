"""Config per agent, ASSESSOR_MODELS als lijst, standaarden."""
import os
import types
import unittest
from unittest import mock

from agentic.settings import DEFAULTS, from_env, is_cloud_model, load_settings, local_models, split_models

# The config.py of the Docker image (the one neo.jmnl.nl runs) is written inline
# in docker/Dockerfile.agent, as a heredoc; the test runs exactly that text.
DOCKERFILE = os.path.join(os.path.dirname(__file__), "..", "..", "docker", "Dockerfile.agent")


def docker_config_source():
    with open(DOCKERFILE, encoding="utf-8") as fh:
        text = fh.read()
    start = text.index("COPY <<'EOF' /app/config.py\n") + len("COPY <<'EOF' /app/config.py\n")
    return text[start:text.index("\nEOF\n", start)]


def load_docker_config(env):
    module = types.ModuleType("docker_agent_config")
    with mock.patch.dict(os.environ, env, clear=True):
        exec(compile(docker_config_source(), DOCKERFILE, "exec"), module.__dict__)
    return module


class SettingsTest(unittest.TestCase):
    def test_split_models(self):
        self.assertEqual(split_models("a, b"), ["a", "b"])
        self.assertEqual(split_models("a b,,c"), ["a", "b", "c"])
        self.assertEqual(split_models([" a ", ""]), ["a"])

    def test_env_assessor_models_list(self):
        self.assertEqual(from_env({"AI_ASSESSOR_MODELS": "a, b"})["ASSESSOR_MODELS"], ["a", "b"])

    def test_env_defaults(self):
        values = from_env({})
        self.assertEqual(values["INTENT_MODEL"], "gpt-oss:20b-cloud")
        self.assertEqual(values["INTENT_THINK"], "low")
        self.assertEqual(values["ASSESSOR_THINK"], "medium")
        self.assertEqual(values["VALIDATOR_MODEL"], "gpt-oss:120b-cloud")
        self.assertEqual(values["VALIDATOR_THINK"], "high")
        self.assertEqual(values["DESIGNER_MODEL"], "gpt-oss:120b-cloud")
        self.assertEqual(values["OLLAMA_URL"], "http://localhost:11434/api/chat")
        self.assertEqual(values["POLL_INTERVAL"], 10)
        self.assertEqual(values["MAX_CHAT_TOKENS"], 20000)
        self.assertEqual(values["ASSESSOR_MODELS"], ["gpt-oss:20b-cloud"])

    def test_env_overrides(self):
        values = from_env({"AI_INTENT_MODEL": "qwen3:4b", "AI_INTENT_THINK": "", "AI_POLL_INTERVAL": "30"})
        self.assertEqual(values["INTENT_MODEL"], "qwen3:4b")
        self.assertEqual(values["INTENT_THINK"], "low")  # leeg = standaard
        self.assertEqual(values["POLL_INTERVAL"], 30)

    def test_docker_agent_config(self):
        # The image reads the key and the address under the names of the node's
        # leaderboard.env and maps them onto AI_API_KEY and AI_BASE_URL.
        module = load_docker_config({"LEADERBOARD_API_KEY": "k", "LEADERBOARD_API_URL": "http://x/api.php",
                                     "AI_ASSESSOR_MODELS": "a, b", "AI_VALIDATOR_THINK": "medium"})
        self.assertEqual(module.ASSESSOR_MODELS, ["a", "b"])
        self.assertEqual(module.VALIDATOR_THINK, "medium")
        self.assertEqual(module.API_KEY, "k")
        self.assertEqual(module.BASE_URL, "http://x/api.php")
        self.assertEqual(module.HELPER_MODEL, DEFAULTS["HELPER_MODEL"])
        self.assertEqual(module.API_KEY_DB, "")  # alleen gezet als de entrypoint de key uit de database haalt
        self.assertEqual(module.API_KEY_NAME, "docker-agent")
        module = load_docker_config({"AI_API_KEY_DB": "/data/leaderboard.db"})
        self.assertEqual(module.API_KEY_DB, "/data/leaderboard.db")

    def test_cloud_only(self):
        self.assertTrue(is_cloud_model("gpt-oss:20b-cloud"))
        self.assertTrue(is_cloud_model("kimi-k2.6:cloud"))
        self.assertFalse(is_cloud_model("qwen2.5:1.5b"))
        self.assertFalse(is_cloud_model("gpt-oss:20b"))
        self.assertTrue(from_env({})["CLOUD_ONLY"])
        self.assertEqual(local_models(from_env({})), [])  # standaardmodellen zijn allemaal cloud
        values = from_env({"AI_ASSESSOR_MODELS": "gpt-oss:20b-cloud, qwen3:4b", "AI_INTENT_MODEL": "gemma3:1b"})
        self.assertEqual(local_models(values), ["gemma3:1b", "qwen3:4b"])
        self.assertEqual(local_models(from_env({"AI_INTENT_MODEL": "gemma3:1b", "AI_CLOUD_ONLY": "0"})), [])
        self.assertFalse(load_settings(types.SimpleNamespace(CLOUD_ONLY=False)).CLOUD_ONLY)

    def test_load_settings_from_module(self):
        cfg = types.SimpleNamespace(API_KEY="k", ASSESSOR_MODELS="x y", POLL_INTERVAL=None)
        settings = load_settings(cfg)
        self.assertEqual(settings.ASSESSOR_MODELS, ["x", "y"])
        self.assertEqual(settings.POLL_INTERVAL, 10)
        self.assertEqual(settings.DESIGNER_THINK, "high")


if __name__ == "__main__":
    unittest.main()
