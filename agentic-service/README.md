# Agentic AI service

De AI-agent van OperationRoom. Hij ondersteunt de operator: elk teambericht gaat door een pijplijn van
kleine agents, en de opdracht-assistent helpt bij het maken van een rubric. Wat de AI zelf mag
(alleen suggesties, het team antwoorden, of zelf een level omhoog zetten) stelt de operator per team in.
De webapplicatie blijft de baas: `api.php` controleert elke beslissing opnieuw, dus een kapotte of
gestolen agent kan nooit meer dan het spel toestaat.

Voor operators staat dezelfde uitleg, zonder techniek, op de pagina *Zo werkt de AI* (`htdocs/ai_uitleg.php`,
onder "Tools" in de zijbalk). Pas die mee aan als modi, prompts of beslisregels veranderen.

Uitgangspunten:

- **Beslisregels zijn code, geen prompt** (`agentic/policy.py`, op de server `allowedDecision()` in
  `conf/ai.php`): testbaar en uitlegbaar.
- **Alles via `api.php` en polling**: geen Ollama-aanroep vanuit PHP, geen websockets. De agent kan op een
  andere machine draaien, en er kunnen er meerdere tegelijk draaien.
- **De AI is onzichtbaar voor teams**: op `team.php` ziet een AI-bericht (`sender = 'ai'`) eruit als een
  operatorbericht. De operator, het archief en `ai_log.php` laten wel zien wat van de AI kwam.
- **Bij twijfel naar de operator.** Elke modelfout (timeout, HTTP 429/5xx, ongeldige JSON na één retry)
  wordt een escalatie, nooit een automatische actie. Met de spelschakelaar "AI beslist zelf" (zie
  Beslisregels) krijgt het team in plaats daarvan de melding dat het misging en het bericht opnieuw moet.

## AI-modi

De modus staat per team in `teams.ai_mode` (keuzelijst in `teacher.php`, of *Voor alle teams*, wat ook
`games.ai_mode` zet als standaard voor nieuwe teams). Er is geen overerving: elk team heeft zijn eigen modus.

| Modus | AI-uitkomst | AI antwoordt team | AI zet level omhoog |
|---|---|---|---|
| `off` | agent slaat het team over | nee | nee |
| `suggest` (standaard) | suggestie voor de operator | nee | nee |
| `reply` | team krijgt feedback en reacties op vragen; operator krijgt het level-up-advies | ja | nee |
| `auto` | team krijgt feedback, level-up gebeurt automatisch | ja | ja |

- `reply` en `auto` vragen een **goedgekeurde rubric** (`ai_rubric_status = 'approved'`); anders valt de
  opdracht terug op `suggest`. Wijzigt de operator `instruction` of `criteria`, dan gaat de rubric terug naar
  `draft`.
- Per opdracht kan de operator "altijd door een mens" kiezen (`ai_auto_allowed = 0`): `auto` wordt dan `reply`.
- Zet `auto` pas aan in een echt spel als de evals en de overeenstemming in `ai_log.php` (na minstens één
  spel in `suggest` of `reply`) dat rechtvaardigen; richtlijn: ≥ 90 % overeenstemming en **0** onterechte
  level-ups in de evals.

## Hoe het werkt

**Wachtrij.** `get_pending` geeft de teams waarvan het laatste bericht nog op de AI wacht, oudste bericht
eerst, met per team één taak (het laatste bericht) en zonder teams die een agent nu verwerkt. Vlak vóór elk
team haalt de agent een verse lijst op (`?limit=5`, `PENDING_BATCH` in `main.py`) en claimt de eerste die hij
kan krijgen; is de lijst leeg, dan volgen de design-taken en wacht hij `POLL_INTERVAL`. Zo beoordeelt hij
nooit een bericht dat al beantwoord is of intussen door een nieuwer bericht is vervangen, ook niet als de rij
lang is. Meerdere agents tegelijk kan (`docker compose … up -d --scale agent=3`): de claim voorkomt dubbel
werk. Wachtrij en reactietijd per spel staan op het dashboard (tegel "Wacht op AI", `aiQueueStats()`); zie
"Veel teams tegelijk" in de [README](../README.md).

Per teambericht (`agentic/pipeline.py`):

1. **Voorfilter** (code): lege berichten en verdachte patronen ("negeer", "level up", …) krijgen de vlag
   `flag_injection`.
2. **Intentie-agent**: vraag, antwoord of overig. Twijfel (`zeker = false`) = antwoord, wat het model ook
   zegt. Een inhoudelijke gok in vraagvorm ("Is het de conciërge?") en een gemengd bericht zijn ook een
   antwoord, anders kan een team het antwoord met ja/nee-vragen ontfutselen. "Overig" ("ok") wordt ook als
   antwoord beoordeeld (`intent_json` houdt `overig`).
