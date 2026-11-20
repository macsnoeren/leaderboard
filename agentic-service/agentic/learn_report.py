"""HTML-rapport van een AI-leerronde (learn.py): één bestand zonder externe bronnen, zoals het replay-rapport
(replay_report.py). Vijf delen: samenvatting, aanpassingen per opdracht, de rubrics naast elkaar met de meting per
beurt, wat niet met een rubric op te lossen is, en de verantwoording. Alle tekst uit het spel wordt ge-escaped;
teamnamen staan erin (het rapport is voor operators), nooit in een prompt."""
from datetime import datetime
from html import escape

from . import learn
from .replay_report import CSS, DECISIONS, _category, _rubric_table, _verdict

STATUS_CLASS = {learn.STATUS_PROPOSAL: "c-eens", learn.STATUS_FIRST: "c-eens", learn.STATUS_NO_CHANGE: "c-geen",
                learn.STATUS_NOTHING_USABLE: "c-operator", learn.STATUS_REJECTED: "c-operator", learn.STATUS_WAITING: "c-operator",
                learn.STATUS_TOO_LITTLE: "c-geen", learn.STATUS_FAILED: "c-strenger"}
GROUPS = {"verklapt": "De reactie gaf te veel weg", "intentie": "Vraag als antwoord gezien, of omgekeerd",
          "anders": "Iets anders (zie de notitie)", "ai_error": "Modelfouten (de AI zelf ging stuk)",
          "both_wrong": "Met beide rubrics fout"}
EXTRA_CSS = """
.diff-old { text-decoration: line-through; color: var(--muted); }
.diff-new { background: var(--ok-soft); color: var(--ok); border-radius: 4px; padding: 0 4px; }
.cols { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; } .cols > div { min-width: 0; }
@media (max-width: 720px) { .cols { grid-template-columns: 1fr; } }
.quote { background: var(--team); border-radius: 8px; padding: 6px 10px; margin: 4px 0; white-space: pre-wrap; overflow-wrap: anywhere; }
"""


def _status(status):
    return f'<span class="badge {STATUS_CLASS.get(status, "")}">{escape(status or "")}</span>'


def _count_row(name, c):
    if c is None:
        return f"<tr><td>{escape(name)}</td><td colspan=\"4\" class=\"muted\">geen vergelijking (de opdracht was niet te beoordelen)</td></tr>"
    return (f"<tr><td>{escape(name)}</td><td class=\"num\">{c['eens']}</td><td class=\"num\">{c['strenger']}</td>"
            f"<td class=\"num\">{c['soepeler']}</td><td class=\"num\">{c['onterechte_level_ups']}</td></tr>")


def _counts_table(rows):
    body = "".join(_count_row(name, c) for name, c in rows)
    return ('<table><thead><tr><th></th><th class="num">Eens</th><th class="num">Strenger</th><th class="num">Soepeler</th>'
            f'<th class="num">Onterechte level-ups</th></tr></thead><tbody>{body}</tbody></table>')


def _turn(run, t, extra=""):
    """Een beurt: teamnaam (alleen hier, niet in een prompt), het bericht, wat de AI toen deed en wat de operator deed."""
    old = t.get("old") or {}
    who = f"{escape(t.get('team_name', ''))}, beurt {t['id']}"
    ai = (f"AI toen: {escape(old.get('intent') or '')} {_verdict(old.get('verdict'))} → {escape(DECISIONS.get(old.get('decision'), old.get('decision') or ''))}"
          if old else "Geen beoordeling van de AI toen")
    op = escape(t.get("truth_text") or "")
    if t.get("reason"):
        op += f" · reden: {escape(t['reason'])}"
    if t.get("note"):
        op += f" · “{escape(t['note'])}”"
    return (f'<div class="card small" id="b{t["id"]}"><div class="meta">{who}</div><div class="quote">{escape(t.get("text", ""))}</div>'
            f'<div>{ai}</div><div class="muted">Operator: {op or "-"}</div>{extra}</div>')


def _change_text(rubric, change):
    """Oud → nieuw voor één wijziging."""
    field, action = change.get("veld", ""), change.get("actie", "")
    new = escape(str(change.get("tekst", "")))
    old = ""
    if field.startswith("aspecten.") and field.count(".") == 2:
        _, name, part = field.split(".")
        aspect = learn._aspect(rubric or {}, name)
        old = escape(str((aspect or {}).get(part, "")))
    elif change.get("oud"):
        old = escape(str(change["oud"]))
    if action == "weghalen":
        return f'<span class="diff-old">{old or new}</span>'
    return (f'<span class="diff-old">{old}</span> → ' if old else "") + f'<span class="diff-new">{new}</span>'


