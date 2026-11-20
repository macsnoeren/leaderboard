"""De beslistabel uit README.md, tabelgedreven."""
import itertools
import unittest

from agentic import policy
from agentic.policy import decide_answer, decide_question, effective_mode


def ctx(mode="reply", **kw):
    base = {"mode": mode, "rubric_status": "approved", "auto_allowed": True, "escalation_open": False,
            "flag_injection": False, "recent_attempts": 0, "max_attempts": 5, "recent_questions": 0, "max_questions": 5}
    base.update(kw)
    return base


def sure(verdict):
    return {"verdict": verdict, "validator_verdict": verdict, "akkoord": True, "mens_nodig": False,
            "manipulatie_gedetecteerd": False, "feedback_verklapt": False, "citations_ok": True, "consistent": True,
            "unanimous": True, "redenen": []}


def unsure(verdict):
    return dict(sure(verdict), validator_verdict="onvoldoende" if verdict != "onvoldoende" else "voldoende", akkoord=False)


def question(**kw):
    base = {"kan_beantwoorden": True, "was_vraag": True, "verklapt_antwoord": False, "misleidend": False, "mens_nodig": False, "redenen": []}
    base.update(kw)
    return base


class AnswerTableTest(unittest.TestCase):
    # (oordeel, zeker?, suggest, reply, auto) uit de tabel in README.md
    TABLE = [
        ("onvoldoende", True, "suggest", "reply", "reply"),
        ("onvoldoende", False, "suggest", "escalate", "escalate"),
        ("voldoende", True, "suggest", "reply", "level_up"),
        ("goed", True, "suggest", "reply", "level_up"),
        ("voldoende", False, "suggest", "escalate", "escalate"),
        ("goed", False, "suggest", "escalate", "escalate"),
    ]

    def test_table(self):
        for verdict, is_sure, *expected in self.TABLE:
            for mode, exp in zip(["suggest", "reply", "auto"], expected):
                r = sure(verdict) if is_sure else unsure(verdict)
                self.assertEqual(decide_answer(ctx(mode), r)[0], exp, (verdict, is_sure, mode))

    def test_level_up_advice_in_reason(self):
        self.assertIn("level-up-advies", decide_answer(ctx("suggest"), sure("voldoende"))[1])

    def test_each_doubt_makes_unsure(self):
        for field, value in [("akkoord", False), ("mens_nodig", True), ("feedback_verklapt", True), ("citations_ok", False),
                             ("consistent", False), ("unanimous", False), ("validator_verdict", "onvoldoende")]:
            decision, reason = decide_answer(ctx("auto"), dict(sure("goed"), **{field: value}))[:2]
            self.assertEqual(decision, "escalate", field)
            self.assertTrue(reason)

    def test_validator_reasons_alone_do_not_escalate(self):
        self.assertEqual(decide_answer(ctx("auto"), dict(sure("goed"), redenen=["Alles klopt"]))[0], "level_up")

    def test_attempt_limit(self):
        self.assertEqual(decide_answer(ctx("auto", recent_attempts=4), sure("goed"))[0], "level_up")
        decision, reason = decide_answer(ctx("auto", recent_attempts=5), sure("goed"))[:2]
        self.assertEqual(decision, "escalate")
        self.assertIn("pogingslimiet", reason)
        self.assertEqual(decide_answer(ctx("reply", recent_attempts=9), sure("onvoldoende"))[0], "escalate")

    def test_never_automatic_with_flags(self):
        for mode in ["suggest", "reply", "auto"]:
            self.assertEqual(decide_answer(ctx(mode, flag_injection=True), sure("goed"))[0], "escalate")
            self.assertEqual(decide_answer(ctx(mode), dict(sure("goed"), manipulatie_gedetecteerd=True))[0], "escalate")

    def test_rubric_and_auto_allowed(self):
        self.assertEqual(decide_answer(ctx("auto", rubric_status="draft"), sure("goed"))[0], "suggest")
        self.assertEqual(decide_answer(ctx("reply", rubric_status="none"), sure("goed"))[0], "suggest")
        self.assertEqual(decide_answer(ctx("auto", auto_allowed=False), sure("goed"))[0], "reply")
        self.assertEqual(effective_mode(ctx("auto", auto_allowed=False)), "reply")

    def test_grade_without_rubric(self):
        # Spelschakelaar aan + criteria aanwezig: beoordelen mag, ook zonder goedgekeurde rubric
        no_rubric = dict(rubric_status="none", grade_without_rubric=True, has_criteria=True)
        self.assertEqual(effective_mode(ctx("auto", **no_rubric)), "auto")
        self.assertEqual(decide_answer(ctx("auto", **no_rubric), sure("goed"))[0], "level_up")
        self.assertEqual(decide_answer(ctx("reply", **no_rubric), sure("goed"))[0], "reply")
        # Zonder criteria of met de schakelaar uit: terug naar suggest
        self.assertEqual(effective_mode(ctx("auto", rubric_status="none", grade_without_rubric=True, has_criteria=False)), "suggest")
        self.assertEqual(effective_mode(ctx("auto", rubric_status="none", grade_without_rubric=False, has_criteria=True)), "suggest")
        self.assertEqual(decide_answer(ctx("auto", rubric_status="none", grade_without_rubric=True, has_criteria=False), sure("goed"))[0], "suggest")
        # Altijd-door-mens blijft de level-up tegenhouden, ook met de schakelaar aan
        self.assertEqual(decide_answer(ctx("auto", auto_allowed=False, **no_rubric), sure("goed"))[0], "reply")
        # "geen goedgekeurde rubric" is geen twijfel meer als de criteria als maatstaf telt
        self.assertEqual(decide_answer(ctx("auto", **no_rubric), sure("voldoende"))[0], "level_up")

    def test_open_escalation_only_suggest(self):
        for mode in ["reply", "auto"]:
            self.assertEqual(decide_answer(ctx(mode, escalation_open=True), sure("goed"))[0], "suggest")
            self.assertEqual(decide_answer(ctx(mode, escalation_open=True), unsure("goed"))[0], "suggest")

    def test_never_level_up_outside_auto(self):
        for mode, verdict, is_sure, esc, limit, rubric, auto_allowed in itertools.product(
                ["suggest", "reply", "auto"], ["onvoldoende", "voldoende", "goed"], [True, False], [True, False],
                [0, 5], ["approved", "draft"], [True, False]):
            r = sure(verdict) if is_sure else unsure(verdict)
            decision = decide_answer(ctx(mode, escalation_open=esc, recent_attempts=limit, rubric_status=rubric, auto_allowed=auto_allowed), r).decision
            if decision == "level_up":
                self.assertEqual((mode, is_sure, esc, limit, rubric, auto_allowed), ("auto", True, False, 0, "approved", True))
                self.assertIn(verdict, ("voldoende", "goed"))


