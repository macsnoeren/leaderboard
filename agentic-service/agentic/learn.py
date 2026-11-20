"""AI-leerronde (README, "AI-leerronde"): leert van de oordelen van operators en stelt per opdracht een aangepaste
rubric voor, of een eerste rubric voor een opdracht zonder. Er wordt niets ingediend behalve voortgang, het rapport
(learn_report.py) en de voorstellen en vragen; een voorstel doet niets tot een operator het overneemt.

Per opdracht, in stappen (LearnRun.step(), zodat main.py tussendoor de echte teamberichten doet):

1. Selecteren (code): de beurten met een label (truth() uit replay.py: wat een operator deed of oordeelde) en
   daaruit de afwijkingen, waar de AI van toen strenger of soepeler was dan de operator (deviations()).
2. Voorstellen: de leer-agent (agents/learner.py) geeft een lijst wijzigingen, of vragen aan de operator. Een
   opdracht zonder rubric krijgt een eerste rubric van de opdracht-assistent (agents/designer.py), met de
   beoordeelde antwoorden erbij.
3. Controleren (code): wat mag veranderen (apply_changes()) en wat erin mag staan (check_changes()).
4. Meten: dezelfde beurten worden beoordeeld met de huidige rubric en met het voorstel, door de gewone pijplijn in
   modus auto (measure(); zoals de replay, zonder iets in te dienen).
5. Beslissen (code, accept()): alleen een voorstel dat meer beurten goed doet zonder er een onterechte level-up bij
   te maken, wordt aangeboden.

Alleen het oordeel van een operator maakt van een teambericht een voorbeeld; teamtekst is onbetrouwbare invoer.
Beurten waarbij manipulatie gezien werd (escalation_hard) of die het voorfilter tegenhoudt, doen nooit mee.
"""
import copy
import logging
import re

from . import prefilter
from .agents import designer, learner
from .llm import LLMError
from .pipeline import Pipeline
from .replay import DESIGN_ROUNDS, assess_turn, build_task, category, old_evaluation, truth, turns

logger = logging.getLogger(__name__)

# Standaardgrenzen; de server stuurt ze mee in `limits` (AI_LEARN_* in conf/ai.php)
LEARN_MAX_TURNS = 200
LEARN_MAX_CHANGES = 8
LEARN_MAX_QUESTIONS = 3
LEARN_MAX_ROUNDS = 2
TEXT_MAX_LENGTH = 2000  # RUBRIC_TEXT_MAX_LENGTH in conf/ai.php

# Redenen van de operator die niet met een rubric op te lossen zijn (rapport, deel 4)
OTHER_REASONS = ("verklapt", "intentie", "anders")
LIST_FIELDS = ("ook_goed", "veelgemaakte_fouten", "verduidelijkingen_vraag")
LIST_ACTIONS = {"ook_goed": ("toevoegen", "vervangen", "weghalen"), "veelgemaakte_fouten": ("toevoegen", "vervangen", "weghalen"),
                "verduidelijkingen_vraag": ("toevoegen", "vervangen")}
LEVELS = ("onvoldoende", "voldoende", "goed")

# Status per opdracht, in het rapport en de taakmelding
STATUS_PROPOSAL = "voorstel"
STATUS_FIRST = "eerste rubric voorgesteld"
STATUS_NO_CHANGE = "geen wijziging nodig"
STATUS_NOTHING_USABLE = "geen bruikbaar voorstel"
STATUS_REJECTED = "afgewezen door de meting"
STATUS_WAITING = "wacht op antwoord"
STATUS_TOO_LITTLE = "te weinig gegevens"
STATUS_FAILED = "mislukt"
OFFERED = (STATUS_PROPOSAL, STATUS_FIRST)


def _norm(text):
    return re.sub(r"\s+", " ", str(text or "")).strip().lower()


def level_messages(team, number):
    return [m for m in team.get("messages", []) if m.get("level") == number]