def _changes(run, n, o):
    a = run.assignments[n]
    parts = []
    turns = {t["id"]: t for t in o["labelled"]}
    for c in o["changes"]:
        based = "".join(_turn(run, turns[i]) for i in c.get("bij_beurten") or [] if i in turns)
        parts.append(f'<div class="card"><div><strong>{escape(c.get("veld", ""))}</strong> · {escape(c.get("actie", ""))}</div>'
                     f'<div>{_change_text(a.get("rubric"), c)}</div><p class="small">Waarom: {escape(str(c.get("waarom", "")))}</p>'
                     f'<details><summary>Beurten waarop dit rust</summary>{based}</details></div>')
    if o["rejected"]:
        items = "".join(f"<li><strong>{escape(str(r['change'].get('veld', '')))}</strong> {escape(str(r['change'].get('actie', '')))} "
                        f"“{escape(str(r['change'].get('tekst', '')))}”: <em>{escape(r['reason'])}</em></li>" for r in o["rejected"])
        parts.append(f'<div class="card small"><strong>Afgekeurd door de controles</strong><ul>{items}</ul></div>')
    if o["questions"]:
        items = "".join(f"<li>{escape(q['tekst'])} <span class=\"muted\">(beurten {escape(', '.join(str(x) for x in q['bij_beurten']))})</span></li>"
                        for q in o["questions"])
        parts.append(f'<div class="card small"><strong>Vragen aan de operator</strong> (te beantwoorden bij de opdracht in Opdrachten)<ul>{items}</ul></div>')
    if o["deviations"] and not o["changes"]:
        parts.append("<details class=\"card small\"><summary>De afwijkingen</summary>" + "".join(_turn(run, t) for t in o["deviations"]) + "</details>")
    if o["outdated"]:
        parts.append(f'<p class="small muted">{len(o["outdated"])} afwijking(en) onder een oudere rubric: al aangepast sindsdien.</p>')
    if o["first"] and o["status"] in (learn.STATUS_FIRST, learn.STATUS_REJECTED):
        parts.append('<p class="small">Eerste rubric: zie deel 3.</p>')
    return "".join(parts) or '<p class="muted small">Geen aanpassingen.</p>'


def _results_table(run, n, o):
    rows = []
    for t in o["sample"]:
        cur, prop = o["current"].get(t["id"]), o["proposal"].get(t["id"])
        if prop is None and cur is None:
            continue
        cell = (lambda r: _category(r["category"]) + (" ⚠ level-up" if learn.wrong_level_up(r) else "") if r else '<span class="muted">-</span>')
        rows.append(f"<tr><td><a href=\"#b{t['id']}\">{escape(t.get('team_name', ''))}, {t['id']}</a></td>"
                    f"<td>{_category(t['old_category']) if t.get('old_category') else '-'}</td><td>{cell(cur)}</td><td>{cell(prop)}</td></tr>")
    if not rows:
        return ""
    return ('<table class="small"><thead><tr><th>Beurt</th><th>Toen</th><th>Nu, huidige rubric</th><th>Nu, voorstel</th></tr></thead>'
            f"<tbody>{''.join(rows)}</tbody></table>")


def _rubrics(run, n, o):
    a = run.assignments[n]
    if a.get("rubric"):
        left = _rubric_table(a["rubric"])
    else:
        left = (f'<p class="small muted">Geen rubric{" (beoordeeld op criteria)" if run.grade_without_rubric else " (de AI kan nu alleen suggesties doen)"}.</p>'
                f'<p class="small"><strong>Criteria:</strong> {escape(a.get("criteria", ""))}</p>')
    right = _rubric_table(o["rubric"]) if o["rubric"] else '<p class="muted small">Geen voorstel.</p>'
    measured = ""
    if o["measured"]:
        m = o["measured"]
        measured = (_counts_table([("Huidige rubric", m["current"]), ("Voorstel", m["proposal"])])
                    + f'<p class="small">Beslissing: {_status(o["status"])} {escape(o["reason"])}. De conclusie rust op {m["turns"]} beurt(en).</p>')
    return (f'<div class="cols"><div><h4>Nu</h4>{left}</div><div><h4>Voorstel</h4>{right}</div></div>{measured}'
            f"{_results_table(run, n, o)}")


def _others(run):
    groups = {k: [] for k in GROUPS}
    for n, o in sorted(run.outcomes.items()):
        for key, items in o["others"].items():
            groups[key] += items
        for t in o["sample"]:
            cur, prop = o["current"].get(t["id"]), o["proposal"].get(t["id"])
            if prop and prop["category"] in ("strenger", "soepeler") and (cur is None or cur["category"] in ("strenger", "soepeler")) and o["rubric"]:
                groups["both_wrong"].append(t)
    html = []
    for key, label in GROUPS.items():
        if groups[key]:
            items = "".join(_turn(run, t, f'<details><summary>Uitvoer en reden van de AI toen</summary><div class="text small">'
                                          f'{escape(str((t.get("old") or {}).get("reason", "")))}'
                                          f'{(" · fout: " + escape(str(t.get("ai_error")))) if t.get("ai_error") else ""}</div></details>')
                            for t in groups[key])
            html.append(f"<h3>{escape(label)} ({len(groups[key])})</h3>{items}")
    if not html:
        return '<p class="muted">Niets: alle afwijkingen zijn met de rubric te verhelpen.</p>'
    return ('<p class="small">Werk voor een mens aan de prompts of de beslisregels, gevolgd door <code>evals/run.py</code> en een AI-replay.</p>'
            + "".join(html))