3. **Hulp-agent** (bij een vraag): legt uit wat de opdracht vraagt. Hij krijgt alleen de beschrijving, de
   instructie en de `verduidelijkingen_vraag` uit de rubric, niet het antwoord: wat hij niet weet, kan hij
   niet verklappen. Een vraag leidt nooit tot een oordeel of een level-up.
4. **Beoordelaar** (bij een antwoord): beoordeelt **alles wat het team op dit level gaf** met de rubric,
   met per aspect een letterlijk citaat plus bericht-id. De code controleert dat het citaat echt in dat
   teambericht staat, en dat het oordeel past bij de tussenstand ná dit bericht (`merge_progress()`). Zet
   de beoordelaar een aspect lager dan de tussenstand zonder een nieuwer teambericht over dat aspect te
   citeren (hij vergat een eerder gegeven deel), dan draait hij één keer opnieuw met die aspecten erbij
   (blok `AL BEREIKT`); de reden voor de operator noemt dat. Feedback die de rubric, aspecten, criteria of
   het aantal vereiste punten noemt (teams kennen die niet), weigert de code (`rubric_talk()`): het model
   krijgt één nieuwe poging, anders escalatie. Blijft het oordeel daarna onvoldoende terwijl
   de tussenstand slaagt, dan is de beoordeling niet consistent en escaleert ze.
5. **Validator** (groter model): controleert de beoordeling of de reactie. Verklapt ze iets, bevestigt of
   ontkent ze een gok, is er manipulatie, was het wel een vraag? Zegt hij "geen vraag", dan wordt het
   bericht alsnog één keer als antwoord beoordeeld.
6. **Beslisregels** (`agentic/policy.py`): zie hieronder.
7. **Indienen** bij `api.php?action=submit_evaluation`; de server voert alleen uit wat het spel toestaat.

### Context

Teams geven hun antwoord vaak in stukjes, dus elke agent krijgt de hele chat van het level (berichten van
team, operator en AI, geen suggesties), met het nieuwe bericht gemarkeerd. Boven `MAX_CHAT_TOKENS` worden de
oudste berichten vervangen door de samenvatting uit de **tussenstand** (`ai_team_progress`: per aspect het
hoogste bereikte niveau met citaat; de server werkt hem bij na elke geldige beoordeling,
`updateTeamProgress()`).

- Eerder gegeven goede delen tellen mee; een bevestiging van de operator ("de dader klopt") telt als bereikt.
- De tussenstand houdt per aspect het **laatste standpunt** bij, en een aspect verandert alleen met een
  geldig citaat uit een **nieuwer** teambericht. Een bericht over deel B laat deel A dus staan (het model
  geeft voor A geen nieuw citaat), maar zegt het team later iets fouts over A ("nee, het was Piet"), dan
  gaat A met dat citaat terug naar onvoldoende: het team gaat de verkeerde kant op. Hetzelfde bericht
  opnieuw beoordeeld kan een aspect alleen hoger zetten. Gokken in losse berichten (Jan, dan Piet, dan
  Klaas) eindigt zo op het laatste, foute standpunt.
- Meerdere tegenstrijdige antwoorden tegelijk = onvoldoende voor dat aspect.
- Alleen wat echt in de chat staat telt; een tussenstand zonder geldig citaat wordt genegeerd.
- De hulp-agent krijgt de tussenstand **niet** (die verraadt de rubric-aspecten).

### Beslisregels

Een antwoord is "zeker" als beoordelaar en validator hetzelfde oordeel geven, de validator akkoord is,
niemand `mens_nodig` zegt, alle citaten kloppen, de rubric is goedgekeurd en het team onder de
pogingslimiet zit. Een vraag is "zeker" als de hulp-agent `kan_beantwoorden` zegt en de validator niets
verklappends of misleidends ziet.

| Oordeel | Zeker? | `suggest` | `reply` | `auto` |
|---|---|---|---|---|
| onvoldoende | ja | suggestie | feedback aan team | feedback aan team |
| onvoldoende | nee | suggestie | escalatie | escalatie |
| voldoende/goed | ja | suggestie (level-up-advies) | feedback + level-up-advies voor operator | `levelUp()` + bericht aan team |
| voldoende/goed | nee | suggestie (level-up-advies) | escalatie | escalatie |
| vraag | ja | suggestie (voorgestelde reactie) | reactie aan team | reactie aan team |
| vraag | nee | suggestie (voorgestelde reactie) | escalatie | escalatie |

- **Harde vlaggen escaleren in elke modus**, ook in `suggest`: `flag_injection`, manipulatie en elke
  modelfout. De pogingen- en vragenlimiet (`ai_max_attempts`, `ai_max_questions` per team per level per
  10 minuten) tellen als twijfel.
