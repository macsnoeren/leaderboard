"""Leer-agent van de AI-leerronde (learn.py): stelt per opdracht wijzigingen in de rubric voor op grond van de
afwijkingen tussen de AI van toen en de operator, of stelt vragen aan de operator, of zegt dat er niets aan de
rubric ligt.

Het model geeft een lijst wijzigingen, geen hele rubric: de code past ze toe (learn.apply_changes()), zodat het
model niets kan veranderen wat het niet noemt en elke wijziging terug te voeren is op beurten. Wat mag en wat erin
mag staan controleert de code (learn.check_changes()). Keurt de code wijzigingen af, dan krijgt het model één
nieuwe poging met de redenen erbij; wat daarna nog afgekeurd wordt valt weg en staat met de reden in het rapport.

De prompt bevat geen teamnamen, e-mailadressen of namen van operators: de beurten heten naar hun berichtnummer,
teamtekst staat in data-blokken.
"""
from .. import context, schemas
from . import run, system_prompt

DIRECTIONS = {"strenger": "STRENGER (de AI wees af, de operator vond het goed genoeg)",
              "soepeler": "SOEPELER (de AI keurde goed, de operator vond het (nog) niet goed)"}
DECISIONS = {"level_up": "zette het team een level omhoog", "reply": "stuurde het team een reactie", "suggest": "deed een suggestie",
             "escalate": "vroeg een operator", "ignored": "deed niets"}
REASONS = {"te_streng": "te streng", "te_soepel": "te soepel"}
# Zoveel berichten van de chat vóór de beurt gaan mee (genoeg voor een antwoord in delen)
CONTEXT_MESSAGES = 6


def _turn_block(t, team_messages):
    """Eén afwijking als tekst: de chat tot en met de beurt (zonder namen), wat de AI deed en wat de operator deed."""
    old = t.get("old") or {}
    lines = [f"Beurt {t['id']}: {DIRECTIONS.get(t['old_category'], t['old_category'])}"]
    before = [m for m in team_messages if m.get("id") is not None][-CONTEXT_MESSAGES:]
    for m in before:
        marker = "  ← BEURT" if m["id"] == t["id"] else ""
        lines.append(f"  [{context.ROLES.get(m['sender'], m['sender'])}]{marker} {context.neutralize(m.get('text', ''))}")
    lines.append(f"  AI toen: intentie {old.get('intent')}, oordeel {old.get('verdict') or '-'}, {DECISIONS.get(old.get('decision'), old.get('decision'))}."
                 + (f" Reden: {context.neutralize(old.get('reason', ''))[:500]}" if old.get("reason") else ""))
    lines.append(f"  Operator: {t.get('truth_text') or ('goed' if t.get('truth') else 'nog niet goed')}"
                 + (f"; reden: {REASONS.get(t['reason'], t['reason'])}" if t.get("reason") else "")
                 + (f"; notitie: {context.neutralize(t['note'])}" if t.get("note") else ""))
    return "\n".join(lines)


def build_prompt(assignment, deviations, team_chats, allow_questions, dialog=(), feedback=None):
    """De prompt voor de leer-agent. `team_chats` geeft per beurt-id de berichten van dat level tot en met de beurt."""
    lines = [f"Titel: {context.neutralize(assignment.get('title', ''))}",
             f"Beschrijving: {context.neutralize(assignment.get('description', ''))}",
             f"Instructie (wat het team moet doen): {context.neutralize(assignment.get('instruction', ''))}",
             f"Antwoord van de operator (criteria): {context.neutralize(assignment.get('criteria', ''))}"]
    parts = [context.block("OPDRACHT", "\n".join(lines)), context.rubric_block(assignment.get("rubric"))]
    clar = assignment.get("clarifications") or []
    if clar:
        parts.append(context.block("VERDUIDELIJKINGEN OPERATOR", "\n".join(
            f"{'Vraag van de AI' if c.get('role') == 'ai' else 'Antwoord van de operator'}: {context.neutralize(c.get('message', ''))}" for c in clar)))
    parts.append(context.block("AFWIJKINGEN", "\n\n".join(_turn_block(t, team_chats.get(t["id"], [])) for t in deviations)))
    asked = []
    for q, a in dialog:
        answer = "(nog geen antwoord)"
        if a is not None:
            answer = ("overgeslagen" if a.get("overgeslagen") or a.get("vervallen")
                      else (f"label: dit antwoord was {'goed' if a.get('label') == 'goed' else 'niet goed'}" if a.get("label")
                            else context.neutralize(a.get("antwoord", ""))))
        asked.append(f"Vraag van de AI (beurten {', '.join(str(x) for x in q.get('bij_beurten') or [])}): {context.neutralize(q.get('tekst', ''))}\n"
                     f"Antwoord van de operator: {answer}")
    if asked:
        parts.append(context.block("EERDERE VRAGEN EN ANTWOORDEN", "\n\n".join(asked)))
    parts.append("GEEN VRAGEN: geef wijzigingen of \"geen\"." if not allow_questions
                 else "Je mag wijzigingen geven, 1 tot 3 vragen stellen, of \"geen\" kiezen.")
    if feedback:
        parts.append("Je vorige voorstel had wijzigingen die de controles afkeurden:\n" + "\n".join(f"- {f}" for f in feedback)
                     + "\nGeef een verbeterde lijst (de goedgekeurde wijzigingen mag je herhalen).")
    return "\n\n".join(parts)