def render(run, settings=None):
    job = run.job
    game = escape((job.get("game") or {}).get("name", ""))
    total = run.summary()
    lines = "".join(f"<tr><td>{n}</td><td>{escape(run.assignments[n]['title'])}</td><td>{_status(o['status'])}</td>"
                    f"<td class=\"small\">{escape(o['error'] or o['reason'] or '')}</td></tr>" for n, o in sorted(run.outcomes.items()))
    per = "".join(f"<h3>Opdracht {n}: {escape(run.assignments[n]['title'])} {_status(o['status'])}</h3>{_changes(run, n, o)}"
                  for n, o in sorted(run.outcomes.items()))
    rubrics = "".join(f"<details class=\"card\" open><summary><strong>Opdracht {n}: {escape(run.assignments[n]['title'])}</strong></summary>"
                      f"{_rubrics(run, n, o)}</details>" for n, o in sorted(run.outcomes.items()) if o["rubric"] or o["measured"])
    models = ""
    if settings is not None:
        models = (f"Leer-agent en opdracht-assistent {escape(settings.DESIGNER_MODEL)}; beoordelaar {escape(', '.join(settings.ASSESSOR_MODELS))}, "
                  f"validator {escape(settings.VALIDATOR_MODEL)}, intentie {escape(settings.INTENT_MODEL)}.")
    version = escape(str(getattr(run.pipeline, "agent_version", "") or ""))
    versions = sorted({str((t.get("old") or {}).get("agent_version")) for o in run.outcomes.values() for t in o["labelled"]
                       if (t.get("old") or {}).get("agent_version")})
    return f"""<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI-leerronde: {game}</title><style>{CSS}{EXTRA_CSS}</style></head>
<body><main>
<h1>AI-leerronde: {game}</h1>
<p class="muted">Gemaakt op {datetime.now():%d-%m-%Y %H:%M} · taak #{job["job_id"]}</p>
<div class="card small"><p style="margin:0">De AI heeft de oordelen van operators bij deze opdrachten gelezen en per opdracht een aanpassing van
de rubric voorgesteld (of een eerste rubric), en die gemeten naast de huidige rubric. Een voorstel doet niets tot een
operator het in <em>Opdrachten</em> overneemt.</p></div>

<h2>1. Samenvatting</h2>
<div class="card"><p class="small" style="margin-top:0">{total["labelled"]} beurten met een oordeel van een operator, waarvan {total["deviations"]} afwijkingen
(de AI van toen was strenger of soepeler dan de operator).</p>
<table><thead><tr><th>#</th><th>Opdracht</th><th>Status</th><th>Toelichting</th></tr></thead><tbody>{lines}</tbody></table>
{_counts_table([("Gemeten met de huidige rubrics", total["current"]), ("Gemeten met de voorstellen", total["proposal"])])}
</div>

<h2>2. Aanpassingen per opdracht</h2>
{per or '<p class="muted">Geen opdrachten.</p>'}

<h2>3. De rubrics</h2>
{rubrics or '<p class="muted">Geen voorstellen of metingen.</p>'}

<h2>4. Niet met een rubric op te lossen</h2>
{_others(run)}

<h2>5. Verantwoording</h2>
<div class="card small">
<p style="margin-top:0">{models} Promptversie van deze agent: <code>{version}</code>{"; van de beoordelingen van toen: " + ", ".join("<code>" + escape(v[:12]) + "</code>" for v in versions) if versions else ""}.</p>
<p>{run.dropped} beurt(en) met een oordeel vielen weg door de grens van {run.max_turns} gemeten beurten per leerronde (alle afwijkingen zijn gemeten).</p>
<p style="margin-bottom:0">Wat de meting niet zegt: de rubric is geleerd van dezelfde berichten waarop hij gemeten is. De meting laat zien dat het
voorstel de bekende fouten verhelpt zonder de bekende goede beurten te breken, niet dat het bij nieuwe teams beter gaat. Had de AI
anders gereageerd, dan had een team daarna misschien iets anders geschreven. Beurten waarbij de AI manipulatie zag, of die het
voorfilter tegenhoudt, zijn nergens gebruikt.</p>
</div>
</main></body></html>
"""