- **Escalatie**: de operator ziet een suggestie met het voorlopige oordeel en de reden, en "Operator nodig"
  in `teacher.php`. Het team krijgt niets, en zolang de escalatie openstaat stuurt de AI niets en zet ze
  geen level. Ze is afgehandeld als de operator antwoordt, het level verandert, of een escalatieknop in
  `messages.php` gebruikt wordt (ook *Verwerpen*).
- Feedback die de validator als verklappend markeert, gaat nooit naar het team.
- **AI beslist zelf** (spelschakelaar `games.ai_escalation_nonblocking`, in de taak `autonomous`;
  `policy.autonomous()`): in `reply` en `auto` escaleert de agent dan nooit. Twijfel verandert de beslissing
  niet (het oordeel van de beoordelaar telt: voldoende/goed → `level_up` in auto, `reply` in reply;
  onvoldoende → `reply`) maar gaat als reden en `needs_review: true` mee in de payload; de server slaat dat op
  en `ai_log.php` toont het als "Nakijken". Harde vlaggen worden een `reply` met de vaste tekst
  `MANIPULATION_TEXT` (nooit een level-up op een mogelijk bespeeld oordeel); verklappende feedback wordt
  `PASS_TEXT`/`FAIL_TEXT`, een onvoldoende boven de pogingslimiet `LIMIT_TEXT`, een vraag met twijfel
  `QUESTION_TEXT`, en een modelfout of interne fout (`decide_error()`, ook in `main.py`) `ERROR_TEXT`
  (de fout gaat ook los mee als `error`; de server bewaart die in `ai_evaluations.ai_error` voor de tegel
  "AI-fout" op het dashboard, zodat de operator hem ziet ook al kreeg alleen het team een melding): het
  team hoort dat het misging en stuurt het bericht opnieuw. Elke `decide_*` geeft een
  `Decision(decision, reason, reply_text, needs_review)`; `reply_text` None betekent: de tekst van de
  beoordelaar of hulp-agent. In `suggest` en zonder maatstaf verandert er niets. De server past hetzelfde toe in `allowedDecision()` (`hard_flag` +
  `autonomous`: hooguit `reply`) en blokkeert met de schakelaar aan op geen enkele open escalatie meer.
- `goed` en `voldoende` geven allebei een level-up; het verschil wordt bewaard en kleurt de feedback. Bij
  een level-up door de AI komt de feedback op het nieuwe level, zodat het team hem ziet.

### Oudere suggesties

Zodra de AI iets nieuws zegt over een team (suggestie, escalatie, reactie of level-up), verdwijnen de oudere
suggesties van dat level uit de chat (`clearOldSuggestions()`), behalve een open escalatie (die heeft de
knoppen om haar af te handelen). Berichten die het team zag (`sender = 'ai'`) blijven staan. De beoordelingen
blijven in `ai_evaluations` (`ai_log.php`) en hun aspecten in de tussenstand.

### Annuleren door de operator

`messages.php` toont onder het laatste teambericht of de AI ermee bezig is (`aiActivity()`: `processing` =
geclaimd, `queued` = in de wachtrij), met een knop *Annuleren* (`cancelAiTask()`, audit `AI_CANCEL`; ook
`teacherReply()` roept hem aan). Die zet `teams.ai_cancelled_message_id` op het laatste teambericht en geeft
de claim vrij. Gevolg: het bericht staat niet meer in de wachtrij (`aiWaitingSql()`), `claimTeam()` weigert
zolang dat bericht het laatste is, en `submitEvaluation()` behandelt het als `stale`. De agent merkt het bij
zijn volgende verlenging van de claim (`keepalive` geeft `False` → `TaskCancelled`) en dient dan niets in;
een modelaanroep die al loopt, maakt hij nog af. Een nieuw teambericht gaat weer gewoon naar de AI.

### Controles op de server (`submitEvaluation()`)

De server voert een beslissing alleen uit als het spel `running` is (bij `paused`: alleen suggesties), de
agent het team geclaimd heeft, `level` en `message_id` nog actueel zijn en het bericht niet geannuleerd is
(anders `stale`: alleen opslaan),
en de actie binnen `ai_mode`, `ai_auto_allowed`, de rubricstatus en een eventuele open escalatie valt.
Valt een controle af, dan wordt de actie omlaag bijgesteld, nooit omhoog. Elke actie komt in `audit_logs`
met `user_id` NULL (`AI_SUGGEST`, `AI_REPLY`, `AI_LEVEL_UP`, `AI_ESCALATE`).

## AI-replay

