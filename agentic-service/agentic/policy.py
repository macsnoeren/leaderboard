"""Beslisregels (README, "Beslisregels"): pure functies, geen LLM. De server (allowedDecision() in conf/ai.php)
controleert de uitkomst opnieuw en stelt alleen omlaag bij.

ctx (uit de taak + voorfilter): mode, rubric_status, auto_allowed, escalation_open, flag_injection,
grade_without_rubric, has_criteria, autonomous, recent_attempts, max_attempts, recent_questions, max_questions.

Beslissingen: suggest | reply | level_up | escalate (en voor een vraag ook 'reassess': de validator
vond het geen vraag, beoordeel het bericht alsnog als antwoord). Elke functie geeft een Decision terug:
decision, reason, reply_text (None = de tekst van de beoordelaar/hulp-agent, anders DEZE tekst naar het
team) en needs_review (de AI ging door waar ze normaal een operator had gevraagd: markering in het logboek).
"""
from collections import namedtuple

PASS = ("voldoende", "goed")

Decision = namedtuple("Decision", "decision reason reply_text needs_review", defaults=(None, False))

# Vaste teksten voor de modus "AI beslist zelf" (spelschakelaar `autonomous`). Ze komen NIET van het model:
# bij manipulatie is het model mogelijk zelf bespeeld, en bij feedback die de validator als verklappend
# markeert mag die feedback nooit naar het team. Neutraal, in de jullie-vorm, zonder iets van de oplossing.
MANIPULATION_TEXT = ("Dit bericht lijkt bedoeld om de beoordeling te beïnvloeden in plaats van de opdracht te "
                     "beantwoorden. Dat is niet de bedoeling en telt niet mee. Stuur jullie eigen antwoord op de opdracht.")
PASS_TEXT = "Uitstekend! Jullie antwoord is goedgekeurd."
FAIL_TEXT = "Dit is nog niet voldoende. Kijk nog eens goed naar wat de opdracht vraagt en probeer het opnieuw."
LIMIT_TEXT = ("Jullie hebben de afgelopen minuten al veel antwoorden gestuurd. Neem even de tijd om het samen te "
              "bespreken en stuur daarna één volledig antwoord.")
QUESTION_TEXT = ("Daar kunnen we geen antwoord op geven zonder iets van de oplossing weg te geven. Lees de opdracht "
                 "nog eens goed door: wat jullie nodig hebben, staat erin.")
ERROR_TEXT = ("Er ging iets mis bij het beoordelen van jullie bericht; dat lag niet aan jullie antwoord. "
              "Stuur het over een paar minuten nog eens.")


def gradeable(ctx):
    """Heeft de AI een maatstaf om zelf te beoordelen? Normaal een GOEDGEKEURDE rubric. Maar staat de
    spelschakelaar grade_without_rubric aan en heeft de opdracht een ingevulde criteria (het modelantwoord),
    dan telt die criteria ook. Zelfde regel als aiGradeable() in conf/ai.php, die de server opnieuw toepast."""
    if ctx.get("rubric_status") == "approved":
        return True
    return bool(ctx.get("grade_without_rubric")) and bool(ctx.get("has_criteria"))


def effective_mode(ctx):
    """reply en auto alleen met een maatstaf (rubric, of criteria met de schakelaar aan);
    auto + 'altijd door een mens' = reply."""
    mode = ctx.get("mode", "suggest")
    if mode in ("reply", "auto") and not gradeable(ctx):
        return "suggest"
    if mode == "auto" and not ctx.get("auto_allowed", True):
        return "reply"
    return mode


def autonomous(ctx):
    """Spelschakelaar "AI beslist zelf" (games.ai_escalation_nonblocking, in de taak `autonomous`): in reply en
    auto vraagt de AI NOOIT een operator. Twijfel wordt geen escalatie maar een beslissing met needs_review;
    manipulatie krijgt een vaste afwijzing naar het team. In suggest verandert er niets: daar beslist de
    operator toch al over alles."""
    return bool(ctx.get("autonomous")) and effective_mode(ctx) in ("reply", "auto")