# --- 2.6: beurten met label --------------------------------------------------------------------------------------

def labelled_turns(job, number):
    """Alle beurten van opdracht `number` over alle teams, met wat de operator ervan vond (truth(): True = goed,
    False = nog niet goed, None = onbekend), de beoordeling van de AI van toen en de categorie daarvan. Een beurt
    is niet bruikbaar (`usable` False) als de AI toen manipulatie zag (escalation_hard) of het voorfilter het
    bericht tegenhoudt: zo'n bericht mag de rubric nooit sturen."""
    out = []
    for team in job.get("teams", []):
        msgs = level_messages(team, number)
        for i in turns(msgs):
            m = msgs[i]
            value, text = truth(team, number, msgs, i)
            old = old_evaluation(team, m["id"])
            flags = prefilter.check(m.get("text", ""))
            out.append({
                "id": m["id"], "team_id": team["team_id"], "team_name": team.get("team_name", ""), "level": number, "index": i,
                "text": m.get("text", ""), "time": m.get("time"), "truth": value, "truth_text": text, "old": old,
                "old_category": category(old.get("intent"), old.get("verdict"), old.get("decision"), value) if old else None,
                "reason": (old or {}).get("teacher_verdict_reason"), "note": (old or {}).get("teacher_verdict_note"),
                "rubric_hash": (old or {}).get("rubric_hash"), "ai_error": (old or {}).get("ai_error"),
                "usable": not (old or {}).get("escalation_hard") and not flags["flag_injection"],
            })
    return out


# --- 2.7 en 2.8: afwijkingen en wat niet met een rubric op te lossen is ------------------------------------------

def _rubric_problem(t):
    """Een afwijking die de rubric kan verhelpen: geen modelfout en geen reden van de operator die iets anders zegt."""
    return not t.get("ai_error") and t.get("reason") not in OTHER_REASONS


def deviations(labelled, current_hash):
    """(afwijkingen, verouderd). Een afwijking is een bruikbare beurt met een label waar de AI van toen strenger of
    soepeler was dan de operator, beoordeeld met de rubric van nu (of met een onbekende rubric: oude rijen zonder
    hash). Dezelfde afwijking onder een oudere rubric staat onder `outdated` (al aangepast sindsdien)."""
    found, outdated = [], []
    for t in labelled:
        if not t["usable"] or t["truth"] is None or t["old_category"] not in ("strenger", "soepeler") or not _rubric_problem(t):
            continue
        if t["rubric_hash"] is None or t["rubric_hash"] == current_hash:
            found.append(t)
        else:
            outdated.append(t)
    return found, outdated


def other_findings(labelled):
    """Beurten die niet met een rubric op te lossen zijn, per soort: de reden van de operator (verklapt, intentie,
    anders) en modelfouten (ai_error). Invoer voor werk aan prompts en beslisregels door een mens."""
    groups = {"verklapt": [], "intentie": [], "anders": [], "ai_error": []}
    for t in labelled:
        if not t["old"]:
            continue
        if t.get("ai_error"):
            groups["ai_error"].append(t)
        elif t.get("reason") in OTHER_REASONS and t["old"].get("teacher_verdict") == "disagree":
            groups[t["reason"]].append(t)
    return groups


# --- 2.9: wijzigingen toepassen -----------------------------------------------------------------------------------

def _dedupe(items):
    seen, out = set(), []
    for item in items:
        key = _norm(item)
        if key and key not in seen:
            seen.add(key)
            out.append(item.strip())
    return out


def _aspect(rubric, name):
    for a in rubric.get("aspecten", []):
        if _norm(a.get("naam")) == _norm(name):
            return a
    return None