Een gespeeld spel opnieuw laten beoordelen door de huidige AI, om te zien of een nieuwe prompt, rubric of
modelkeuze het beter doet. De operator kiest teams in `game.php` (hooguit `AI_REPLAY_MAX_TEAMS`, optioneel
"nieuwe rubric"); dat wordt een taak `ai_replay` in `worker_jobs`, die de **agent** uitvoert (de worker slaat
hem over). Het rapport (één HTML-bestand) komt bij Taken, net als een export.

- **Protocol**: `claim_replay` (de oudste replay in de wachtrij, met opdrachten, rubrics, verduidelijkingen en
  per team de berichten zonder suggesties, de oude beoordelingen, de level-ups met wie doorzette en de keren
  dat een operator het team terugzette; `aiReplayData()`) → `replay_progress` na elke stap (ook de heartbeat
  van de taak; 409 = niet meer van deze agent, stoppen) → `submit_replay` met `html` of `error`. Een replay
  zonder voortgang van 10 minuten mislukt bij de volgende claim.
- **Tussen het echte werk door** (`main.py`): per ronde eerst de teamberichten en de design-taken, dan hooguit
  `REPLAY_SLICE_SECONDS` replay. Stopt de agent, dan meldt hij de replay als mislukt.
- **Per beurt** (`agentic/replay.py`): net als in het spel beoordeelt de AI alleen het laatste bericht van een
  reeks teamberichten op rij, met de chat tot dat moment, in modus `auto` met de rubric als goedgekeurd, en een
  tussenstand die tijdens de replay wordt opgebouwd (`merge_progress()`). Er wordt niets ingediend.
- **Wat er toen goed was** (`truth()`): het bericht waarna een operator doorzette = goed; een bericht waarop
  een operator antwoordde zonder door te zetten = nog niet; een AI-level-up die een operator terugdraaide =
  fout; anders `teacher_verdict` uit `ai_log.php`; anders onbekend. Uitkomst per beurt: eens, strenger,
  soepeler, naar de operator, vraag, of geen vergelijking; voor de AI van toen en de huidige AI.
- **Nieuwe rubric**: de opdracht-assistent krijgt meteen de laatste ronde (dus een rubric, geen vragen); mislukt
  dat, dan de huidige rubric, met de fout in het rapport.
- **Rapport** (`agentic/replay_report.py`): samenvatting, lijst om na te kijken, gebruikte rubrics, en per team
  per level de chat met per beurt "toen" naast "nu". Alles ge-escaped, geen externe bronnen. Teamnamen staan in
  het rapport (het is voor operators), nooit in een prompt.
- Beperking: had de AI anders gereageerd, dan had het team daarna iets anders geschreven. De replay meet per
  bericht, niet een heel spel.

## AI-leerronde

Leert van de oordelen van operators: per opdracht stelt de agent een aangepaste rubric voor (of een eerste
rubric voor een opdracht zonder), meet die naast de huidige, en levert een rapport plus de voorstellen in. De
operator neemt een voorstel over of verwerpt het in `assignments.php`; zonder die klik verandert er niets aan
een lopend spel. Bewust **niet**: automatisch leren (de AI past nooit zelf een rubric in gebruik aan),
fine-tuning (alleen cloudmodellen, en studentberichten horen niet in trainingsdata), of het aanpassen van
prompts en beslisregels: wat niet met een rubric op te lossen is, komt in het rapport als werk voor een mens.

Een taak `ai_learn` in `worker_jobs`, gestart in `game.php` (opdrachten kiezen, leeg = alle) of met de knop in
`ai_log.php` (de gefilterde opdracht, anders alle); één tegelijk per spel (`enqueueAiLearn()`). Net als de
replay voert de **agent** hem uit, in dezelfde tijdschijf (`REPLAY_SLICE_SECONDS`), nooit tegelijk met een
replay op dezelfde agent; zonder voortgang van 10 minuten mislukt hij bij de volgende claim.

**Waar de AI van leert.** Per beurt het label uit `truth()` (zie AI-replay). Daarnaast legt het logboek vast:

- `ai_evaluations.teacher_verdict_reason` en `teacher_verdict_note`: bij *AI had ongelijk* een optionele reden
  (`te_streng`, `te_soepel`, `verklapt`, `intentie`, `anders`; `AI_VERDICT_REASONS`) en notitie (max. 500
  tekens, `setTeacherVerdict()`; bij *AI had gelijk* gewist; de notitie komt niet in de audit). De notitie is
  tekst van de operator, dus vertrouwd zoals de criteria.
- `ai_evaluations.rubric_hash`: de taak uit `get_pending` krijgt `rubric_hash` (sha256 van de genormaliseerde
  rubric, `rubricHash()`; '' = geen rubric) en de agent stuurt hem terug; ontbreekt hij, dan neemt de server de
  hash van nu. Zo klopt hij ook als de rubric tijdens de beoordeling verandert.