def _hard_flags(ctx, result=None):
    reasons = []
    if ctx.get("flag_injection"):
        reasons.append("voorfilter: mogelijke manipulatie in het teambericht")
    if result and result.get("manipulatie_gedetecteerd"):
        reasons.append("validator: manipulatie gedetecteerd")
    return reasons


def _with_reasons(doubts, r):
    """Twijfels plus de redenen van de validator (die alleen tellen als er echt iets mis is)."""
    extra = [x for x in (r.get("redenen") or []) if isinstance(x, str) and x.strip()]
    return "; ".join(doubts + extra)


def decide_error(ctx, error):
    """Een model of de agent zelf faalde. Normaal een escalatie: nooit een automatische actie op een halve
    uitkomst. Met "AI beslist zelf" zou het team dan niets horen en eindeloos wachten (het bericht is
    beoordeeld, dus de AI kijkt er niet nog eens naar): dan een vaste melding dat het misging en dat ze het
    bericht opnieuw moeten sturen, met needs_review zodat de operator de fout in het logboek ziet."""
    reason = f"AI-fout: {error}"
    if autonomous(ctx):
        return Decision("reply", reason + "; het team is gevraagd het bericht opnieuw te sturen", ERROR_TEXT, True)
    return Decision("escalate", reason)


def _manipulation(hard):
    """AI beslist zelf + manipulatie: geen oordeel, geen level, wel een vaste afwijzing naar het team. Het
    oordeel van de beoordelaar telt hier niet: een bespeeld model kan "goed" zeggen."""
    return Decision("reply", "Manipulatie afgewezen, de AI handelt het zelf af: " + "; ".join(hard), MANIPULATION_TEXT, True)


def decide_answer(ctx, r):
    """r: verdict (beoordelaar), validator_verdict, akkoord, mens_nodig, manipulatie_gedetecteerd,
    feedback_verklapt, citations_ok, consistent, unanimous. → Decision"""
    verdict = r.get("verdict")
    hard = _hard_flags(ctx, r)
    if hard:
        if autonomous(ctx):
            return _manipulation(hard)
        # Nooit automatisch: altijd naar de docent, in elke modus
        return Decision("escalate", "; ".join(hard))

    doubts = []
    if r.get("validator_verdict") != verdict:
        doubts.append(f"beoordelaar: {verdict}, validator: {r.get('validator_verdict')}")
    if not r.get("akkoord"):
        doubts.append("validator niet akkoord")
    if r.get("mens_nodig"):
        doubts.append("validator: mens nodig")
    if r.get("feedback_verklapt"):
        doubts.append("feedback verklapt (een deel van) het antwoord")
    if not r.get("citations_ok"):
        doubts.append("citaat niet gevonden in het teambericht")
    if not r.get("consistent", True):
        doubts.append("oordeel klopt niet met de aspecten")
    if not r.get("unanimous", True):
        doubts.append("beoordelaars zijn het oneens")
    if not gradeable(ctx):
        doubts.append("geen goedgekeurde rubric")
    over_limit = ctx.get("recent_attempts", 0) >= ctx.get("max_attempts", 5)
    if over_limit:
        doubts.append(f"pogingslimiet bereikt ({ctx.get('recent_attempts')} antwoorden in 10 minuten)")
    advice = " (level-up-advies)" if verdict in PASS else ""
    mode = effective_mode(ctx)
    if mode == "suggest":
        return Decision("suggest", f"Oordeel {verdict}{advice}" + (": " + _with_reasons(doubts, r) if doubts else ""))
    if autonomous(ctx):
        return _autonomous_answer(r, verdict, doubts, over_limit, mode)
    if ctx.get("escalation_open"):
        return Decision("suggest", "Er staat al een escalatie open; de AI stuurt niets naar het team")
    if doubts:
        return Decision("escalate", _with_reasons(doubts, r))
    if verdict in PASS:
        return Decision("level_up" if mode == "auto" else "reply", f"Oordeel {verdict}: beoordelaar en validator eens")
    return Decision("reply", "Oordeel onvoldoende: beoordelaar en validator eens")