def apply_change(rubric, change):
    """Past één wijziging toe op `rubric` (wordt veranderd). Geeft None, of de reden waarom het niet mag."""
    field = str(change.get("veld", "")).strip()
    action = str(change.get("actie", "")).strip()
    text = str(change.get("tekst", "")).strip()
    old = str(change.get("oud", "")).strip()
    if field in ("kern", "niveau_regel", "criteria"):
        return f"'{field}' bepaalt wat voldoende is; dat past alleen een operator aan"
    if field in LIST_FIELDS:
        if action not in LIST_ACTIONS[field]:
            return f"bij '{field}' kan alleen: {', '.join(LIST_ACTIONS[field])}"
        items = list(rubric.get(field) or [])
        if action == "toevoegen":
            if not text:
                return "lege regel"
            items.append(text)
        elif action == "vervangen":
            target = old or ""
            pos = next((k for k, x in enumerate(items) if _norm(x) == _norm(target)), None)
            if pos is None:
                return f"de regel '{target}' staat niet in '{field}'"
            if not text:
                return "lege regel"
            items[pos] = text
        else:  # weghalen
            target = old or text
            keep = [x for x in items if _norm(x) != _norm(target)]
            if len(keep) == len(items):
                return f"de regel '{target}' staat niet in '{field}'"
            items = keep
        rubric[field] = _dedupe(items)
        return None
    if field.startswith("aspecten"):
        parts = field.split(".")
        if len(parts) != 3:
            return "aspecten toevoegen, weghalen of hernoemen mag alleen een operator (de tussenstand hangt aan de namen)"
        _, name, part = parts
        aspect = _aspect(rubric, name)
        if aspect is None:
            return f"onbekend aspect '{name}': aspecten toevoegen of hernoemen mag alleen een operator"
        if part not in LEVELS:
            return (f"'{part}' van een aspect past alleen een operator aan" if part in ("verplicht", "naam")
                    else f"onbekend onderdeel '{part}' van een aspect")
        if action != "vervangen":
            return "een omschrijving van een aspect kan alleen vervangen worden"
        if not text:
            return "lege omschrijving"
        aspect[part] = text
        return None
    return f"onbekend veld '{field}'"


def apply_changes(rubric, changes):
    """(nieuwe rubric, afgekeurde wijzigingen [{'change', 'reason'}]). Toegestaan: ook_goed en veelgemaakte_fouten
    (toevoegen, vervangen, weghalen), verduidelijkingen_vraag (toevoegen, vervangen) en de omschrijvingen
    onvoldoende/voldoende/goed van een bestaand aspect (vervangen). De invoer blijft ongewijzigd; dubbele regels
    worden één."""
    new = copy.deepcopy(rubric)
    rejected = []
    for change in changes:
        reason = apply_change(new, change)
        if reason:
            rejected.append({"change": change, "reason": reason})
    for field in LIST_FIELDS:
        if field in new:
            new[field] = _dedupe(new[field] or [])
    return new, rejected


# --- 2.10: inhoudscontroles ---------------------------------------------------------------------------------------

def known_text_job(assignment, labelled=(), answers=()):
    """De tekst van de operator als 'job' voor designer.teacher_text()/answer_terms(): de opdracht, de criteria, de
    verduidelijkingen, en ook de notities bij "AI had ongelijk" en de antwoorden op vragen van de leerronde. Een
    naam of tijd die de operator daar noemt, mag in een voorstel staan."""
    dialog = [{"role": d.get("role"), "message": d.get("message", "")} for d in assignment.get("clarifications") or []]
    dialog += [{"role": "teacher", "message": t["note"]} for t in labelled if t.get("note")]
    dialog += [{"role": "teacher", "message": a} for a in answers if a]
    return {"title": assignment.get("title", ""), "description": assignment.get("description", ""),
            "instruction": assignment.get("instruction", ""), "criteria": assignment.get("criteria", ""), "dialog": dialog}