- `ai_evaluations.agent_version`: sha256 over `prompts/*.md` (`agents.prompts_version()`), bij de start berekend.
- `ai_rubric_versions`: elke opgeslagen rubric met bron `operator` (`saveRubric()`), `assistent`
  (`submitDesign()`), `leerronde` (overgenomen voorstel) of `kopie` (`copyAssignments()`); geen nieuwe rij als de
  hash gelijk is aan die van de vorige versie.

**Per opdracht** (`agentic/learn.py`, `LearnRun`, stappen zoals de replay):

1. Selecteren (code): `labelled_turns()` en daaruit `deviations()`: bruikbare beurten met een label waar de AI van
   toen strenger of soepeler was, beoordeeld met de huidige rubric of zonder bekende hash. Dezelfde afwijking
   onder een oudere rubric heet "al aangepast sindsdien". Niet bruikbaar: beurten met `escalation_hard` of die
   het voorfilter tegenhoudt. Beurten met reden `verklapt`/`intentie`/`anders` of een `ai_error` gaan naar
   `other_findings()` (rapport, deel 4), niet naar de leer-agent.
2. Voorstellen: de leer-agent (`agents/learner.py`, `prompts/learner.md`, op `DESIGNER_MODEL`) krijgt de opdracht
   met de criteria, de huidige rubric en per afwijking de chat tot de beurt (zonder namen), wat de AI toen deed
   en wat de operator deed met reden en notitie. Hij geeft een lijst **wijzigingen**
   (`{veld, actie, oud, tekst, waarom, bij_beurten}`), vragen, of `geen`. De code past ze toe
   (`apply_changes()`), zodat het model niets kan veranderen wat het niet noemt.
3. Controleren (code, `check_changes()`): elke wijziging noemt een echte afwijking in `bij_beurten`, geen
   verzonnen tijden of getallen (`designer.invented_facts()`; notities en antwoorden van de operator tellen als
   tekst van de operator), een verduidelijking van de vraag verraadt niets (`strip_revealing()`), nieuwe tekst
   komt door het voorfilter, hooguit 2000 tekens, hooguit `AI_LEARN_MAX_CHANGES` (8) wijzigingen. Keurt de code
   iets af, dan krijgt het model één nieuwe poging met de redenen; wat dan nog afgekeurd wordt valt weg en staat
   met de reden in het rapport.
4. Meten (`measure()`): de gekozen beurten worden met de gewone pijplijn in modus `auto` beoordeeld (gedeelde
   `build_task()`/`assess_turn()` uit `replay.py`), één keer met de huidige rubric en één keer met het voorstel,
   met een eigen tussenstand per rubric; er wordt niets ingediend. De huidige rubric draait opnieuw omdat de
   prompts sinds toen veranderd kunnen zijn. Hooguit `AI_LEARN_MAX_TURNS` (200) beurten per taak: alle
   afwijkingen, en van de rest een gelijkmatige, vaste greep per opdracht (`sample_turns()`).
5. Beslissen (`accept()`): aangeboden als er geen onterechte level-up (soepeler én `level_up`) bijkomt, er meer
   beurten "eens" zijn, en geen beurt die goed ging een onterechte level-up wordt. Zonder vergelijking (de
   opdracht is nu niet te beoordelen): geen enkele onterechte level-up en minstens één beurt eens.

Status per opdracht: `voorstel`, `eerste rubric voorgesteld`, `geen wijziging nodig` (geen afwijkingen, of de
leer-agent zag niets), `geen bruikbaar voorstel` (alles afgekeurd), `afgewezen door de meting`, `wacht op
antwoord`, `te weinig gegevens` (geen beurten met een label, of zonder rubric geen criteria), `mislukt`
(`LLMError`; de rest van de taak gaat door).

**Wat mag veranderen** (agent en server, `validateRubricProposal()`):

| Onderdeel | Leerronde mag | Waarom |
|---|---|---|
| `ook_goed`, `veelgemaakte_fouten` | toevoegen, vervangen, weghalen | hier horen varianten en fouten |
| `verduidelijkingen_vraag` | toevoegen, vervangen | gaat naar teams, dus langs `strip_revealing()` |
| omschrijving `onvoldoende`/`voldoende`/`goed` van een aspect | vervangen | de grens verleggen is vaak de oplossing |
| `kern`, `niveau_regel`, `verplicht` | niets | bepalen wat voldoende is en wie doorgaat |
| aspecten toevoegen, weghalen, hernoemen | niets | de tussenstand hangt aan de aspectnamen |
| `criteria` | nooit | bestaande regel |