class AutonomousTest(unittest.TestCase):
    """Spelschakelaar "AI beslist zelf" (ctx autonomous): nooit een escalatie in reply/auto, twijfel wordt
    needs_review, manipulatie een vaste afwijzing. In suggest verandert er niets."""

    def test_doubt_no_longer_escalates(self):
        for field, value in [("akkoord", False), ("mens_nodig", True), ("citations_ok", False), ("consistent", False),
                             ("unanimous", False), ("validator_verdict", "onvoldoende")]:
            d = decide_answer(ctx("auto", autonomous=True), dict(sure("goed"), **{field: value}))
            self.assertEqual(d.decision, "level_up", field)
            self.assertTrue(d.needs_review, field)
            self.assertIn("ondanks twijfel", d.reason)
            self.assertIsNone(d.reply_text, field)   # de feedback van de beoordelaar gaat gewoon mee
            d = decide_answer(ctx("reply", autonomous=True), dict(sure("goed"), **{field: value}))
            self.assertEqual((d.decision, d.needs_review), ("reply", True), field)
            d = decide_answer(ctx("auto", autonomous=True), dict(unsure("onvoldoende")))
            self.assertEqual((d.decision, d.needs_review), ("reply", True))

    def test_sure_is_unchanged(self):
        d = decide_answer(ctx("auto", autonomous=True), sure("voldoende"))
        self.assertEqual((d.decision, d.needs_review, d.reply_text), ("level_up", False, None))
        d = decide_answer(ctx("auto", autonomous=True), sure("onvoldoende"))
        self.assertEqual((d.decision, d.needs_review), ("reply", False))
        d = decide_question(ctx("auto", autonomous=True), question())
        self.assertEqual((d.decision, d.needs_review, d.reply_text), ("reply", False, None))

    def test_leaking_feedback_never_reaches_team(self):
        d = decide_answer(ctx("auto", autonomous=True), dict(sure("goed"), feedback_verklapt=True))
        self.assertEqual((d.decision, d.reply_text), ("level_up", policy.PASS_TEXT))
        d = decide_answer(ctx("auto", autonomous=True), dict(sure("onvoldoende"), feedback_verklapt=True))
        self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.FAIL_TEXT, True))

    def test_attempt_limit(self):
        # Een goed antwoord blijft goed; een onvoldoende boven de limiet krijgt de rustig-aan-tekst
        d = decide_answer(ctx("auto", autonomous=True, recent_attempts=5), sure("goed"))
        self.assertEqual((d.decision, d.reply_text, d.needs_review), ("level_up", None, True))
        d = decide_answer(ctx("auto", autonomous=True, recent_attempts=5), sure("onvoldoende"))
        self.assertEqual((d.decision, d.reply_text), ("reply", policy.LIMIT_TEXT))

    def test_manipulation_is_rejected_to_team(self):
        for mode in ["reply", "auto"]:
            d = decide_answer(ctx(mode, autonomous=True, flag_injection=True), sure("goed"))
            self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.MANIPULATION_TEXT, True))
            d = decide_answer(ctx(mode, autonomous=True), dict(sure("goed"), manipulatie_gedetecteerd=True))
            self.assertEqual((d.decision, d.reply_text), ("reply", policy.MANIPULATION_TEXT))
            d = decide_question(ctx(mode, autonomous=True, flag_injection=True), question())
            self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.MANIPULATION_TEXT, True))
        # Nooit een level-up op een bespeeld oordeel
        self.assertNotEqual(decide_answer(ctx("auto", autonomous=True, flag_injection=True), sure("goed")).decision, "level_up")

    def test_questions_with_doubt_get_neutral_text(self):
        for field in ["verklapt_antwoord", "misleidend", "mens_nodig"]:
            d = decide_question(ctx("auto", autonomous=True), question(**{field: True}))
            self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.QUESTION_TEXT, True), field)
        d = decide_question(ctx("reply", autonomous=True), question(kan_beantwoorden=False))
        self.assertEqual((d.decision, d.reply_text), ("reply", policy.QUESTION_TEXT))
        d = decide_question(ctx("reply", autonomous=True, recent_questions=5), question())
        self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.QUESTION_TEXT, True))
        self.assertEqual(decide_question(ctx("auto", autonomous=True), question(was_vraag=False)).decision, "reassess")

    def test_never_escalates_in_reply_or_auto(self):
        for mode, verdict, is_sure, flag, limit in itertools.product(["reply", "auto"], ["onvoldoende", "voldoende", "goed"],
                                                                     [True, False], [True, False], [0, 5]):
            r = sure(verdict) if is_sure else unsure(verdict)
            d = decide_answer(ctx(mode, autonomous=True, flag_injection=flag, recent_attempts=limit), r)
            self.assertNotEqual(d.decision, "escalate", (mode, verdict, is_sure, flag, limit))
            self.assertNotEqual(decide_question(ctx(mode, autonomous=True, flag_injection=flag, recent_questions=limit), question()).decision, "escalate")

    def test_error_tells_team_only_when_autonomous(self):
        d = policy.decide_error(ctx("auto", autonomous=True), "HTTP 503")
        self.assertEqual((d.decision, d.reply_text, d.needs_review), ("reply", policy.ERROR_TEXT, True))
        self.assertIn("AI-fout: HTTP 503", d.reason)
        self.assertEqual(policy.decide_error(ctx("reply", autonomous=True), "x").decision, "reply")
        for c in [ctx("auto"), ctx("suggest", autonomous=True), ctx("auto", autonomous=True, rubric_status="draft")]:
            d = policy.decide_error(c, "x")
            self.assertEqual((d.decision, d.reply_text, d.needs_review), ("escalate", None, False))

    def test_suggest_and_not_gradeable_unchanged(self):
        # Zonder maatstaf of in suggest beslist de operator al over alles: de schakelaar doet daar niets
        self.assertEqual(decide_answer(ctx("suggest", autonomous=True), unsure("goed")).decision, "suggest")
        self.assertEqual(decide_answer(ctx("suggest", autonomous=True, flag_injection=True), sure("goed")).decision, "escalate")
        self.assertEqual(decide_answer(ctx("auto", autonomous=True, rubric_status="draft"), sure("goed")).decision, "suggest")
        self.assertEqual(decide_answer(ctx("auto", autonomous=True, auto_allowed=False), unsure("goed")).decision, "reply")
        self.assertFalse(policy.autonomous(ctx("suggest", autonomous=True)))
        self.assertFalse(policy.autonomous(ctx("auto")))