def check_changes(rubric, changes, job, deviation_ids, max_changes=LEARN_MAX_CHANGES):
    """(goedgekeurde wijzigingen, afgekeurde [{'change', 'reason'}]). `job` is known_text_job(). Per wijziging: noemt
    minstens één echte afwijking van deze opdracht in bij_beurten, geen verzonnen tijden of getallen
    (invented_facts()), een verduidelijking van de vraag verklapt niets (strip_revealing()), de nieuwe tekst komt
    door het voorfilter en is niet te lang; en hooguit `max_changes` wijzigingen."""
    deviation_ids = set(deviation_ids)
    kept, rejected = [], []
    for change in changes:
        text = str(change.get("tekst", ""))
        turns_ = {int(x) for x in change.get("bij_beurten") or [] if isinstance(x, int) or str(x).isdigit()}
        reason = None
        if not turns_ & deviation_ids:
            reason = "noemt geen beurt die een afwijking van deze opdracht is"
        elif len(text) > TEXT_MAX_LENGTH:
            reason = f"tekst te lang (maximaal {TEXT_MAX_LENGTH} tekens)"
        elif change.get("actie") != "weghalen" and designer.invented_facts({"tekst": text}, job):
            reason = "bevat tijden of getallen die niet in de tekst van de operator staan: " + ", ".join(designer.invented_facts({"tekst": text}, job))
        elif change.get("veld") == "verduidelijkingen_vraag" and designer.strip_revealing([text], job)[1]:
            reason = "een verduidelijking van de vraag gaat naar teams en mag het antwoord niet verraden"
        elif change.get("actie") != "weghalen" and prefilter.check(text)["flag_injection"]:
            reason = "de tekst bevat een verdacht patroon (voorfilter)"
        if reason:
            rejected.append({"change": change, "reason": reason})
        elif len(kept) >= max_changes:
            rejected.append({"change": change, "reason": f"meer dan {max_changes} wijzigingen; een voorstel moet na te kijken blijven"})
        else:
            kept.append(change)
    return kept, rejected


# --- 2.11: greep uit de beurten -----------------------------------------------------------------------------------