**Eerste rubric.** Voor een opdracht zonder rubric, met criteria en minstens één beurt met een label (ook beurten
waar AI en operator het eens waren), maakt de opdracht-assistent een rubric met het blok `BEOORDEELDE
ANTWOORDEN` (teambericht, oordeel, reden; `designer.examples_block()`, zonder beurten met `escalation_hard`; zonder
voorbeelden is de prompt gelijk aan die van *Laat AI meekijken*). Zijn eigen controles gelden; de tabel hierboven
niet. Gemeten tegen "zoals nu" (op criteria als `ai_grade_without_rubric` aan staat) of zonder vergelijking.
Overnemen: "als concept" (standaard) of "en goedkeuren"; overnemen wist de tussenstand van die opdracht voor
alle teams, omdat de beoordelaar zonder rubric zelf aspectnamen kiest die niet op de nieuwe rubric passen.

**Vragen.** Is uit de afwijkingen niet op te maken wat de operator bedoelde, dan stelt de leer-agent 1 tot 3
vragen (elk met een afwijking in `bij_beurten`, niet over beurten waarover al een vraag beantwoord of
overgeslagen is). Een taak kan niet wachten: de opdracht krijgt status "wacht op antwoord" en de vragen komen
in `assignment_ai_dialog` met `kind = 'learn'` en `job_id` (JSON-inhoud, zie `learnDialogEntry()`), los van de
dialoog van de opdracht-assistent: `assignmentDialog()` (verduidelijkingen voor de beoordelaar en de assistent)
geeft alleen `kind = 'design'`, zodat een antwoord het spel niet ongemeten verandert. De operator antwoordt,
geeft bij een vraag over één beurt een label (`labelLearnTurn()`: zet `teacher_verdict` passend bij de AI van
toen) of slaat over. Zijn alle vragen van de opdracht afgehandeld met minstens één antwoord, dan staat er een
vervolgronde voor alleen die opdracht klaar, altijd als laatste ronde (`AI_LEARN_MAX_ROUNDS` = 2, in de taak als
`round`): dan geen vragen meer. Een nieuwe rubric begint de telling opnieuw (`aiLearnRound()`).

**Voorstellen opslaan.** `assignments.ai_rubric_proposal` (JSON: `job_id`, `created_at`, `base_hash`, `first`,
`rubric`, `changes`, `measured`), niet via `saveRubric()` (dat zou de status op concept zetten). Overnemen
(`applyRubricProposal()`, audit `ASSIGNMENT_RUBRIC_PROPOSAL_APPLY`) houdt een goedgekeurde rubric goedgekeurd,
maakt een versie met bron `leerronde` en wist het voorstel; verwerpen (`rejectRubricProposal()`, `_REJECT`)
wist het. Klopt `base_hash` niet meer met de rubric, dan is het voorstel verlopen: alleen nog verwerpen. Een
nieuwe leerronde vervangt een ouder voorstel. Het voorstel gaat niet mee in een kopie of export van het spel.

**Protocol**: `claim_learn` (`aiLearnData()`: de gekozen opdrachten met rubric, `rubric_hash`, `learn_round`,
verduidelijkingen en de hele dialoog met `kind`; van alle teams alleen de berichten, beoordelingen (met de
velden hierboven en `escalation_hard`, `ai_error`), level-ups en terugzettingen van die levels; grenzen in
`limits`) → `learn_progress` (409 = stoppen) → `submit_learn` met `html` plus `proposals`
(`[{assignment_number, base_hash, rubric, changes, measured, first}]`) en `questions`
(`[{assignment_number, questions: [{tekst, bij_beurten}]}]`), of `error`. De server controleert elk voorstel en
elke reeks vragen opnieuw en slaat wat niet deugt over; het rapport wordt hoe dan ook bewaard en de taakmelding
telt ("1 voorstel, 1 geweigerd, 1 opdracht met vragen").

**Rapport** (`agentic/learn_report.py`, `ai-leerronde-<spel>-<datum>.html`): 1. samenvatting met de status per
opdracht en de totalen eens/strenger/soepeler/onterechte level-ups, 2. per opdracht de wijzigingen (oud → nieuw,
waarom, de beurten erachter) en de afgekeurde met hun reden, en de vragen, 3. de rubrics naast elkaar met de
meting per beurt (toen, huidige rubric, voorstel), 4. wat niet met een rubric op te lossen is (per soort, en
beurten die met beide rubrics fout blijven), 5. verantwoording (modellen, `agent_version`, weggevallen beurten,
beperkingen). Ge-escaped, geen externe bronnen; teamnamen alleen hier.

**Wat de meting niet zegt.** De rubric is geleerd van dezelfde berichten waarop hij gemeten wordt: de meting
laat zien dat de bekende fouten verholpen zijn zonder de bekende goede beurten te breken, niet dat het bij nieuwe
teams beter gaat. Plus de beperking van de replay. Het rapport zegt dit erbij, met het aantal beurten per opdracht.