def _autonomous_answer(r, verdict, doubts, over_limit, mode):
    """AI beslist zelf: het oordeel van de beoordelaar (de meerderheid) is beslissend. Voldoende of goed is in
    auto een level-up en in reply feedback met level-up-advies; onvoldoende is feedback. Twijfel houdt dat
    niet tegen, maar gaat als reden en needs_review mee naar het logboek, zodat de operator het later nakijkt.
    Twee uitzonderingen op de tekst (niet op de beslissing): feedback die de validator als verklappend ziet
    gaat NOOIT naar het team (vaste tekst in de plaats), en boven de pogingslimiet krijgt een onvoldoende
    antwoord de vraag om het rustiger aan te doen in plaats van weer een hint."""
    passed = verdict in PASS
    decision = "level_up" if passed and mode == "auto" else "reply"
    text = None
    if r.get("feedback_verklapt"):
        text = PASS_TEXT if passed else FAIL_TEXT
    elif over_limit and not passed:
        text = LIMIT_TEXT
    if not doubts:
        return Decision(decision, f"Oordeel {verdict}: beoordelaar en validator eens")
    what = "Level-up" if decision == "level_up" else "Reactie"
    return Decision(decision, f"{what} ondanks twijfel, de AI beslist zelf: " + _with_reasons(doubts, r), text, True)


def decide_question(ctx, r):
    """r: kan_beantwoorden (hulp-agent), was_vraag, verklapt_antwoord, misleidend, mens_nodig (validator).
    → Decision. Een vraag levert nooit een oordeel of level-up."""
    hard = _hard_flags(ctx)
    if hard:
        if autonomous(ctx):
            return _manipulation(hard)
        return Decision("escalate", "; ".join(hard))
    if r.get("was_vraag") is False:
        return Decision("reassess", "validator: dit was geen vraag maar (een deel van) een antwoord")

    doubts = []
    if not r.get("kan_beantwoorden"):
        doubts.append("hulp-agent kan de vraag niet beantwoorden zonder iets te verklappen")
    if r.get("verklapt_antwoord"):
        doubts.append("reactie verklapt (een deel van) het antwoord")
    if r.get("misleidend"):
        doubts.append("reactie is misleidend")
    if r.get("mens_nodig"):
        doubts.append("validator: mens nodig")
    if not gradeable(ctx):
        doubts.append("geen goedgekeurde rubric")
    over_limit = ctx.get("recent_questions", 0) >= ctx.get("max_questions", 5)
    if over_limit:
        doubts.append(f"vragenlimiet bereikt ({ctx.get('recent_questions')} vragen in 10 minuten)")
    mode = effective_mode(ctx)
    if mode == "suggest":
        return Decision("suggest", "Vraag van het team" + (": " + _with_reasons(doubts, r) if doubts else ""))
    if autonomous(ctx):
        if doubts:
            # De reactie van de hulp-agent is dan niet te vertrouwen (verklapt, misleidend, of hij kon het niet):
            # een vaste, neutrale tekst in de plaats; de operator ziet in het logboek wat er was
            return Decision("reply", "Reactie ondanks twijfel, de AI beslist zelf: " + _with_reasons(doubts, r), QUESTION_TEXT, True)
        return Decision("reply", "Verduidelijkende vraag: hulp-agent en validator akkoord")
    if ctx.get("escalation_open"):
        return Decision("suggest", "Er staat al een escalatie open; de AI stuurt niets naar het team")
    if doubts:
        return Decision("escalate", _with_reasons(doubts, r))
    return Decision("reply", "Verduidelijkende vraag: hulp-agent en validator akkoord")