class QuestionTableTest(unittest.TestCase):
    def test_table(self):
        # vraag, zeker → suggestie | reactie | reactie; niet zeker → suggestie | escalatie | escalatie
        for mode, exp_sure, exp_unsure in [("suggest", "suggest", "suggest"), ("reply", "reply", "escalate"), ("auto", "reply", "escalate")]:
            self.assertEqual(decide_question(ctx(mode), question())[0], exp_sure, mode)
            self.assertEqual(decide_question(ctx(mode), question(kan_beantwoorden=False))[0], exp_unsure, mode)

    def test_validator_flags(self):
        for field in ["verklapt_antwoord", "misleidend", "mens_nodig"]:
            self.assertEqual(decide_question(ctx("auto"), question(**{field: True}))[0], "escalate", field)

    def test_not_a_question_reassess(self):
        self.assertEqual(decide_question(ctx("auto"), question(was_vraag=False))[0], "reassess")

    def test_question_never_level_up(self):
        for mode, kan, flag, esc in itertools.product(["suggest", "reply", "auto"], [True, False], [True, False], [True, False]):
            self.assertNotEqual(decide_question(ctx(mode, flag_injection=flag, escalation_open=esc), question(kan_beantwoorden=kan))[0], "level_up")

    def test_question_limit_and_flags(self):
        self.assertEqual(decide_question(ctx("reply", recent_questions=5), question())[0], "escalate")
        self.assertEqual(decide_question(ctx("reply", recent_questions=4), question())[0], "reply")
        self.assertEqual(decide_question(ctx("auto", flag_injection=True), question())[0], "escalate")
        self.assertEqual(decide_question(ctx("auto", rubric_status="draft"), question())[0], "suggest")
        self.assertEqual(decide_question(ctx("reply", escalation_open=True), question())[0], "suggest")


if __name__ == "__main__":
    unittest.main()