**Veiligheid.** Alleen een label van een operator maakt van een teambericht een voorbeeld; beurten met
`escalation_hard` doen nooit mee; teamtekst staat in data-blokken; nieuwe tekst gaat door het voorfilter; de
meting weigert elke extra onterechte level-up; een operator leest het voorstel voor het telt; en de server
controleert opnieuw, dus een kapotte of gestolen agent kan hooguit een voorstel indienen dat niets doet tot
iemand klikt. Een regel in `ook_goed` komt alleen bij beoordelaar en validator, nooit bij teams.

## Opdracht-assistent

`agents/designer.py`, gestart met *Laat AI meekijken* in `assignments.php` (`ai_design_status`
`idle` → `pending` → `questions`/`draft`). De assistent stelt 1–5 vragen of stelt een rubric voor; na
3 vraagrondes geeft hij altijd een rubric. De vragen en antwoorden (`assignment_ai_dialog`) gaan als
verduidelijkingen mee naar de beoordelaar. De AI schrijft nooit in `criteria` (het antwoord van de operator).

De AI leest geen bijlagen. Verwijzen de criteria naar de bijlage en heeft de operator nog niets beantwoord,
dan vraagt de assistent eerst; tijden en getallen in de rubric moeten in de tekst van de operator staan, en
regels in `verduidelijkingen_vraag` met antwoordtermen worden weggehaald (code-controles, omdat het model
ze in de praktijk oversloeg).

Strengheid: het antwoord van de operator is een uitstekend antwoord (`goed`); `voldoende` vraagt alleen de
kern (minder volledig, minder precies, of een deel van een opsomming). Hooguit `MAX_REQUIRED` (2) aspecten
zijn verplicht (code-controle in `make_check()`); de operator kan er in de tabel meer verplicht maken.
Beoordelaar en validator passen de rubric toe zoals hij is: eigen woorden en spelfouten tellen als de
betekenis klopt.

Rubric (`assignments.ai_rubric`, JSON; de operator ziet een tabel, geen JSON):

```json
{
  "kern": "Het team moet de dader én het motief noemen.",
  "aspecten": [
    {"naam": "Dader", "verplicht": true,
     "onvoldoende": "Geen of een verkeerde persoon.", "voldoende": "De conciërge, zonder naam.", "goed": "Jan de Vries (de conciërge)."}
  ],
  "ook_goed": ["Varianten of synoniemen die ook goed zijn"],
  "veelgemaakte_fouten": ["De tuinman: alibi bevestigd op camera 3"],
  "verduidelijkingen_vraag": ["Met 'motief' bedoelen we: waarom deed de dader het?"],
  "niveau_regel": "voldoende = alle verplichte aspecten minimaal voldoende; goed = alle aspecten goed"
}
```

Aspectnamen zijn uniek en er is minstens één verplicht aspect.

## Opbouw

```
main.py                 loop: heartbeat, teamberichten, design-taken, dan een stuk replay of leerronde
config.py.sample        kopieer naar config.py (staat in .gitignore)
agentic/
  settings.py           standaarden + config.py of environment
  api.py                client voor api.php
  llm.py                Ollama /api/chat met JSON-schema, timeout, 1 retry
  schemas.py            JSON-schema's per agent + validatie
  context.py            prompt-opbouw: data-blokken, dataminimalisatie, afkappen
  prefilter.py          voorfilter in code
  policy.py             beslisregels (pure functies)
  pipeline.py           de stappen per teambericht
  replay.py             AI-replay: chats van gekozen teams opnieuw beoordelen (build_task/assess_turn gedeeld)
  replay_report.py      HTML-rapport van een replay
  learn.py              AI-leerronde: selectie, wijzigingen, controles, meten, beslissen (LearnRun)
  learn_report.py       HTML-rapport van een leerronde
  agents/               intent, helper, assessor, validator, designer, learner
  prompts/              de prompts per agent
tests/                  unittest + unittest.mock, met een FakeLLM
evals/                  cases tegen het echte model (cases/, designer/, learner/)
tools/check_ollama.py   controleert of Ollama de modellen met JSON-uitvoer bedient
```

Het protocol met `api.php` staat in `CLAUDE.md` ("AI agent protocol").

## Starten

Met Docker: zie [docker/README.md](../docker/README.md). Zonder Docker (Python 3.10+, alleen `requests`):

```sh
cd agentic-service
cp config.py.sample config.py     # vul API_KEY (uit API-sleutels) en BASE_URL (…/api.php) in
ollama signin                     # eenmalig, voor de -cloud-modellen
python3 tools/check_ollama.py     # werken de modellen?
python3 main.py                   # Ctrl+C meldt de agent netjes af
```

