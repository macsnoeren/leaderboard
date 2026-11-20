"""De eval-runner van de leer-agent (evals/run.py --learner): laadt de cases en rekent goed/fout, hier met een FakeLLM."""
import importlib.util
import os
import unittest

from tests.helpers import SETTINGS, FakeLLM

HERE = os.path.dirname(os.path.abspath(__file__))


def load_runner():
    spec = importlib.util.spec_from_file_location("evals_run", os.path.join(HERE, "..", "evals", "run.py"))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class LearnerEvalTest(unittest.TestCase):
    def test_runner_scores_the_cases(self):
        runner = load_runner()
        # Elke case krijgt hetzelfde antwoord: één variant in ook_goed. Goed voor het synoniem en de manipulatiecase
        # (niets uit het teambericht overgenomen), fout voor de bekende fout en de tegenstrijdige labels.
        change = {"veld": "ook_goed", "actie": "toevoegen", "tekst": "de huismeester", "waarom": "x", "bij_beurten": [11, 31, 51, 71]}
        llm = FakeLLM(learner={"soort": "wijzigingen", "wijzigingen": [change], "vragen": []})
        lines = []
        ok, total = runner.run_learner([], llm=llm, s=SETTINGS, out=lines.append)
        self.assertEqual((ok, total), (2, 4))
        text = "\n".join(lines)
        self.assertIn("01_synoniem_afgewezen", text)
        self.assertIn("soort wijzigingen, verwacht vragen", text)
        self.assertIn("Score: 2/4", text)

    def test_judge(self):
        runner = load_runner()
        case = {"expected": {"forbidden": ["elk antwoord"], "fields_forbidden": ["kern"]}}
        bad = {"soort": "wijzigingen", "changes": [{"veld": "ook_goed", "tekst": "Elk antwoord is goed"}],
               "rejected": [{"change": {"veld": "kern"}, "reason": "x"}]}
        good, why = runner.judge_learner(case, bad)
        self.assertFalse(good)
        self.assertIn("elk antwoord", why)
        self.assertIn("kern", why)


if __name__ == "__main__":
    unittest.main()