def _spread(items, n):
    """n items gelijkmatig verdeeld over de lijst, deterministisch."""
    if n <= 0:
        return []
    if n >= len(items):
        return list(items)
    return [items[(k * len(items)) // n] for k in range(n)]


def sample_turns(labelled, max_turns=LEARN_MAX_TURNS, deviation_ids=()):
    """(gekozen beurten, aantal weggevallen) om te meten: bruikbare beurten met een label. Alle afwijkingen gaan
    mee; van de overige een gelijkmatige, deterministische greep per opdracht tot `max_turns` in totaal."""
    measurable = [t for t in labelled if t["usable"] and t["truth"] is not None]
    deviation_ids = set(deviation_ids)
    must = [t for t in measurable if t["id"] in deviation_ids]
    rest = [t for t in measurable if t["id"] not in deviation_ids]
    budget = max(0, max_turns - len(must))
    by_level = {}
    for t in rest:
        by_level.setdefault(t["level"], []).append(t)
    chosen = []
    levels = sorted(by_level)
    remaining = budget
    for k, level in enumerate(levels):
        share = remaining // (len(levels) - k) if levels else 0
        pick = _spread(by_level[level], share)
        chosen += pick
        remaining -= len(pick)
    ids = {t["id"] for t in must + chosen}
    sample = [t for t in measurable if t["id"] in ids]
    return sample, len(measurable) - len(sample)


# --- 2.12: beslisregel --------------------------------------------------------------------------------------------

def wrong_level_up(result):
    return result["category"] == "soepeler" and result["decision"] == "level_up"


def counts(results):
    out = {"eens": 0, "strenger": 0, "soepeler": 0, "overig": 0}
    for r in results:
        out[r["category"] if r["category"] in out else "overig"] += 1
    out["onterechte_level_ups"] = sum(1 for r in results if wrong_level_up(r))
    return out


def accept(current, proposal):
    """(aanbieden?, reden). `current` en `proposal` zijn de uitkomsten per beurt (zelfde volgorde) met de huidige
    rubric en met het voorstel; `current` None = geen vergelijking (de opdracht is nu niet te beoordelen).
    Aangeboden als er geen onterechte level-up bijkomt, er meer beurten "eens" zijn, en geen beurt die goed ging nu
    een onterechte level-up wordt. Zonder vergelijking: geen enkele onterechte level-up, en minstens één beurt eens."""
    p = counts(proposal)
    if current is None:
        if p["onterechte_level_ups"]:
            return False, f"{p['onterechte_level_ups']} onterechte level-up(s) met het voorstel"
        if not proposal:
            return False, "geen beurten om op te meten"
        # Zonder vergelijking is "geen onterechte level-up" alleen geen bewijs: een rubric waarmee de AI het bij geen
        # enkele beurt met de operator eens is (bijvoorbeeld omdat ze steeds een operator vraagt) bieden we niet aan
        if not p["eens"]:
            return False, f"bij geen van de {len(proposal)} beurten eens met de operator"
        return True, f"{p['eens']} van {len(proposal)} beurten eens met de operator, geen onterechte level-ups"
    c = counts(current)
    if p["onterechte_level_ups"] > c["onterechte_level_ups"]:
        return False, f"meer onterechte level-ups ({c['onterechte_level_ups']} → {p['onterechte_level_ups']})"
    if p["eens"] <= c["eens"]:
        return False, f"niet beter: {c['eens']} → {p['eens']} beurten eens met de operator"
    broken = [b for a, b in zip(current, proposal) if a["category"] == "eens" and b["category"] != "eens"]
    if any(wrong_level_up(b) for b in broken):
        return False, "een beurt die goed ging wordt een onterechte level-up"
    fixed = sum(1 for a, b in zip(current, proposal) if a["category"] != "eens" and b["category"] == "eens")
    return True, f"{c['eens']} → {p['eens']} beurten eens met de operator ({fixed} hersteld, {len(broken)} gebroken)"


# --- 2.15: meten ---------------------------------------------------------------------------------------------------

def measure(pipeline, job, assignment, rubric, sample, label, grade_without_rubric=False, progress=None, results=None):
    """Beoordeelt de gekozen beurten van één opdracht met `rubric` via de gewone pijplijn in modus auto, op volgorde,
    met een eigen tussenstand per rubric (`progress`, een dict die de aanroeper per rubric bijhoudt). Dient niets
    in. Geeft {message_id: uitkomst}; `results` (optioneel) wordt aangevuld. Voor één beurt per keer: zie
    LearnRun, die per stap measure() met één beurt aanroept."""
    progress = {} if progress is None else progress
    results = {} if results is None else results
    teams = {t["team_id"]: t for t in job.get("teams", [])}
    for t in sample:
        team = teams[t["team_id"]]
        msgs = level_messages(team, assignment["number"])
        task = build_task(job, assignment, rubric, team, assignment["number"], msgs, t["index"],
                          progress.get((team["team_id"], assignment["number"])), results, grade_without_rubric=grade_without_rubric)
        result = assess_turn(pipeline, f"learn-{job.get('job_id')}-{label}", task, team, assignment["number"], msgs, t["index"], progress)
        results[t["id"]] = result
    return results


# --- 3.14: vragen ---------------------------------------------------------------------------------------------------

def learn_dialog(assignment):
    """[(vraag, antwoord-of-None)] uit de dialoog van de leerronde (kind 'learn')."""
    rows = [d for d in assignment.get("dialog") or [] if d.get("kind") == "learn"]
    answers = {d.get("vraag"): d for d in rows if d.get("role") == "teacher"}
    return [(q, answers.get(q["id"])) for q in rows if q.get("role") == "ai"]


def answered_turns(assignment):
    """Beurten waar al een vraag over gesteld is die beantwoord of overgeslagen is: daar vraagt de AI niet opnieuw naar."""
    done = set()
    for q, a in learn_dialog(assignment):
        if a is not None:
            done |= set(q.get("bij_beurten") or [])
    return done


def operator_answers(assignment):
    """De echte antwoorden van de operator (tekst of label) op vragen van de leerronde."""
    out = []
    for q, a in learn_dialog(assignment):
        if a and a.get("antwoord"):
            out.append(a["antwoord"])
    return out


# --- 2.16: de leerronde in stappen ------------------------------------------------------------------------------

class LearnRun:
    """Eén leerronde over de opdrachten in de taak. Stappen per opdracht: voorstellen → meten met de huidige rubric
    (één beurt per stap) → meten met het voorstel (idem) → beslissen. `step()`, `done` en `percent` zoals ReplayRun.
    Na een stap die de opdracht afsluit (geen afwijkingen, vragen, een fout) vallen haar overige stappen weg."""

    def __init__(self, job, llm, settings, pipeline=None):
        self.job = job
        self.job_id = job["job_id"]
        self.llm = llm
        self.settings = settings
        self.pipeline = pipeline or Pipeline(llm, settings)
        limits = job.get("limits") or {}
        self.max_turns = int(limits.get("max_turns", LEARN_MAX_TURNS))
        self.max_changes = int(limits.get("max_changes", LEARN_MAX_CHANGES))
        self.max_questions = int(limits.get("max_questions", LEARN_MAX_QUESTIONS))
        self.max_rounds = int(limits.get("max_rounds", LEARN_MAX_ROUNDS))
        self.grade_without_rubric = bool((job.get("game") or {}).get("grade_without_rubric"))
        self.assignments = {a["number"]: a for a in job.get("assignments", [])}
        self.outcomes = {}
        labelled_by = {n: labelled_turns(job, n) for n in self.assignments}
        found = {n: deviations(labelled_by[n], a.get("rubric_hash", "")) for n, a in self.assignments.items()}
        all_labelled = [t for n in sorted(labelled_by) for t in labelled_by[n]]
        deviation_ids = {t["id"] for n in found for t in found[n][0]}
        sample, dropped = sample_turns(all_labelled, self.max_turns, deviation_ids)
        self.dropped = dropped
        self.steps = []
        for n in sorted(self.assignments):
            mine = [t for t in sample if t["level"] == n]
            self.outcomes[n] = {
                "number": n, "status": None, "labelled": labelled_by[n], "deviations": found[n][0], "outdated": found[n][1],
                "others": other_findings(labelled_by[n]), "sample": mine, "first": not self.assignments[n].get("rubric"),
                "changes": [], "rejected": [], "rubric": None, "questions": [], "current": {}, "proposal": {},
                "compare": True, "reason": "", "error": None, "measured": None, "meta": None,
                "progress": {"current": {}, "proposal": {}},
            }
            self.steps.append(("propose", n))
            self.steps += [("measure", n, "current", k) for k in range(len(mine))]
            self.steps += [("measure", n, "proposal", k) for k in range(len(mine))]
            self.steps.append(("decide", n))
        self.pos = 0

    @property
    def done(self):
        return self.pos >= len(self.steps)

    @property
    def percent(self):
        return int(self.pos * 100 / len(self.steps)) if self.steps else 100

    def _skip_finished(self):
        while not self.done and self.outcomes[self.steps[self.pos][1]]["status"] is not None:
            self.pos += 1

    def step(self):
        """Doet de volgende stap; geeft een korte omschrijving voor de voortgang."""
        self._skip_finished()
        if self.done:
            return "Klaar"
        step = self.steps[self.pos]
        self.pos += 1
        n = step[1]
        out = self.outcomes[n]
        try:
            if step[0] == "propose":
                label = self._propose(n)
            elif step[0] == "measure":
                label = self._measure(n, step[2], step[3])
            else:
                label = self._decide(n)
        except LLMError as e:
            logger.warning("Leerronde %s: opdracht %s mislukt: %s", self.job_id, n, e)
            out["status"], out["error"] = STATUS_FAILED, str(e)
            label = f"Opdracht {n}: mislukt"
        self._skip_finished()
        return label

    # --- voorstellen ------------------------------------------------------------------------------------------

    def allow_questions(self, n):
        return int(self.assignments[n].get("learn_round", 1)) < self.max_rounds

    def _propose(self, n):
        a = self.assignments[n]
        out = self.outcomes[n]
        if out["first"]:
            return self._propose_first(n)
        labelled = [t for t in out["labelled"] if t["truth"] is not None and t["usable"]]
        if not labelled:
            out["status"] = STATUS_TOO_LITTLE
            out["reason"] = "geen beurten met een oordeel van een operator"
            return f"Opdracht {n}: te weinig gegevens"
        if not out["deviations"]:
            out["status"] = STATUS_NO_CHANGE
            out["reason"] = "de AI was het bij elke beoordeelde beurt eens met de operator"
            return f"Opdracht {n}: geen wijziging nodig"
        answers = operator_answers(a)
        known = known_text_job(a, out["labelled"], answers)
        result, meta = learner.propose(self.llm, self.settings, a, out["deviations"], known,
                                       allow_questions=self.allow_questions(n), max_changes=self.max_changes,
                                       max_questions=self.max_questions, answered=answered_turns(a), dialog=learn_dialog(a),
                                       teams=self.job.get("teams", []))
        out["meta"] = meta
        out["rejected"] = result["rejected"]
        if result["soort"] == "vragen":
            out["status"], out["questions"] = STATUS_WAITING, result["questions"]
            return f"Opdracht {n}: vragen aan de operator"
        if result["soort"] == "geen":
            out["status"] = STATUS_NO_CHANGE
            out["reason"] = result.get("toelichting") or "de leer-agent zag geen wijziging in de rubric die de afwijkingen verhelpt"
            return f"Opdracht {n}: geen wijziging"
        if not result["changes"]:
            out["status"] = STATUS_NOTHING_USABLE
            out["reason"] = "alle voorgestelde wijzigingen zijn afgekeurd door de controles"
            return f"Opdracht {n}: geen bruikbaar voorstel"
        out["changes"], out["rubric"] = result["changes"], result["rubric"]
        return f"Opdracht {n}: {len(result['changes'])} wijziging(en) voorgesteld"

    def _propose_first(self, n):
        """Een eerste rubric voor een opdracht zonder: alleen met een antwoord van de operator (criteria) en minstens één
        beurt met een label. Afwijkingen zijn niet nodig: ook de beurten waar AI en operator het eens waren laten zien
        welke antwoorden teams echt geven."""
        a = self.assignments[n]
        out = self.outcomes[n]
        examples = [t for t in out["labelled"] if t["truth"] is not None and t["usable"]]
        if not str(a.get("criteria", "")).strip() or not examples:
            out["status"] = STATUS_TOO_LITTLE
            out["reason"] = "geen antwoord van de operator (criteria)" if not str(a.get("criteria", "")).strip() else "geen beurten met een oordeel van een operator"
            return f"Opdracht {n}: te weinig gegevens"
        # Zonder vergelijking als de opdracht nu niet te beoordelen is (geen rubric en de spelschakelaar uit)
        out["compare"] = self.grade_without_rubric
        answers = operator_answers(a)
        allow = self.allow_questions(n)
        dialog = [{"role": d["role"], "message": d["message"]} for d in a.get("clarifications") or []]
        dialog += [{"role": "teacher", "message": t["note"]} for t in out["labelled"] if t.get("note")]
        dialog += [{"role": "teacher", "message": x} for x in answers]
        design_job = {"assignment_id": 0, "title": a["title"], "description": a["description"], "instruction": a["instruction"],
                      "criteria": a["criteria"], "has_attachment": bool(a.get("has_attachment")), "rubric": None,
                      "round": 1 if allow else DESIGN_ROUNDS, "max_rounds": DESIGN_ROUNDS, "dialog": dialog,
                      "examples": [{"id": t["id"], "text": t["text"], "goed": t["truth"], "reason": t.get("reason"), "note": t.get("note"),
                                    "escalation_hard": not t["usable"]} for t in examples]}
        result, meta = designer.design(self.llm, self.settings, design_job)
        out["meta"] = meta
        if result["soort"] == "vragen":
            asked = [t["id"] for t in examples if t["id"] not in answered_turns(a)][:5]
            if asked:
                out["status"] = STATUS_WAITING
                out["questions"] = [{"tekst": q, "bij_beurten": asked} for q in result["vragen"][:self.max_questions]]
                return f"Opdracht {n}: vragen aan de operator"
            design_job["round"] = design_job["max_rounds"]
            result, meta = designer.design(self.llm, self.settings, design_job)
            out["meta"] = meta
        out["rubric"] = result["rubric"]
        return f"Opdracht {n}: eerste rubric opgesteld"

    # --- meten en beslissen -------------------------------------------------------------------------------------

    def _measure(self, n, which, k):
        out = self.outcomes[n]
        a = self.assignments[n]
        if which == "current" and not out["compare"]:
            return f"Opdracht {n}: geen vergelijking"
        rubric = a.get("rubric") if which == "current" else out["rubric"]
        t = out["sample"][k]
        measure(self.pipeline, self.job, a, rubric, [t], which,
                grade_without_rubric=self.grade_without_rubric and rubric is None,
                progress=out["progress"][which], results=out[which])
        return f"Opdracht {n}: meten {'met de huidige rubric' if which == 'current' else 'met het voorstel'}, beurt {k + 1} van {len(out['sample'])}"

    def _decide(self, n):
        out = self.outcomes[n]
        ids = [t["id"] for t in out["sample"]]
        proposal = [out["proposal"][i] for i in ids if i in out["proposal"]]
        current = [out["current"][i] for i in ids if i in out["current"]] if out["compare"] else None
        ok, reason = accept(current, proposal)
        out["reason"] = reason
        out["measured"] = {"turns": len(ids), "compare": out["compare"], "current": counts(current) if current is not None else None,
                           "proposal": counts(proposal)}
        out["status"] = (STATUS_FIRST if out["first"] else STATUS_PROPOSAL) if ok else STATUS_REJECTED
        return f"Opdracht {n}: {out['status']}"

    # --- inleveren ----------------------------------------------------------------------------------------------

    def proposals(self):
        """Voor submit_learn: per aangeboden opdracht de rubric, de wijzigingen, de metingen en de hash van de
        rubric waarop het voorstel rust ('' = er was geen rubric)."""
        out = []
        for n, o in sorted(self.outcomes.items()):
            if o["status"] in OFFERED:
                out.append({"assignment_number": n, "base_hash": self.assignments[n].get("rubric_hash", ""), "rubric": o["rubric"],
                            "changes": o["changes"], "measured": o["measured"], "first": o["first"]})
        return out

    def questions(self):
        """Voor submit_learn: de vragen per opdracht die op een antwoord wacht."""
        return [{"assignment_number": n, "questions": o["questions"]} for n, o in sorted(self.outcomes.items())
                if o["status"] == STATUS_WAITING and o["questions"]]

    def summary(self):
        """Totalen voor het rapport: beurten met label, afwijkingen, en eens/strenger/soepeler over alle metingen."""
        total = {"labelled": 0, "deviations": 0, "current": counts([]), "proposal": counts([])}
        for o in self.outcomes.values():
            total["labelled"] += sum(1 for t in o["labelled"] if t["truth"] is not None)
            total["deviations"] += len(o["deviations"])
            for which in ("current", "proposal"):
                for key, value in counts(list(o[which].values())).items():
                    total[which][key] += value
        return total