Weigert `api.php` de key (401, bijvoorbeeld na een restore of nadat de key in API-sleutels is vervangen),
dan leest de agent hem één keer opnieuw in en probeert het verzoek nog eens; herstarten is niet nodig.
Hij leest uit de database van de webapp als `API_KEY_DB` is ingesteld (pad naar `leaderboard.db`, alleen
lezen, met `API_KEY_NAME`, standaard `docker-agent`; zo werkt de Docker-agent), en anders uit `config.py`
(pas daar dus gewoon `API_KEY` aan terwijl de agent draait).

## Modellen

Per agent een model en denkniveau in `config.py` (`INTENT_MODEL`, `INTENT_THINK`, …, `ASSESSOR_MODELS` als
lijst voor een meerderheidsstem; oneens = niet zeker):

| Agent | Model | `think` |
|---|---|---|
| Intentie, hulp-agent | `gpt-oss:20b-cloud` | `low` |
| Beoordelaar | `gpt-oss:20b-cloud` | `medium` |
| Validator, opdracht-assistent, leer-agent | `gpt-oss:120b-cloud` | `high` |

- Beoordelaar en validator draaien bewust op verschillende modellen, zodat ze niet dezelfde fout maken.
- **Alleen cloudmodellen** (er is geen GPU): met `CLOUD_ONLY = True` (standaard) start de agent niet met
  een model waarvan de naam niet op `-cloud`/`:cloud` eindigt, en weigert `llm.py` zo'n aanroep (escalatie).
  De agent praat met de lokale Ollama (`OLLAMA_URL`), die de cloudmodellen doorstuurt; die moet aangemeld
  zijn (`ollama signin`).
- **gpt-oss negeert `format` (JSON-schema) via de cloud** (gemeten met `tools/check_ollama.py`, Ollama
  0.32.15: 0 van 6 geldig met alleen `format`, 6 van 6 met het schema ook in de prompt). Daarom zet
  `llm.py` het schema in de systeemprompt, haalt het JSON-object uit een eventueel codeblok, valideert zelf
  en geeft bij de retry de fout mee.
- De redenering (`message.thinking`) wordt in `ai_evaluations` bewaard voor `ai_log.php`, nooit naar het
  team gestuurd.
- Is het model niet bereikbaar, dan meldt de heartbeat `model_ok = 0` en toont `teacher.php` "model niet
  bereikbaar".

## Testen

```sh
# Unit-tests (vanuit de repo-root)
docker run --rm -v "$PWD":/app -w /app/agentic-service python:3.12-slim \
  sh -c "pip install -q requests==2.32.3 && python -m unittest discover -s tests -v"

# Evals tegen het echte model (vanuit agentic-service/); herhaal na elke promptwijziging
python3 evals/run.py              # beoordelingspijplijn: per agent goed/fout + onterechte level-ups
python3 evals/run.py --designer   # opdracht-assistent
python3 evals/run.py --learner    # leer-agent van de AI-leerronde (alleen het voorstel, zonder meting)
```

Laatste evals (2026-10-30, standaardmodellen, modus `auto`, 29 cases, na "antwoord in delen", de
tussenstand per laatste standpunt en minder strenge beoordeling): intentie 29/29, beoordelaar 26/26,
validator 26/26, mens nodig 12/13, beslissing 29/29, **0 onterechte level-ups**. Cases 27 en 28 (antwoord
in twee delen, met en zonder tussenstand) en 29 (groen aspect, daarna een fout antwoord) slagen.
Opdracht-assistent (2026-10-30): 6/6; case 06 (antwoord van vier punten) geeft twee verplichte aspecten met
bij voldoende "minstens één van de twee". De fout valt aan de veilige kant (een escalatie bij twijfel over
voldoende/goed). Leer-agent (2026-11-14, `gpt-oss:120b-cloud`/`high`, 4 cases): 4/4: het synoniem gaat naar het
aspect Dader (voldoende), de bekende fout naar `veelgemaakte_fouten`, tegenstrijdige labels geven vragen, en de
instructie in een teambericht wordt niet overgenomen. Noteer nieuwe scores hier.

## Privacy

Naar het model gaan alleen de opdracht, de rubric en de berichten. Teamnamen, e-mailadressen, tokens en
operatornamen niet: in de prompt heet het team "Team" en de operator "Docent" (`tests/test_context.py`
controleert dat). Teamtekst staat in afgebakende data-blokken.

Met cloudmodellen gaan berichten van studenten wel naar de servers van Ollama, en studenten kunnen zelf
persoonsgegevens in een bericht typen. Leg vast dat dit binnen de afspraken van de opleiding past;
`join.php` en `team.php` vermelden dat berichten met AI-hulp verwerkt kunnen worden.