def check_questions(questions, deviation_ids, answered, max_questions):
    """Foutmelding of None: 1 tot max_questions vragen, elk met een tekst en minstens één beurt die een afwijking is,
    en geen vraag die alleen over beurten gaat waar al een beantwoorde of overgeslagen vraag over is."""
    if not 1 <= len(questions) <= max_questions:
        return f"stel 1 tot {max_questions} vragen"
    for q in questions:
        turns = set(q.get("bij_beurten") or [])
        if not str(q.get("tekst", "")).strip():
            return "een vraag zonder tekst"
        if not turns & set(deviation_ids):
            return "elke vraag noemt in bij_beurten minstens één beurt uit AFWIJKINGEN"
        if turns <= set(answered):
            return "over deze beurten heeft de operator al een vraag beantwoord of overgeslagen; vraag het niet opnieuw"
    return None


def make_check(allow_questions, deviation_ids, answered, max_questions):
    def check(obj):
        if obj["soort"] == "vragen":
            if not allow_questions:
                return "vragen zijn in deze ronde niet toegestaan (GEEN VRAGEN): geef wijzigingen of \"geen\""
            return check_questions(obj.get("vragen") or [], deviation_ids, answered, max_questions)
        if obj["soort"] == "wijzigingen" and not obj.get("wijzigingen"):
            return "soort wijzigingen zonder wijzigingen: geef ze, of kies \"geen\""
        return None
    return check


def _team_chats(job_teams, deviations):
    """Per beurt-id de berichten van dat team en level tot en met de beurt."""
    chats = {}
    by_team = {t["team_id"]: t for t in job_teams}
    for d in deviations:
        team = by_team.get(d["team_id"]) or {}
        msgs = [m for m in team.get("messages", []) if m.get("level") == d["level"]]
        chats[d["id"]] = msgs[:d["index"] + 1]
    return chats


def propose(llm, settings, assignment, deviations, known, allow_questions=True, max_changes=8, max_questions=3,
            answered=(), dialog=(), teams=None):
    """({'soort', 'changes', 'rejected', 'rubric', 'questions', 'toelichting'}, meta). `known` is learn.known_text_job()
    (de tekst van de operator, voor de controles); `teams` de teams uit de taak (voor de chat bij elke beurt)."""
    from .. import learn  # noqa: PLC0415 - learn importeert deze module

    deviation_ids = [d["id"] for d in deviations]
    chats = _team_chats(teams if teams is not None else [], deviations) if teams is not None else {
        d["id"]: [{"id": d["id"], "sender": "team", "text": d.get("text", "")}] for d in deviations}
    check = make_check(allow_questions, deviation_ids, answered, max_questions)
    feedback = None
    attempts = []
    for attempt in (1, 2):
        user = build_prompt(assignment, deviations, chats, allow_questions, dialog, feedback)
        output, meta = run(llm, settings.DESIGNER_MODEL, settings.DESIGNER_THINK, system_prompt("learner"), user, schemas.LEARNER, check=check)
        if output["soort"] == "vragen":
            questions = [{"tekst": q["tekst"].strip(), "bij_beurten": [int(x) for x in q["bij_beurten"]]} for q in output["vragen"]]
            return {"soort": "vragen", "changes": [], "rejected": [], "rubric": None, "questions": questions,
                    "toelichting": output.get("toelichting", "")}, dict(meta, attempts=attempts)
        if output["soort"] == "geen":
            return {"soort": "geen", "changes": [], "rejected": [], "rubric": None, "questions": [],
                    "toelichting": output.get("toelichting", "")}, dict(meta, attempts=attempts)
        changes = output["wijzigingen"]
        kept, rejected = learn.check_changes(assignment.get("rubric") or {}, changes, known, deviation_ids, max_changes)
        rubric, refused = learn.apply_changes(assignment.get("rubric") or {}, kept)
        refused_ids = {id(r["change"]) for r in refused}
        kept = [c for c in kept if id(c) not in refused_ids]
        rejected += refused
        errors = schemas.validate(rubric, schemas.RUBRIC)
        if errors:
            rejected += [{"change": c, "reason": "de rubric is daarna niet meer geldig: " + "; ".join(errors[:3])} for c in kept]
            kept, rubric = [], assignment.get("rubric")
        attempts.append({"attempt": attempt, "kept": len(kept), "rejected": [r["reason"] for r in rejected]})
        if not rejected or attempt == 2:
            return {"soort": "wijzigingen", "changes": kept, "rejected": rejected, "rubric": rubric, "questions": [],
                    "toelichting": output.get("toelichting", "")}, dict(meta, attempts=attempts)
        feedback = [f"{r['change'].get('veld')} {r['change'].get('actie')} \"{str(r['change'].get('tekst', ''))[:120]}\": {r['reason']}" for r in rejected]
    raise AssertionError("onbereikbaar")
