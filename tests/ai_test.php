<?php
/**
 * Tests voor conf/ai.php (agentic AI). Geen framework: stopt met exitcode 1 bij een fout.
 * Uitvoeren: docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/ai_test.php
 */

// Rapporten van de AI-replay komen in een tijdelijke opslagmap
define('STORAGE_DIR', sys_get_temp_dir() . '/ai_test_' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../conf/ai.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? '  ok   ' : '  FOUT ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/**
 * Alle tabellen van setup.php + migrate.php, inclusief de AI-kolommen en -tabellen.
 */
function freshDb(): PDO {
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE teachers (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, role TEXT DEFAULT 'user')");
    $db->exec("CREATE TABLE games (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'draft', join_code TEXT UNIQUE, registration_open INTEGER DEFAULT 0, logo_file TEXT, status_message TEXT, started_at DATETIME, ends_at DATETIME, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, created_by INTEGER, ai_mode TEXT DEFAULT 'suggest', ai_max_attempts INTEGER DEFAULT 5, ai_max_questions INTEGER DEFAULT 5, finish_message TEXT, ai_grade_without_rubric INTEGER DEFAULT 0, ai_escalation_nonblocking INTEGER DEFAULT 0)");
    $db->exec("CREATE TABLE game_teachers (game_id INTEGER NOT NULL, teacher_id INTEGER NOT NULL, PRIMARY KEY (game_id, teacher_id))");
    $db->exec("CREATE TABLE teams (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER, team_name TEXT, email TEXT, current_level INTEGER DEFAULT 0, level_updated_at DATETIME DEFAULT CURRENT_TIMESTAMP, access_token TEXT UNIQUE, ai_processing_by TEXT, ai_processing_at DATETIME, ai_mode TEXT DEFAULT 'suggest', ai_cancelled_message_id INTEGER)");
    $db->exec("CREATE UNIQUE INDEX idx_teams_game_name ON teams(game_id, team_name)");
    $db->exec("CREATE TABLE assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER, assignment_number INTEGER, title TEXT, description TEXT, instruction TEXT, criteria TEXT, time_limit INTEGER, artifact_file TEXT, ai_rubric TEXT, ai_rubric_status TEXT DEFAULT 'none', ai_design_status TEXT DEFAULT 'idle', ai_design_round INTEGER DEFAULT 0, ai_auto_allowed INTEGER DEFAULT 1, ai_processing_by TEXT, ai_processing_at DATETIME, ai_rubric_proposal TEXT)");
    $db->exec("CREATE UNIQUE INDEX idx_assignments_game_number ON assignments(game_id, assignment_number)");
    $db->exec("CREATE TABLE completed_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER, team_id INTEGER, team_name TEXT, assignment_number INTEGER, chat_history TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, leveled_by INTEGER, leveled_by_name TEXT, ai_evaluation_id INTEGER, accepted_message_id INTEGER, accepted_answer TEXT, level_started_at DATETIME)");
    $db->exec("CREATE TABLE team_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER, assignment_number INTEGER, sender TEXT, message TEXT, is_read INTEGER DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, ai_evaluation_id INTEGER)");
    $db->exec("CREATE TABLE team_downloads (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER, assignment_number INTEGER, download_count INTEGER DEFAULT 0, UNIQUE(team_id, assignment_number))");
    $db->exec("CREATE TABLE team_presence (team_id INTEGER, username TEXT, last_seen DATETIME DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (team_id, username))");
    $db->exec("CREATE TABLE announcements (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL, team_id INTEGER, message TEXT NOT NULL, created_by INTEGER, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, event_type TEXT, description TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE api_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, key_name TEXT, api_key TEXT UNIQUE, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE ai_service_status (id INTEGER PRIMARY KEY AUTOINCREMENT, agent_id TEXT UNIQUE, last_heartbeat DATETIME DEFAULT CURRENT_TIMESTAMP, model_ok INTEGER DEFAULT 1)");
    $db->exec("CREATE TABLE ai_team_progress (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL, team_id INTEGER NOT NULL, assignment_number INTEGER NOT NULL, aspects_json TEXT, summary TEXT, last_message_id INTEGER, updated_at DATETIME, UNIQUE (team_id, assignment_number))");
    $db->exec("CREATE TABLE assignment_ai_dialog (id INTEGER PRIMARY KEY AUTOINCREMENT, assignment_id INTEGER NOT NULL, role TEXT NOT NULL, message TEXT NOT NULL, teacher_id INTEGER, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, kind TEXT DEFAULT 'design', job_id INTEGER)");
    $db->exec("CREATE TABLE ai_evaluations (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL, team_id INTEGER NOT NULL, team_name TEXT, assignment_number INTEGER NOT NULL, message_id INTEGER NOT NULL, intent TEXT, intent_json TEXT, helper_json TEXT, assessor_json TEXT, validator_json TEXT, verdict TEXT, decision TEXT, reason TEXT, reply_text TEXT, escalation_reason TEXT, resolved_by INTEGER, resolved_at DATETIME, teacher_verdict TEXT, agent_id TEXT, models TEXT, duration_ms INTEGER, escalation_hard INTEGER DEFAULT 0, needs_review INTEGER DEFAULT 0, ai_error TEXT, teacher_verdict_reason TEXT, teacher_verdict_note TEXT, rubric_hash TEXT, agent_version TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE INDEX idx_ai_evaluations_team ON ai_evaluations(team_id, assignment_number)");
    $db->exec("CREATE INDEX idx_assignment_ai_dialog ON assignment_ai_dialog(assignment_id)");
    $db->exec("CREATE TABLE worker_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, game_id INTEGER, params_json TEXT, status TEXT NOT NULL DEFAULT 'queued', progress INTEGER DEFAULT 0, message TEXT, result_file TEXT, result_name TEXT, result_size INTEGER, result_game_id INTEGER, created_by INTEGER, created_at DATETIME, started_at DATETIME, heartbeat_at DATETIME, finished_at DATETIME, expires_at DATETIME, worker_id TEXT)");
    $db->exec("CREATE TABLE ai_rubric_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL, assignment_id INTEGER NOT NULL, hash TEXT NOT NULL, rubric_json TEXT NOT NULL, source TEXT NOT NULL, job_id INTEGER, created_by INTEGER, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    return $db;
}

function addGame(PDO $db, string $status = 'running'): int {
    $db->prepare("INSERT INTO games (name, status, join_code) VALUES (?, ?, ?)")->execute(["Spel $status", $status, generateJoinCode($db)]);
    return (int)$db->lastInsertId();
}

function addAssignment(PDO $db, int $gameId, int $number, array $extra = []): int {
    $row = $extra + ['title' => "Opdracht $number", 'description' => 'Een moord in de school.', 'instruction' => 'Wie is de dader en waarom?',
                     'criteria' => 'Jan de Vries, de conciërge. Motief: gokschulden.', 'ai_rubric' => null, 'ai_rubric_status' => 'none', 'ai_auto_allowed' => 1];
    $db->prepare("INSERT INTO assignments (game_id, assignment_number, title, description, instruction, criteria, ai_rubric, ai_rubric_status, ai_auto_allowed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
       ->execute([$gameId, $number, $row['title'], $row['description'], $row['instruction'], $row['criteria'], $row['ai_rubric'], $row['ai_rubric_status'], $row['ai_auto_allowed']]);
    return (int)$db->lastInsertId();
}

function addTeam(PDO $db, int $gameId, string $name, int $level = 1, string $mode = 'suggest'): int {
    $db->prepare("INSERT INTO teams (game_id, team_name, email, current_level, level_updated_at, access_token, ai_mode) VALUES (?, ?, ?, ?, datetime('now', '-1 hour'), ?, ?)")
       ->execute([$gameId, $name, strtolower($name) . '@school.nl', $level, bin2hex(random_bytes(8)), $mode]);
    return (int)$db->lastInsertId();
}

function addMessage(PDO $db, int $teamId, int $level, string $sender, string $message): int {
    $db->prepare("INSERT INTO team_messages (team_id, assignment_number, sender, message) VALUES (?, ?, ?, ?)")->execute([$teamId, $level, $sender, $message]);
    return (int)$db->lastInsertId();
}

function auditCount(PDO $db, string $type): int {
    return (int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE event_type = " . $db->quote($type))->fetchColumn();
}

function teamLevel(PDO $db, int $teamId): int {
    return (int)$db->query("SELECT current_level FROM teams WHERE id = $teamId")->fetchColumn();
}

function validRubric(): array {
    return [
        'kern' => 'Het team moet de dader én het motief noemen.',
        'aspecten' => [
            ['naam' => 'Dader', 'verplicht' => true, 'onvoldoende' => 'Verkeerde persoon.', 'voldoende' => 'De conciërge.', 'goed' => 'Jan de Vries (de conciërge).'],
            ['naam' => 'Motief', 'verplicht' => false, 'onvoldoende' => 'Geen motief.', 'voldoende' => 'Geldproblemen.', 'goed' => 'Gokschuld en de kas.'],
        ],
        'ook_goed' => ['de conciërge'],
        'veelgemaakte_fouten' => ['De tuinman'],
        'verduidelijkingen_vraag' => ["Met 'motief' bedoelen we: waarom?"],
    ];
}

function messageCount(PDO $db, int $teamId, string $sender): int {
    return (int)$db->query("SELECT COUNT(*) FROM team_messages WHERE team_id = $teamId AND sender = " . $db->quote($sender))->fetchColumn();
}

/**
 * Speelveld voor submitEvaluation: lopend spel, opdracht met goedgekeurde rubric, team met een
 * teambericht dat door 'agent-1' is geclaimd.
 */
function evalSetup(string $mode = 'auto', array $assignment = [], string $status = 'running'): array {
    $db = freshDb();
    $game = addGame($db, $status);
    addAssignment($db, $game, 1, $assignment + ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved']);
    addAssignment($db, $game, 2);
    $team = addTeam($db, $game, 'Speurders', 1, $mode);
    $msg = addMessage($db, $team, 1, 'team', 'Het was Jan, de conciërge. Hij had gokschulden.');
    claimTeam($db, $team, 'agent-1');
    return [$db, $game, $team, $msg];
}

function payload(int $team, int $msg, array $extra = []): array {
    return $extra + [
        'agent_id' => 'agent-1', 'team_id' => $team, 'level' => 1, 'message_id' => $msg,
        'intent' => 'antwoord', 'verdict' => 'goed', 'decision' => 'level_up',
        'reason' => 'Dader en motief goed.', 'reply_text' => 'Uitstekend speurwerk!',
        'models' => ['gpt-oss:20b-cloud', 'gpt-oss:120b-cloud'], 'duration_ms' => 1234,
        'intent_json' => ['output' => ['intentie' => 'antwoord', 'zeker' => true], 'thinking' => 'denk'],
        'progress' => ['aspects' => [['naam' => 'Dader', 'niveau' => 'goed', 'bewijs' => 'het was Jan, de conciërge', 'bericht' => $msg]], 'summary' => 'Dader genoemd.'],
    ];
}

// ---------------------------------------------------------------------------
echo "AI-modus per team\n";
$db = freshDb();
$g1 = addGame($db);
$g2 = addGame($db);
$a = addTeam($db, $g1, 'A');
$b = addTeam($db, $g1, 'B');
$c = addTeam($db, $g2, 'C');
check('geldige modi', isValidAiMode('off') && isValidAiMode('suggest') && isValidAiMode('reply') && isValidAiMode('auto'));
check('ongeldige modus geweigerd', !isValidAiMode('yolo') && !isValidAiMode(null) && !setTeamAiMode($db, $a, $g1, 'yolo', 1));
check('team op reply', setTeamAiMode($db, $a, $g1, 'reply', 1) && $db->query("SELECT ai_mode FROM teams WHERE id = $a")->fetchColumn() === 'reply');
check('team van een ander spel wordt niet gewijzigd', !setTeamAiMode($db, $c, $g1, 'auto', 1) && $db->query("SELECT ai_mode FROM teams WHERE id = $c")->fetchColumn() === 'suggest');
check('één TEAM_AI_MODE-regel (alleen de geslaagde actie)', auditCount($db, 'TEAM_AI_MODE') === 1);
check('alle teams: ongeldige modus geweigerd', setAllTeamsAiMode($db, $g1, 'nope', 1) === null && auditCount($db, 'GAME_AI_MODE') === 0);
check('alle teams: 2 teams gewijzigd', setAllTeamsAiMode($db, $g1, 'off', 1) === 2);
check('alleen teams van dat spel', $db->query("SELECT GROUP_CONCAT(ai_mode) FROM teams WHERE game_id = $g1")->fetchColumn() === 'off,off'
    && $db->query("SELECT ai_mode FROM teams WHERE id = $c")->fetchColumn() === 'suggest');
check('games.ai_mode gezet, ander spel niet', getGame($db, $g1)['ai_mode'] === 'off' && getGame($db, $g2)['ai_mode'] === 'suggest');
check('één GAME_AI_MODE-regel', auditCount($db, 'GAME_AI_MODE') === 1);
check('instellingen: buiten 1–50 geweigerd', updateGameAiSettings($db, $g1, 'reply', 0, 5, false, false, 1) !== null && updateGameAiSettings($db, $g1, 'reply', 5, 51, false, false, 1) !== null);
check('instellingen: ongeldige modus geweigerd', updateGameAiSettings($db, $g1, 'x', 5, 5, false, false, 1) !== null);
check('instellingen opgeslagen', updateGameAiSettings($db, $g1, 'reply', 3, 7, false, false, 1) === null
    && getGame($db, $g1)['ai_max_attempts'] == 3 && getGame($db, $g1)['ai_max_questions'] == 7 && getGame($db, $g1)['ai_mode'] === 'reply'
    && (int)getGame($db, $g1)['ai_grade_without_rubric'] === 0 && (int)getGame($db, $g1)['ai_escalation_nonblocking'] === 0);
check('schakelaar zonder rubric opgeslagen', updateGameAiSettings($db, $g1, 'auto', 3, 7, true, false, 1) === null
    && (int)getGame($db, $g1)['ai_grade_without_rubric'] === 1);
check('schakelaar weer uit', updateGameAiSettings($db, $g1, 'auto', 3, 7, false, false, 1) === null
    && (int)getGame($db, $g1)['ai_grade_without_rubric'] === 0);
check('escalatie-schakelaar opgeslagen', updateGameAiSettings($db, $g1, 'auto', 3, 7, false, true, 1) === null
    && (int)getGame($db, $g1)['ai_escalation_nonblocking'] === 1);
check('escalatie-schakelaar weer uit', updateGameAiSettings($db, $g1, 'auto', 3, 7, false, false, 1) === null
    && (int)getGame($db, $g1)['ai_escalation_nonblocking'] === 0);

echo "Rubric\n";
check('geldige rubric', validateRubric(validRubric()) === null);
$broken = function (callable $f): array { $r = validRubric(); $f($r); return $r; };
$cases = [
    'zonder kern' => $broken(function (&$r) { $r['kern'] = '  '; }),
    'zonder aspecten' => $broken(function (&$r) { $r['aspecten'] = []; }),
    'aspect zonder naam' => $broken(function (&$r) { $r['aspecten'][0]['naam'] = ''; }),
    'verplicht geen bool' => $broken(function (&$r) { $r['aspecten'][0]['verplicht'] = 'ja'; }),
    'niveautekst ontbreekt' => $broken(function (&$r) { unset($r['aspecten'][1]['goed']); }),
    'geen verplicht aspect' => $broken(function (&$r) { $r['aspecten'][0]['verplicht'] = false; }),
    'dubbele aspectnaam' => $broken(function (&$r) { $r['aspecten'][1]['naam'] = 'dader'; }),
    'ook_goed geen lijst' => $broken(function (&$r) { $r['ook_goed'] = 'x'; }),
    'lijst met getal' => $broken(function (&$r) { $r['verduidelijkingen_vraag'] = [3]; }),
];
foreach ($cases as $name => $rubric) {
    $error = validateRubric($rubric);
    check("ongeldig: $name → duidelijke fout", is_string($error) && strlen($error) > 10);
}
check('optionele lijsten mogen ontbreken', validateRubric($broken(function (&$r) { unset($r['ook_goed'], $r['veelgemaakte_fouten'], $r['verduidelijkingen_vraag']); })) === null);

$db = freshDb();
$g1 = addGame($db);
$g2 = addGame($db);
$as = addAssignment($db, $g1, 1);
$other = addAssignment($db, $g2, 1);
$criteriaBefore = $db->query("SELECT criteria FROM assignments WHERE id = $as")->fetchColumn();
check('goedkeuren zonder rubric kan niet', approveRubric($db, $as, $g1, 1) !== null);
check('ongeldige rubric opslaan geweigerd', saveRubric($db, $as, $g1, ['kern' => 'x', 'aspecten' => []], 1) !== null
    && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $as")->fetchColumn() === 'none');
check('opslaan → draft', saveRubric($db, $as, $g1, validRubric(), 1) === null
    && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $as")->fetchColumn() === 'draft');
$saved = decodeRubric($db->query("SELECT ai_rubric FROM assignments WHERE id = $as")->fetchColumn());
check('opgeslagen rubric heeft de standaard niveauregel', $saved['niveau_regel'] === RUBRIC_DEFAULT_RULE);
check('goedkeuren → approved', approveRubric($db, $as, $g1, 1) === null && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $as")->fetchColumn() === 'approved');
$db->exec("UPDATE assignments SET ai_rubric = '{\"kern\":\"x\"}', ai_rubric_status = 'draft' WHERE id = $as");
check('goedkeuren van een ongeldige opgeslagen rubric kan niet', approveRubric($db, $as, $g1, 1) !== null
    && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $as")->fetchColumn() === 'draft');
check('opdracht van een ander spel: opslaan geweigerd', saveRubric($db, $other, $g1, validRubric(), 1) !== null
    && $db->query("SELECT ai_rubric FROM assignments WHERE id = $other")->fetchColumn() === null);
check('opdracht van een ander spel: goedkeuren geweigerd', approveRubric($db, $other, $g1, 1) !== null);
check('rubric weghalen → none', saveRubric($db, $as, $g1, null, 1) === null
    && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $as")->fetchColumn() === 'none');
check('criteria nooit aangeraakt', $db->query("SELECT criteria FROM assignments WHERE id = $as")->fetchColumn() === $criteriaBefore);
check('audit opslaan en goedkeuren', auditCount($db, 'ASSIGNMENT_RUBRIC_SAVE') === 2 && auditCount($db, 'ASSIGNMENT_RUBRIC_APPROVE') === 1);

$old = ['instruction' => 'Wie?', 'criteria' => 'Jan'];
foreach (['none', 'draft', 'approved'] as $status) {
    foreach ([['Wie?', 'Jan', false], ['Wie? ', 'Jan', false], ['Wie en waarom?', 'Jan', true], ['Wie?', 'Piet', true], ['Anders', 'Anders', true]] as [$instr, $crit, $changed]) {
        $expected = $status === 'approved' && $changed ? 'draft' : $status;
        check("rubricStatusAfterEdit($status, " . ($changed ? 'gewijzigd' : 'gelijk') . " '$instr'/'$crit') → $expected",
            rubricStatusAfterEdit($old + ['ai_rubric_status' => $status], ['instruction' => $instr, 'criteria' => $crit]) === $expected);
    }
}
$form = ['rubric_kern' => ' Kern ', 'aspect_naam' => ['Dader', '', 'Motief'], 'aspect_verplicht' => ['1', '0', '0'],
         'aspect_onvoldoende' => ['a', '', 'd'], 'aspect_voldoende' => ['b', '', 'e'], 'aspect_goed' => ['c', '', 'f'],
         'rubric_ook_goed' => "de conciërge\r\n\r\nJan", 'rubric_fouten' => '', 'rubric_verduidelijkingen' => 'Motief = waarom'];
$fromForm = rubricFromForm($form);
check('formulier → rubric: lege rij overgeslagen, verplicht als bool', count($fromForm['aspecten']) === 2 && $fromForm['aspecten'][0]['verplicht'] === true && $fromForm['aspecten'][1]['verplicht'] === false);
check('formulier → rubric is geldig en lijsten zonder lege regels', validateRubric($fromForm) === null && normalizeRubric($fromForm)['ook_goed'] === ['de conciërge', 'Jan']);
check('leeg formulier → null', rubricFromForm(['rubric_kern' => '', 'aspect_naam' => [''], 'rubric_ook_goed' => "\n"]) === null);

echo "Opruimen bij verwijderen/leegmaken\n";
$db = freshDb();
$g1 = addGame($db);
$g2 = addGame($db);
addAssignment($db, $g1, 1);
$t1 = addTeam($db, $g1, 'Een');
$t2 = addTeam($db, $g1, 'Twee');
$keep = addTeam($db, $g2, 'Ander');
foreach ([[$t1, $g1], [$t2, $g1], [$keep, $g2]] as [$t, $g]) {
    $db->exec("INSERT INTO ai_team_progress (game_id, team_id, assignment_number, summary) VALUES ($g, $t, 1, 'x')");
    $db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision) VALUES ($g, $t, 1, 1, 'suggest')");
}
deleteTeam($db, $t1);
check('deleteTeam: AI-rijen van dat team weg', (int)$db->query("SELECT (SELECT COUNT(*) FROM ai_team_progress WHERE team_id = $t1) + (SELECT COUNT(*) FROM ai_evaluations WHERE team_id = $t1)")->fetchColumn() === 0);
check('deleteTeam: andere teams houden hun rijen', (int)$db->query("SELECT COUNT(*) FROM ai_evaluations WHERE team_id IN ($t2, $keep)")->fetchColumn() === 2);
resetGame($db, $g1, 1);
check('resetGame: AI-rijen van dit spel weg', (int)$db->query("SELECT (SELECT COUNT(*) FROM ai_team_progress WHERE team_id = $t2) + (SELECT COUNT(*) FROM ai_evaluations WHERE team_id = $t2)")->fetchColumn() === 0);
check('resetGame: ander spel ongemoeid', (int)$db->query("SELECT (SELECT COUNT(*) FROM ai_team_progress WHERE team_id = $keep) + (SELECT COUNT(*) FROM ai_evaluations WHERE team_id = $keep)")->fetchColumn() === 2);

echo "Openstaande taken\n";
$db = freshDb();
$run = addGame($db, 'running');
$paused = addGame($db, 'paused');
$draft = addGame($db, 'draft');
$fin = addGame($db, 'finished');
foreach ([$run, $paused, $draft, $fin] as $g) {
    addAssignment($db, $g, 1, $g === $run ? ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved', 'ai_auto_allowed' => 0] : []);
    addAssignment($db, $g, 2);
}
$asId = (int)$db->query("SELECT id FROM assignments WHERE game_id = $run AND assignment_number = 1")->fetchColumn();
$db->exec("INSERT INTO assignment_ai_dialog (assignment_id, role, message) VALUES ($asId, 'ai', 'Telt de conciërge ook?'), ($asId, 'teacher', 'Ja, de naam hoeft niet.')");
$ok = addTeam($db, $run, 'Wacht op AI', 1, 'reply');
$m1 = addMessage($db, $ok, 1, 'team', 'Was het de tuinman?');
addMessage($db, $ok, 1, 'teacher', 'Nee, kijk naar camera 3.');
addMessage($db, $ok, 1, 'suggestion', 'GEHEIME SUGGESTIE');
addMessage($db, $ok, 1, 'ai', 'Goed bezig.');
$m2 = addMessage($db, $ok, 1, 'team', 'Dan de conciërge!');
addMessage($db, $ok, 2, 'team', 'Bericht van een ander level');
$pausedTeam = addTeam($db, $paused, 'Pauze');
addMessage($db, $pausedTeam, 1, 'team', 'hallo');
$offTeam = addTeam($db, $run, 'Uit', 1, 'off');
addMessage($db, $offTeam, 1, 'team', 'hallo');
foreach ([$draft, $fin] as $g) {
    addMessage($db, addTeam($db, $g, "Team $g"), 1, 'team', 'hallo');
}
$claimed = addTeam($db, $run, 'Geclaimd');
addMessage($db, $claimed, 1, 'team', 'hallo');
claimTeam($db, $claimed, 'agent-x');
$oldClaim = addTeam($db, $run, 'Oude claim');
addMessage($db, $oldClaim, 1, 'team', 'hallo');
$db->exec("UPDATE teams SET ai_processing_by = 'weg', ai_processing_at = datetime('now', '-6 minutes') WHERE id = $oldClaim");
$answered = [];
foreach (['teacher', 'ai', 'suggestion'] as $sender) {
    $answered[$sender] = addTeam($db, $run, "Beantwoord $sender");
    addMessage($db, $answered[$sender], 1, 'team', 'vraag');
    addMessage($db, $answered[$sender], 1, $sender, 'reactie');
}
$evaluated = addTeam($db, $run, 'Al beoordeeld');
$em = addMessage($db, $evaluated, 1, 'team', 'ok');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, decision) VALUES ($run, $evaluated, 1, $em, 'overig', 'ignored')");
$level0 = addTeam($db, $run, 'Level 0', 0);
addMessage($db, $level0, 0, 'team', 'hallo');

$tasks = aiPendingTasks($db);
$ids = array_column($tasks, 'team_id');
check('team met nieuw bericht staat erin', in_array($ok, $ids, true));
check('gepauzeerd spel staat erin', in_array($pausedTeam, $ids, true));
check('ai_mode off niet', !in_array($offTeam, $ids, true));
check('draft- en finished-spellen niet', count(array_intersect($ids, array_map('intval', $db->query("SELECT id FROM teams WHERE game_id IN ($draft, $fin)")->fetchAll(PDO::FETCH_COLUMN)))) === 0);
check('geclaimd (< 5 min) niet, verlopen claim wel', !in_array($claimed, $ids, true) && in_array($oldClaim, $ids, true));
check('al beantwoord door docent, ai of suggestie niet', !array_intersect(array_values($answered), $ids));
check('al beoordeeld bericht niet', !in_array($evaluated, $ids, true));
check('level 0 (geen opdracht) niet', !in_array($level0, $ids, true));
$task = $tasks[array_search($ok, $ids, true)];
check('message_id is het laatste teambericht van dit level', $task['message_id'] === $m2);
check('ai_mode, ai_auto_allowed, rubric en status', $task['ai_mode'] === 'reply' && $task['ai_auto_allowed'] === false && $task['rubric']['kern'] === validRubric()['kern'] && $task['rubric_status'] === 'approved');
check('verduidelijkingen uit de dialoog', $task['clarifications'] === [['role' => 'ai', 'message' => 'Telt de conciërge ook?'], ['role' => 'teacher', 'message' => 'Ja, de naam hoeft niet.']]);
check('messages zonder suggesties, op volgorde, alleen dit level', array_column($task['messages'], 'sender') === ['team', 'teacher', 'ai', 'team']
    && array_column($task['messages'], 'id') === array_values(array_filter(array_column($task['messages'], 'id'), function () { return true; }))
    && strpos(json_encode($task), 'GEHEIME') === false && strpos(json_encode($task), 'ander level') === false);
check('messages hebben id, sender, time en text', array_keys($task['messages'][0]) === ['id', 'sender', 'time', 'text'] && $task['messages'][0]['id'] === $m1);
check('geen e-mail of token in de taak', strpos(json_encode($task), '@school.nl') === false && !isset($task['access_token']));
check('nog geen escalatie of tussenstand', $task['escalation_open'] === false && $task['progress'] === null);
check('autonomous volgt de spelschakelaar', $task['autonomous'] === false);
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, decision, created_at) VALUES
    ($run, $ok, 1, $m1, 'antwoord', 'suggest', datetime('now', '-2 minutes')),
    ($run, $ok, 1, $m1, 'antwoord', 'escalate', datetime('now', '-3 minutes')),
    ($run, $ok, 1, $m1, 'antwoord', 'stale', datetime('now', '-3 minutes')),
    ($run, $ok, 1, $m1, 'antwoord', 'suggest', datetime('now', '-11 minutes')),
    ($run, $ok, 1, $m1, 'vraag', 'reply', datetime('now', '-1 minutes')),
    ($run, $ok, 1, $m1, 'overig', 'ignored', datetime('now', '-1 minutes')),
    ($run, $ok, 2, $m1, 'antwoord', 'suggest', datetime('now', '-1 minutes'))");
$db->exec("INSERT INTO ai_team_progress (game_id, team_id, assignment_number, aspects_json, summary, last_message_id) VALUES ($run, $ok, 1, '[]', 'Dader nog niet', $m1)");
$task = array_values(array_filter(aiPendingTasks($db), function ($t) use ($ok) { return $t['team_id'] === $ok; }))[0];
check('recent_attempts telt antwoorden van 10 min, dit level, zonder stale', $task['recent_attempts'] === 2);
check('recent_questions telt vragen', $task['recent_questions'] === 1);
check('escalation_open en progress', $task['escalation_open'] === true && $task['progress']['summary'] === 'Dader nog niet');

echo "Wachtrij en reactietijd\n";
$db = freshDb();
$g = addGame($db, 'running');
$other = addGame($db, 'running');
addAssignment($db, $g, 1);
addAssignment($db, $other, 1);
check('lege wachtrij', aiQueueStats($db, $g) === ['waiting' => 0, 'oldest_seconds' => null, 'evaluated' => 0, 'avg_response_seconds' => null, 'avg_processing_seconds' => null]);
$a = addTeam($db, $g, 'A');
$ma = addMessage($db, $a, 1, 'team', 'eerste');
$b = addTeam($db, $g, 'B');
$mb = addMessage($db, $b, 1, 'team', 'tweede');
$db->exec("UPDATE team_messages SET created_at = datetime('now', '-300 seconds') WHERE id = $ma");
$db->exec("UPDATE team_messages SET created_at = datetime('now', '-60 seconds') WHERE id = $mb");
$c = addTeam($db, $g, 'C');
addMessage($db, $c, 1, 'team', 'derde');
claimTeam($db, $c, 'agent-1');
addMessage($db, addTeam($db, $other, 'Ander spel'), 1, 'team', 'ander');
$stats = aiQueueStats($db, $g);
check('wachtrij telt ook teams die een agent nu verwerkt, alleen dit spel', $stats['waiting'] === 3);
check('oudste bericht wacht sinds 5 min', $stats['oldest_seconds'] >= 300 && $stats['oldest_seconds'] < 310);
check('limit: alleen de oudste, zonder geclaimde', array_column(aiPendingTasks($db, 1), 'team_id') === [$a] && count(aiPendingTasks($db)) === 3);
// A na 40 s beoordeeld (verwerking 30 s), B na 20 s (10 s); een verouderde en een van ruim een uur geleden tellen niet
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, decision, duration_ms, created_at) VALUES
    ($g, $a, 1, $ma, 'antwoord', 'suggest', 30000, datetime('now', '-260 seconds')),
    ($g, $b, 1, $mb, 'antwoord', 'suggest', 10000, datetime('now', '-40 seconds')),
    ($g, $a, 1, $ma, 'antwoord', 'stale', 99000, datetime('now', '-100 seconds')),
    ($g, $c, 1, $ma, 'antwoord', 'suggest', 99000, datetime('now', '-61 minutes'))");
$stats = aiQueueStats($db, $g);
check('beoordeelde teams uit de wachtrij', $stats['waiting'] === 1);
check('afgelopen uur: aantal, gemiddelde reactie- en verwerkingstijd', $stats['evaluated'] === 2 && $stats['avg_response_seconds'] === 30 && $stats['avg_processing_seconds'] === 20);
check('ander spel heeft eigen cijfers', aiQueueStats($db, $other)['waiting'] === 1 && aiQueueStats($db, $other)['evaluated'] === 0);
check('duur kort weergegeven', formatWaitSeconds(45) === '45 s' && formatWaitSeconds(185) === '3 min' && formatWaitSeconds(3900) === '1 u 5 min' && formatWaitSeconds(7200) === '2 u');

echo "Serverregels\n";
$rank = ['ignored' => 0, 'suggest' => 1, 'reply' => 2, 'level_up' => 3];
$all = 0;
$neverHigher = true;
foreach (['running', 'paused', 'draft', 'finished'] as $status) {
    foreach (AI_MODES as $mode) {
        foreach ([true, false] as $autoAllowed) {
            foreach (['none', 'draft', 'approved'] as $rubricStatus) {
                foreach ([false, true] as $escalation) {
                    $ctx = ['game_status' => $status, 'ai_mode' => $mode, 'ai_auto_allowed' => $autoAllowed, 'rubric_status' => $rubricStatus, 'escalation_open' => $escalation];
                    foreach (['suggest', 'reply', 'level_up', 'escalate', 'ignored'] as $req) {
                        $out = allowedDecision($ctx, $req);
                        $all++;
                        if ($req === 'escalate') {
                            $neverHigher = $neverHigher && $out === 'escalate';
                            continue;
                        }
                        $neverHigher = $neverHigher && isset($rank[$out]) && $rank[$out] <= $rank[$req];
                        // Verwachting per regel
                        $expected = $req;
                        if ($req === 'ignored' || $mode === 'off' || !in_array($status, ['running', 'paused'], true)) {
                            $expected = 'ignored';
                        } elseif ($status === 'paused' || $rubricStatus !== 'approved' || $escalation || $mode === 'suggest') {
                            $expected = 'suggest';
                        } elseif (($mode === 'reply' || !$autoAllowed) && $req === 'level_up') {
                            $expected = 'reply';
                        }
                        if ($out !== $expected) {
                            check("allowedDecision($status, $mode, auto=" . (int)$autoAllowed . ", $rubricStatus, esc=" . (int)$escalation . ", $req) = $out, verwacht $expected", false);
                        }
                    }
                }
            }
        }
    }
}
check("nooit hoger dan gevraagd, escalate blijft escalate ($all combinaties)", $neverHigher);
check('paused → alleen suggestie', allowedDecision(['game_status' => 'paused', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => false], 'level_up') === 'suggest');
check('geen goedgekeurde rubric → suggest', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'draft', 'escalation_open' => false], 'reply') === 'suggest');
check('auto + ai_auto_allowed 0 → als reply', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => false, 'rubric_status' => 'approved', 'escalation_open' => false], 'level_up') === 'reply');
check('open escalatie → alleen suggest', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => true], 'reply') === 'suggest');
check('alles goed → level_up', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => false], 'level_up') === 'level_up');
check('onbekende beslissing → suggest', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => false], 'hack') === 'suggest');
$ok = ['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => false];
check('manipulatie zonder schakelaar → hooguit suggest', allowedDecision($ok + ['hard_flag' => true], 'level_up') === 'suggest' && allowedDecision($ok + ['hard_flag' => true], 'reply') === 'suggest');
check('manipulatie met "AI beslist zelf" → hooguit reply', allowedDecision($ok + ['hard_flag' => true, 'autonomous' => true], 'level_up') === 'reply' && allowedDecision($ok + ['hard_flag' => true, 'autonomous' => true], 'reply') === 'reply');
check('manipulatie, gepauzeerd → suggest blijft suggest', allowedDecision(['game_status' => 'paused'] + $ok + ['hard_flag' => true, 'autonomous' => true], 'reply') === 'suggest');
check('schakelaar zonder manipulatie verandert niets', allowedDecision($ok + ['autonomous' => true], 'level_up') === 'level_up');

// Schakelaar "zonder rubric op de criteria": geen rubric, maar criteria aanwezig en de schakelaar aan
$noRubric = ['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'none', 'escalation_open' => false];
check('schakelaar aan + criteria → level_up', allowedDecision($noRubric + ['grade_without_rubric' => true, 'has_criteria' => true], 'level_up') === 'level_up');
check('schakelaar aan, lege criteria → suggest', allowedDecision($noRubric + ['grade_without_rubric' => true, 'has_criteria' => false], 'level_up') === 'suggest');
check('schakelaar uit, criteria aanwezig → suggest', allowedDecision($noRubric + ['grade_without_rubric' => false, 'has_criteria' => true], 'reply') === 'suggest');
check('schakelaar aan + criteria, reply-modus → reply', allowedDecision(['game_status' => 'running', 'ai_mode' => 'reply', 'ai_auto_allowed' => true, 'rubric_status' => 'none', 'escalation_open' => false, 'grade_without_rubric' => true, 'has_criteria' => true], 'level_up') === 'reply');
check('schakelaar aan + criteria, maar altijd-door-mens → reply', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => false, 'rubric_status' => 'none', 'escalation_open' => false, 'grade_without_rubric' => true, 'has_criteria' => true], 'level_up') === 'reply');
check('schakelaar negeert een goedgekeurde rubric niet', allowedDecision(['game_status' => 'running', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'approved', 'escalation_open' => false, 'grade_without_rubric' => false, 'has_criteria' => false], 'level_up') === 'level_up');
check('schakelaar aan + criteria, gepauzeerd → suggest', allowedDecision(['game_status' => 'paused', 'ai_mode' => 'auto', 'ai_auto_allowed' => true, 'rubric_status' => 'none', 'escalation_open' => false, 'grade_without_rubric' => true, 'has_criteria' => true], 'level_up') === 'suggest');

echo "Tussenstand\n";
$db = freshDb();
$g = addGame($db);
addAssignment($db, $g, 1);
addAssignment($db, $g, 2);
$t = addTeam($db, $g, 'Een');
$u = addTeam($db, $g, 'Twee');
$p1 = addMessage($db, $t, 1, 'team', 'Het was  "Jan", de Conciërge!');
$p2 = addMessage($db, $t, 1, 'team', 'Nee wacht, het was Piet.');
$p3 = addMessage($db, $t, 1, 'team', 'Motief: gokschulden');
$otherLevel = addMessage($db, $t, 2, 'team', 'Motief: wraak');
$otherTeam = addMessage($db, $u, 1, 'team', 'Motief: jaloezie');
$teacherMsg = addMessage($db, $t, 1, 'teacher', 'De dader klopt');
check('citaat genormaliseerd (hoofdletters, witruimte, aanhalingstekens)', quoteInTeamMessage($db, $t, 1, $p1, '“het was jan, de conciërge”'));
check('citaat uit een docentbericht telt niet', !quoteInTeamMessage($db, $t, 1, $teacherMsg, 'De dader klopt'));
updateTeamProgress($db, $t, 1, [
    ['naam' => 'Dader', 'niveau' => 'goed', 'bewijs' => '"het was jan, de conciërge"', 'bericht' => $p1],
    ['naam' => 'Motief', 'niveau' => 'goed', 'bewijs' => 'Hij had een gokschuld van 10.000 euro', 'bericht' => $p3],
], 'Dader genoemd in bericht ' . $p1, $p1);
$progress = getTeamProgress($db, $t, 1);
check('geldig citaat overgenomen', count($progress['aspects']) === 1 && $progress['aspects'][0]['naam'] === 'Dader' && $progress['aspects'][0]['niveau'] === 'goed');
check('verzonnen citaat genegeerd', !in_array('Motief', array_column($progress['aspects'], 'naam'), true));
check('samenvatting en last_message_id opgeslagen', $progress['summary'] === "Dader genoemd in bericht $p1" && $progress['last_message_id'] === $p1);
updateTeamProgress($db, $t, 1, [
    ['naam' => 'Motief', 'niveau' => 'goed', 'bewijs' => 'Motief: wraak', 'bericht' => $otherLevel],
    ['naam' => 'Motief', 'niveau' => 'goed', 'bewijs' => 'Motief: jaloezie', 'bericht' => $otherTeam],
], null, $p2);
$progress = getTeamProgress($db, $t, 1);
check('citaat uit een ander level of team telt niet', !in_array('Motief', array_column($progress['aspects'], 'naam'), true));
check('zonder nieuwe samenvatting blijft de oude', $progress['summary'] === "Dader genoemd in bericht $p1");
updateTeamProgress($db, $t, 1, [
    ['naam' => 'Motief', 'niveau' => 'voldoende', 'bewijs' => 'gokschulden', 'bericht' => $p3],
    ['naam' => 'Dader', 'niveau' => 'onvoldoende', 'bewijs' => '', 'bericht' => 0],
], null, $p3);
$progress = getTeamProgress($db, $t, 1);
check('antwoord in delen: het tweede deel komt erbij, het eerste blijft groen', array_column($progress['aspects'], 'niveau', 'naam') === ['Dader' => 'goed', 'Motief' => 'voldoende']);
updateTeamProgress($db, $t, 1, [['naam' => 'Motief', 'niveau' => 'onvoldoende', 'bewijs' => 'gokschulden', 'bericht' => $p3]], null, $p3);
check('hetzelfde bericht opnieuw beoordeeld: niet omlaag', array_column(getTeamProgress($db, $t, 1)['aspects'], 'niveau', 'naam')['Motief'] === 'voldoende');
updateTeamProgress($db, $t, 1, [['naam' => 'Motief', 'niveau' => 'goed', 'bewijs' => 'motief: gokschulden', 'bericht' => $p3]], null, $p3);
check('hetzelfde bericht opnieuw beoordeeld: wel omhoog', array_column(getTeamProgress($db, $t, 1)['aspects'], 'niveau', 'naam')['Motief'] === 'goed');
updateTeamProgress($db, $t, 1, [['naam' => 'Dader', 'niveau' => 'onvoldoende', 'bewijs' => 'het was Piet', 'bericht' => $p2]], 'Nu Piet', $p2);
$progress = array_column(getTeamProgress($db, $t, 1)['aspects'], null, 'naam');
check('een nieuw, fout antwoord op een groen aspect zet het weer op rood', $progress['Dader']['niveau'] === 'onvoldoende' && $progress['Dader']['bericht'] === $p2 && $progress['Motief']['niveau'] === 'goed');
updateTeamProgress($db, $t, 1, [['naam' => 'Dader', 'niveau' => 'goed', 'bewijs' => 'het was jan', 'bericht' => $p1]], null, $p3);
check('een citaat uit een ouder bericht verandert niets', array_column(getTeamProgress($db, $t, 1)['aspects'], 'niveau', 'naam')['Dader'] === 'onvoldoende');
$p4 = addMessage($db, $t, 1, 'team', 'Toch Jan, de conciërge.');
updateTeamProgress($db, $t, 1, [['naam' => 'Dader', 'niveau' => 'goed', 'bewijs' => 'toch jan', 'bericht' => $p4]], null, $p4);
check('en een nieuw goed antwoord maakt het weer groen', array_column(getTeamProgress($db, $t, 1)['aspects'], 'niveau', 'naam')['Dader'] === 'goed');
check('wissen', clearTeamProgress($db, $t, 1, 5) && getTeamProgress($db, $t, 1) === null && auditCount($db, 'AI_PROGRESS_CLEAR') === 1);

echo "AI annuleren\n";
[$db, $game, $team, $msg] = evalSetup('reply');
check('geclaimd team: de AI is bezig', aiActivity($db, $team) === 'processing');
releaseTeam($db, $team, 'agent-1');
check('niet geclaimd: in de wachtrij', aiActivity($db, $team) === 'queued');
claimTeam($db, $team, 'agent-1');
check('annuleren lukt, met auditregel', cancelAiTask($db, $team, 7) && auditCount($db, 'AI_CANCEL') === 1);
check('daarna niets meer: niet in de wachtrij, claim weg', aiActivity($db, $team) === null && !in_array($team, array_column(aiPendingTasks($db), 'team_id'), true)
    && $db->query("SELECT ai_processing_by FROM teams WHERE id = $team")->fetchColumn() === null);
check('een agent die nog bezig is kan niet opnieuw claimen', !claimTeam($db, $team, 'agent-1'));
check('indienen zonder claim → 409, team krijgt niets', submitEvaluation($db, payload($team, $msg))['status'] === 409 && messageCount($db, $team, 'ai') === 0);
check('nogmaals annuleren: niets te annuleren', !cancelAiTask($db, $team, 7));
$db->exec("UPDATE teams SET ai_processing_by = 'agent-1', ai_processing_at = datetime('now') WHERE id = $team");
$r = submitEvaluation($db, payload($team, $msg));
check('ook met claim: een geannuleerd bericht is verouderd', $r['decision'] === 'stale' && messageCount($db, $team, 'ai') === 0 && teamLevel($db, $team) === 1);
$next = addMessage($db, $team, 1, 'team', 'En het motief: gokschulden.');
check('een nieuw teambericht gaat weer naar de AI', aiActivity($db, $team) === 'queued' && claimTeam($db, $team, 'agent-1')
    && array_column(aiPendingTasks($db), 'message_id') === []);
releaseTeam($db, $team, 'agent-1');
check('en staat weer in de wachtrij', array_column(aiPendingTasks($db), 'message_id') === [$next]);
addMessage($db, $team, 1, 'teacher', 'Ik kijk even mee.');
check('na een antwoord van de operator wacht er niets', aiActivity($db, $team) === null && !cancelAiTask($db, $team, 7));
$db->exec("UPDATE teams SET ai_mode = 'off' WHERE id = $team");
addMessage($db, $team, 1, 'team', 'Hallo?');
check('AI uit: geen activiteit', aiActivity($db, $team) === null);

echo "submitEvaluation\n";
[$db, $game, $team, $msg] = evalSetup('suggest');
$r = submitEvaluation($db, payload($team, $msg, ['agent_id' => 'agent-2']));
check('claim van een andere agent → 409', $r['status'] === 409 && (int)$db->query("SELECT COUNT(*) FROM ai_evaluations")->fetchColumn() === 0);
check('ongeldige payload → 400', submitEvaluation($db, payload($team, $msg, ['intent' => 'hack']))['status'] === 400
    && submitEvaluation($db, payload($team, $msg, ['verdict' => 'super']))['status'] === 400
    && submitEvaluation($db, ['agent_id' => 'agent-1'])['status'] === 400);
check('onbekend team → 404', submitEvaluation($db, payload(999, $msg))['status'] === 404);
$r = submitEvaluation($db, payload($team, $msg));
check('suggest-modus: level_up gevraagd → suggest', $r['status'] === 200 && $r['decision'] === 'suggest' && teamLevel($db, $team) === 1);
$sugg = $db->query("SELECT * FROM team_messages WHERE sender = 'suggestion'")->fetch(PDO::FETCH_ASSOC);
check('suggestie heeft ai_evaluation_id', (int)$sugg['ai_evaluation_id'] === $r['evaluation_id'] && (int)$sugg['is_read'] === 0);
check('suggestie in vaste opmaak', strpos($sugg['message'], 'Intentie: antwoord') !== false && strpos($sugg['message'], 'Oordeel: goed → level-up-advies') !== false
    && strpos($sugg['message'], 'Reden: Dader en motief goed.') !== false && strpos($sugg['message'], "Voorgestelde reactie:\nUitstekend speurwerk!") !== false);
check('team daarna vrijgegeven', $db->query("SELECT ai_processing_by FROM teams WHERE id = $team")->fetchColumn() === null);
$eval = findEvaluationInGame($db, $r['evaluation_id'], $game);
check('beoordeling opgeslagen met modellen, duur en agent-json', $eval['models'] === 'gpt-oss:20b-cloud, gpt-oss:120b-cloud' && (int)$eval['duration_ms'] === 1234
    && json_decode($eval['intent_json'], true)['thinking'] === 'denk' && $eval['team_name'] === 'Speurders' && $eval['verdict'] === 'goed');
check('tussenstand bijgewerkt', getTeamProgress($db, $team, 1)['aspects'][0]['naam'] === 'Dader');
$audit = $db->query("SELECT * FROM audit_logs WHERE event_type = 'AI_SUGGEST'")->fetch(PDO::FETCH_ASSOC);
check('auditregel AI_SUGGEST met user_id NULL, agent en model', $audit && $audit['user_id'] === null && strpos($audit['description'], 'agent-1') !== false && strpos($audit['description'], 'gpt-oss:20b-cloud') !== false);
$tokens = $db->query("SELECT access_token FROM teams")->fetchAll(PDO::FETCH_COLUMN);
$auditText = implode(' ', $db->query("SELECT description FROM audit_logs")->fetchAll(PDO::FETCH_COLUMN));
check('audit bevat geen teamtekst, feedback of tokens', strpos($auditText, 'conciërge') === false && strpos($auditText, 'Uitstekend') === false
    && strpos($auditText, $tokens[0]) === false);
check('tweede inzending zonder claim → 409', submitEvaluation($db, payload($team, $msg))['status'] === 409);

[$db, $game, $team, $msg] = evalSetup('auto');
$newer = addMessage($db, $team, 1, 'team', 'En nog iets');
$r = submitEvaluation($db, payload($team, $msg));
check('stale (nieuwer teambericht): alleen opslaan', $r['decision'] === 'stale' && teamLevel($db, $team) === 1 && messageCount($db, $team, 'suggestion') === 0
    && messageCount($db, $team, 'ai') === 0 && getTeamProgress($db, $team, 1) === null && auditCount($db, 'AI_LEVEL_UP') === 0);
check('stale: beoordeling bewaard als stale en team vrij', $db->query("SELECT decision FROM ai_evaluations")->fetchColumn() === 'stale'
    && $db->query("SELECT ai_processing_by FROM teams WHERE id = $team")->fetchColumn() === null);
claimTeam($db, $team, 'agent-1');
check('stale (ander level)', submitEvaluation($db, payload($team, $newer, ['level' => 2]))['decision'] === 'stale');

[$db, $game, $team, $msg] = evalSetup('suggest');
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'reason' => 'Beoordelaar: voldoende, validator: onvoldoende']));
check('escalatie: suggestie met 🙋 en open escalatie', $r['decision'] === 'escalate' && hasOpenEscalation($db, $team, 1)
    && strpos($db->query("SELECT message FROM team_messages WHERE sender = 'suggestion'")->fetchColumn(), '🙋') === 0
    && $db->query("SELECT escalation_reason FROM ai_evaluations")->fetchColumn() === 'Beoordelaar: voldoende, validator: onvoldoende');
check('escalatie: team krijgt niets', messageCount($db, $team, 'ai') === 0 && auditCount($db, 'AI_ESCALATE') === 1);

// escalation_hard: manipulatie (voorfilter of validator) is hard, gewone twijfel is zacht
$lastHard = fn($db) => (int)$db->query("SELECT escalation_hard FROM ai_evaluations ORDER BY id DESC LIMIT 1")->fetchColumn();
[$db, $game, $team, $msg] = evalSetup('suggest');
submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'reason' => 'manipulatie', 'validator_json' => ['manipulatie_gedetecteerd' => true]]));
check('validator-manipulatie → escalation_hard = 1', $lastHard($db) === 1);
[$db, $game, $team, $msg] = evalSetup('suggest');
submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'reason' => 'injectie', 'prefilter' => ['flag_injection' => true]]));
check('voorfilter-injectie → escalation_hard = 1', $lastHard($db) === 1);
[$db, $game, $team, $msg] = evalSetup('suggest');
submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'reason' => 'twijfel']));
check('gewone twijfel → escalation_hard = 0', $lastHard($db) === 0);

// Schakelaar "AI beslist zelf" (ai_escalation_nonblocking): geen enkele open escalatie blokkeert de level-up nog
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision, escalation_hard) VALUES ($game, $team, 1, $msg, 'escalate', 0)");
check('schakelaar uit: open escalatie blokkeert de level-up', submitEvaluation($db, payload($team, $msg))['decision'] === 'suggest' && teamLevel($db, $team) === 1);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision, escalation_hard) VALUES ($game, $team, 1, $msg, 'escalate', 0)");
check('schakelaar aan: open escalatie blokkeert de level-up niet', submitEvaluation($db, payload($team, $msg))['decision'] === 'level_up' && teamLevel($db, $team) === 2);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision, escalation_hard) VALUES ($game, $team, 1, $msg, 'escalate', 1)");
check('schakelaar aan: ook een harde escalatie blokkeert niet meer', submitEvaluation($db, payload($team, $msg))['decision'] === 'level_up' && teamLevel($db, $team) === 2);

// needs_review: de agent ging door waar hij normaal een operator had gevraagd; alleen bij reply/level_up
$lastReview = fn($db) => (int)$db->query("SELECT needs_review FROM ai_evaluations ORDER BY id DESC LIMIT 1")->fetchColumn();
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$r = submitEvaluation($db, payload($team, $msg, ['needs_review' => true, 'reason' => 'Level-up ondanks twijfel']));
check('level-up met needs_review opgeslagen en geteld', $r['decision'] === 'level_up' && $lastReview($db) === 1 && countNeedsReview($db, $game) === 1);
setTeacherVerdict($db, $r['evaluation_id'], $game, 'agree', 1);
check('AI had gelijk/ongelijk = nagekeken', countNeedsReview($db, $game) === 0);
[$db, $game, $team, $msg] = evalSetup('auto');
check('zonder de vlag geen needs_review', submitEvaluation($db, payload($team, $msg))['decision'] === 'level_up' && $lastReview($db) === 0);
[$db, $game, $team, $msg] = evalSetup('suggest');
submitEvaluation($db, payload($team, $msg, ['decision' => 'suggest', 'needs_review' => true]));
check('een suggestie krijgt geen needs_review (die ziet de operator toch)', $lastReview($db) === 0 && countNeedsReview($db, $game) === 0);

// AI-fout: los bewaard en geteld tot de operator hem zag, ook als het team met "AI beslist zelf" alleen een melding kreeg
$lastError = fn($db) => $db->query("SELECT ai_error FROM ai_evaluations ORDER BY id DESC LIMIT 1")->fetchColumn();
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'reply', 'verdict' => null, 'reply_text' => 'Er ging iets mis, stuur het nog eens.',
    'needs_review' => true, 'reason' => 'AI-fout: HTTP 503', 'error' => 'HTTP 503']));
check('AI-fout met schakelaar aan: reply, fout bewaard en geteld voor de operator', $r['decision'] === 'reply' && $lastError($db) === 'HTTP 503' && countAiErrors($db, $game) === 1 && teamLevel($db, $team) === 1);
setTeacherVerdict($db, $r['evaluation_id'], $game, 'agree', 1);
check('AI-fout gezien (AI had gelijk/ongelijk) → niet meer geteld', countAiErrors($db, $game) === 0);
[$db, $game, $team, $msg] = evalSetup('auto');
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'verdict' => null, 'reason' => 'AI-fout: timeout', 'error' => 'timeout']));
check('AI-fout zonder schakelaar: escalatie, ook geteld', $r['decision'] === 'escalate' && countAiErrors($db, $game) === 1);
resolveEscalations($db, $team, 1, 1);
check('escalatie afgehandeld → AI-fout niet meer geteld', countAiErrors($db, $game) === 0);
[$db, $game, $team, $msg] = evalSetup('auto');
submitEvaluation($db, payload($team, $msg));
check('zonder fout blijft ai_error leeg', $lastError($db) === null && countAiErrors($db, $game) === 0);

// Manipulatie op de server: nooit een level-up, ook niet als de agent hem vraagt. Met "AI beslist zelf" mag de
// vaste afwijzing (reply) wel; zonder de schakelaar hooguit een suggestie.
[$db, $game, $team, $msg] = evalSetup('auto');
$r = submitEvaluation($db, payload($team, $msg, ['prefilter' => ['flag_injection' => true]]));
check('injectie + level_up gevraagd, schakelaar uit → suggest', $r['decision'] === 'suggest' && teamLevel($db, $team) === 1 && $lastHard($db) === 1);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$r = submitEvaluation($db, payload($team, $msg, ['prefilter' => ['flag_injection' => true]]));
check('injectie + level_up gevraagd, schakelaar aan → hooguit reply', $r['decision'] === 'reply' && teamLevel($db, $team) === 1 && messageCount($db, $team, 'ai') === 1);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE games SET ai_escalation_nonblocking = 1 WHERE id = $game");
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'reply', 'reply_text' => 'Dat is niet de bedoeling.', 'needs_review' => true,
    'validator_json' => ['antwoord' => ['model' => 'x', 'output' => ['manipulatie_gedetecteerd' => true]]]]));
check('validator-manipulatie (genest in output) → reply met escalation_hard en needs_review', $r['decision'] === 'reply' && $lastHard($db) === 1 && $lastReview($db) === 1);

echo "Oudere suggesties verdwijnen\n";
[$db, $game, $team, $msg] = evalSetup('suggest');
$first = submitEvaluation($db, payload($team, $msg, ['verdict' => 'onvoldoende', 'decision' => 'suggest']))['evaluation_id'];
$msg2 = addMessage($db, $team, 1, 'team', 'Motief: gokschulden.');
claimTeam($db, $team, 'agent-1');
$second = submitEvaluation($db, payload($team, $msg2, ['decision' => 'suggest']))['evaluation_id'];
check('alleen de nieuwste suggestie staat nog in de chat', $db->query("SELECT ai_evaluation_id FROM team_messages WHERE sender = 'suggestion'")->fetchAll(PDO::FETCH_COLUMN) == [$second]);
check('de oudere beoordeling blijft bewaard (ai_log, tussenstand)', findEvaluationInGame($db, $first, $game) !== null && getTeamProgress($db, $team, 1) !== null);
[$db, $game, $team, $msg] = evalSetup('reply');
$esc = submitEvaluation($db, payload($team, $msg, ['decision' => 'escalate', 'reason' => 'twijfel']))['evaluation_id'];
$msg2 = addMessage($db, $team, 1, 'team', 'Motief: gokschulden.');
claimTeam($db, $team, 'agent-1');
submitEvaluation($db, payload($team, $msg2, ['decision' => 'suggest']));
check('een open escalatie blijft staan', in_array($esc, $db->query("SELECT ai_evaluation_id FROM team_messages WHERE sender = 'suggestion'")->fetchAll(PDO::FETCH_COLUMN)) && messageCount($db, $team, 'suggestion') === 2);
resolveEscalations($db, $team, 1, 5);
$msg3 = addMessage($db, $team, 1, 'team', 'En nu?');
claimTeam($db, $team, 'agent-1');
submitEvaluation($db, payload($team, $msg3, ['verdict' => 'onvoldoende', 'decision' => 'reply', 'reply_text' => 'Nog niet.']));
$msg4 = addMessage($db, $team, 1, 'team', 'En nu dan?');
claimTeam($db, $team, 'agent-1');
submitEvaluation($db, payload($team, $msg4, ['verdict' => 'onvoldoende', 'decision' => 'reply', 'reply_text' => 'Nog steeds niet.']));
check('een AI-reactie aan het team ruimt afgehandelde suggesties op; AI-berichten aan het team blijven', messageCount($db, $team, 'suggestion') === 0 && messageCount($db, $team, 'ai') === 2);

[$db, $game, $team, $msg] = evalSetup('suggest');
$r = submitEvaluation($db, payload($team, $msg, ['intent' => 'overig', 'decision' => 'ignored', 'verdict' => null]));
check('overig/ignored: opgeslagen, geen bericht, team vrij', $r['decision'] === 'ignored' && messageCount($db, $team, 'suggestion') === 0
    && $db->query("SELECT ai_processing_by FROM teams WHERE id = $team")->fetchColumn() === null);
check('overig: daarna niet opnieuw in get_pending', !in_array($team, array_column(aiPendingTasks($db), 'team_id'), true));
$db->exec("UPDATE ai_evaluations SET decision = 'stale'");
check('een verouderde beoordeling blokkeert het bericht niet (bijv. na level terug)', in_array($team, array_column(aiPendingTasks($db), 'team_id'), true));

// reply
[$db, $game, $team, $msg] = evalSetup('reply');
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'reply', 'verdict' => 'onvoldoende', 'reply_text' => 'Kijk nog eens naar het motief.']));
check('reply + goedgekeurde rubric → ai-bericht', $r['decision'] === 'reply' && $db->query("SELECT message FROM team_messages WHERE sender = 'ai'")->fetchColumn() === 'Kijk nog eens naar het motief.');
check('reply onvoldoende: geen level-up-advies', messageCount($db, $team, 'suggestion') === 0 && auditCount($db, 'AI_REPLY') === 1);
[$db, $game, $team, $msg] = evalSetup('reply');
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'reply']));
check('reply voldoende/goed: ai-bericht + level-up-advies voor de docent', $r['decision'] === 'reply' && messageCount($db, $team, 'ai') === 1 && messageCount($db, $team, 'suggestion') === 1
    && strpos($db->query("SELECT message FROM team_messages WHERE sender = 'suggestion'")->fetchColumn(), 'level-up-advies') !== false && teamLevel($db, $team) === 1);
[$db, $game, $team, $msg] = evalSetup('reply');
$r = submitEvaluation($db, payload($team, $msg, ['decision' => 'level_up']));
check('reply-modus: level_up → advies, geen level-up', $r['decision'] === 'reply' && teamLevel($db, $team) === 1);
[$db, $game, $team, $msg] = evalSetup('reply', ['ai_rubric_status' => 'draft']);
check('reply zonder goedgekeurde rubric → alleen suggestie', submitEvaluation($db, payload($team, $msg, ['decision' => 'reply']))['decision'] === 'suggest' && messageCount($db, $team, 'ai') === 0);
[$db, $game, $team, $msg] = evalSetup('reply', [], 'paused');
check('reply bij paused → alleen suggestie', submitEvaluation($db, payload($team, $msg, ['decision' => 'reply']))['decision'] === 'suggest' && messageCount($db, $team, 'ai') === 0);
[$db, $game, $team, $msg] = evalSetup('reply');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision) VALUES ($game, $team, 1, 1, 'escalate')");
check('reply bij open escalatie → alleen suggestie', submitEvaluation($db, payload($team, $msg, ['decision' => 'reply']))['decision'] === 'suggest' && messageCount($db, $team, 'ai') === 0);
[$db, $game, $team, $msg] = evalSetup('reply');
check('reply zonder tekst → suggestie', submitEvaluation($db, payload($team, $msg, ['decision' => 'reply', 'reply_text' => '  ']))['decision'] === 'suggest');
[$db, $game, $team, $msg] = evalSetup('auto');
$r = submitEvaluation($db, payload($team, $msg, ['intent' => 'vraag', 'decision' => 'level_up', 'verdict' => 'goed', 'reply_text' => 'Met motief bedoelen we waarom.']));
check('vraag levert nooit level-up of oordeel', $r['decision'] === 'reply' && teamLevel($db, $team) === 1 && $db->query("SELECT verdict FROM ai_evaluations")->fetchColumn() === null);

// level_up
[$db, $game, $team, $msg] = evalSetup('auto');
$r = submitEvaluation($db, payload($team, $msg));
check('auto + goedgekeurde rubric + running → level +1', $r['decision'] === 'level_up' && teamLevel($db, $team) === 2);
check('archief van level 1', (int)$db->query("SELECT COUNT(*) FROM completed_assignments WHERE team_id = $team AND assignment_number = 1")->fetchColumn() === 1);
check('ai-bericht met feedback op het nieuwe level', $db->query("SELECT assignment_number || ':' || message FROM team_messages WHERE sender = 'ai'")->fetchColumn() === '2:Uitstekend speurwerk!');
$audit = $db->query("SELECT * FROM audit_logs WHERE event_type = 'AI_LEVEL_UP'")->fetch(PDO::FETCH_ASSOC);
check('audit AI_LEVEL_UP met agent en model, user_id NULL', $audit && $audit['user_id'] === null && strpos($audit['description'], 'agent-1') !== false && strpos($audit['description'], 'gpt-oss') !== false);
check('TEAM_LEVEL_UP door de AI zonder user_id', $db->query("SELECT user_id FROM audit_logs WHERE event_type = 'TEAM_LEVEL_UP'")->fetchColumn() === null);
claimTeam($db, $team, 'agent-1');
$r = submitEvaluation($db, payload($team, $msg));
check('twee keer dezelfde payload → maar één level-up', $r['decision'] === 'stale' && teamLevel($db, $team) === 2 && auditCount($db, 'AI_LEVEL_UP') === 1);
[$db, $game, $team, $msg] = evalSetup('auto', ['ai_auto_allowed' => 0]);
check('auto + ai_auto_allowed 0 → reply', submitEvaluation($db, payload($team, $msg))['decision'] === 'reply' && teamLevel($db, $team) === 1 && messageCount($db, $team, 'ai') === 1);
[$db, $game, $team, $msg] = evalSetup('auto', [], 'paused');
check('auto bij paused → suggestie', submitEvaluation($db, payload($team, $msg))['decision'] === 'suggest' && teamLevel($db, $team) === 1);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision) VALUES ($game, $team, 1, 1, 'escalate')");
check('auto bij open escalatie → suggestie', submitEvaluation($db, payload($team, $msg))['decision'] === 'suggest' && teamLevel($db, $team) === 1);
[$db, $game, $team, $msg] = evalSetup('auto');
$db->exec("UPDATE teams SET current_level = 2 WHERE id = $team");
claimTeam($db, $team, 'agent-1');
check('auto, maar stale → niets', submitEvaluation($db, payload($team, $msg))['decision'] === 'stale' && teamLevel($db, $team) === 2);

echo "Escalaties afhandelen\n";
function escalationSetup(): array {
    $db = freshDb();
    $g = addGame($db);
    addAssignment($db, $g, 1);
    addAssignment($db, $g, 2);
    $t = addTeam($db, $g, 'Een', 1);
    $o = addTeam($db, $g, 'Ander', 1);
    addMessage($db, $t, 1, 'team', 'antwoord');
    foreach ([$t, $o] as $team) {
        $db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, decision) VALUES ($g, $team, 1, 1, 'escalate')");
    }
    return [$db, $g, $t, $o];
}
[$db, $g, $t, $o] = escalationSetup();
check('twee teams met een open escalatie', countOpenEscalations($db, $g) === 2 && openEscalationsByTeam($db, $g) === [$t => 1, $o => 1]);
check('docentantwoord (resolveEscalations) sluit de escalatie', resolveEscalations($db, $t, 1, 7) === 1 && !hasOpenEscalation($db, $t, 1));
$row = $db->query("SELECT * FROM ai_evaluations WHERE team_id = $t")->fetch(PDO::FETCH_ASSOC);
check('resolved_by en resolved_at gevuld', (int)$row['resolved_by'] === 7 && $row['resolved_at'] !== null);
check('escalatie van een ander team blijft open', hasOpenEscalation($db, $o, 1) && countOpenEscalations($db, $g) === 1);
[$db, $g, $t, $o] = escalationSetup();
levelUp($db, $t, 7);
check('levelUp() sluit de escalatie', !hasOpenEscalation($db, $t, 1) && $db->query("SELECT resolved_by FROM ai_evaluations WHERE team_id = $t")->fetchColumn() == 7 && hasOpenEscalation($db, $o, 1));
[$db, $g, $t, $o] = escalationSetup();
$db->exec("UPDATE teams SET current_level = 2 WHERE id = $t");
$db->exec("UPDATE ai_evaluations SET assignment_number = 2 WHERE team_id = $t");
levelDown($db, $t, 7);
check('levelDown() sluit de escalatie van het verlaten level', !hasOpenEscalation($db, $t, 2) && $db->query("SELECT resolved_at FROM ai_evaluations WHERE team_id = $t")->fetchColumn() !== null && hasOpenEscalation($db, $o, 1));
[$db, $g, $t, $o] = escalationSetup();
resolveEscalations($db, $t, 1, 7, 'agree');
check('escalatieknop vult teacher_verdict', $db->query("SELECT teacher_verdict FROM ai_evaluations WHERE team_id = $t")->fetchColumn() === 'agree' && hasOpenEscalation($db, $o, 1));
$id = (int)$db->query("SELECT id FROM ai_evaluations WHERE team_id = $o")->fetchColumn();
$g2 = addGame($db);
check('teacher_verdict alleen binnen het eigen spel', !setTeacherVerdict($db, $id, $g2, 'agree', 1) && setTeacherVerdict($db, $id, $g, 'disagree', 1)
    && $db->query("SELECT teacher_verdict FROM ai_evaluations WHERE id = $id")->fetchColumn() === 'disagree' && !setTeacherVerdict($db, $id, $g, 'misschien', 1));

// aiEscalationBlocks(): met "AI beslist zelf" blokkeert niets meer, ook geen harde escalatie
[$db, $g, $t, $o] = escalationSetup();
$db->exec("UPDATE ai_evaluations SET escalation_hard = 1 WHERE team_id = $o");   // $o = manipulatie (hard), $t = zacht
check('schakelaar uit: zowel zacht als hard blokkeert', aiEscalationBlocks($db, $t, 1, false) && aiEscalationBlocks($db, $o, 1, false));
check('schakelaar aan: niets blokkeert', !aiEscalationBlocks($db, $t, 1, true) && !aiEscalationBlocks($db, $o, 1, true));
check('zonder open escalatie nooit geblokkeerd', !aiEscalationBlocks($db, addTeam($db, $g, 'Schoon', 1), 1, false));
resolveEscalations($db, $o, 1, 7);
check('afgehandelde escalatie blokkeert niet meer', !aiEscalationBlocks($db, $o, 1, false));

echo "Opdracht-assistent\n";
$db = freshDb();
$g = addGame($db, 'draft');
$g2 = addGame($db, 'draft');
$as = addAssignment($db, $g, 1);
$empty = addAssignment($db, $g, 2, ['criteria' => '']);
$foreign = addAssignment($db, $g2, 1);
$criteria = $db->query("SELECT criteria FROM assignments WHERE id = $as")->fetchColumn();
$status = function () use ($db, $as) { return $db->query("SELECT ai_design_status FROM assignments WHERE id = $as")->fetchColumn(); };
check('zonder criteria geen aanvraag', requestDesign($db, $empty, $g, 1) !== null && $db->query("SELECT ai_design_status FROM assignments WHERE id = $empty")->fetchColumn() === 'idle');
check('opdracht van een ander spel geweigerd', requestDesign($db, $foreign, $g, 1) !== null);
check('aanvraag → pending', requestDesign($db, $as, $g, 1) === null && $status() === 'pending' && auditCount($db, 'ASSIGNMENT_AI_REQUEST') === 1);
check('dubbele aanvraag geweigerd', requestDesign($db, $as, $g, 1) !== null);
$jobs = pendingDesignJobs($db);
check('pendingDesignJobs geeft de opdracht met ronde 1', count($jobs) === 1 && $jobs[0]['assignment_id'] === $as && $jobs[0]['round'] === 1 && $jobs[0]['criteria'] === $criteria);
check('claim lukt', claimDesign($db, $as, 'agent-1'));
check('tweede agent krijgt de claim niet', !claimDesign($db, $as, 'agent-2') && pendingDesignJobs($db) === []);
check('submit door een andere agent → 409', submitDesign($db, ['agent_id' => 'agent-2', 'assignment_id' => $as, 'questions' => ['Vraag?']])['status'] === 409);
check('zes vragen → 400', submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'questions' => ['1', '2', '3', '4', '5', '6']])['status'] === 400);
check('ongeldige rubric geweigerd, status blijft pending', submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'rubric' => ['kern' => 'x', 'aspecten' => []]])['status'] === 400 && $status() === 'pending');
$r = submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'questions' => ['Telt "de conciërge" ook?', 'Staat de naam in de bijlage?']]);
check('vragen → dialoog en status questions', $r['status'] === 200 && $status() === 'questions'
    && assignmentDialog($db, $as)[0]['message'] === "1. Telt \"de conciërge\" ook?\n2. Staat de naam in de bijlage?" && assignmentDialog($db, $as)[0]['role'] === 'ai');
check('claim vrijgegeven', $db->query("SELECT ai_processing_by FROM assignments WHERE id = $as")->fetchColumn() === null);
check('antwoord zonder tekst geweigerd', addTeacherAnswer($db, $as, $g, '  ', 1) !== null);
check('antwoord → pending', addTeacherAnswer($db, $as, $g, 'Ja, de naam hoeft niet.', 1) === null && $status() === 'pending' && assignmentDialog($db, $as)[1]['role'] === 'teacher');
check('antwoord als de AI niet wacht geweigerd', addTeacherAnswer($db, $as, $g, 'Nog iets', 1) !== null);
foreach ([2, 3] as $round) {
    claimDesign($db, $as, 'agent-1');
    submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'questions' => ["Vraag ronde $round?"]]);
    addTeacherAnswer($db, $as, $g, "Antwoord ronde $round", 1);
}
check('na 3 rondes: ronde 4 in de taak', pendingDesignJobs($db)[0]['round'] === 4);
claimDesign($db, $as, 'agent-1');
check('ronde 4 met vragen geweigerd', submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'questions' => ['Nog een vraag?']])['status'] === 400 && $status() === 'pending');
$r = submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'rubric' => validRubric()]);
$row = $db->query("SELECT * FROM assignments WHERE id = $as")->fetch(PDO::FETCH_ASSOC);
check('rubric → concept en idle', $r['status'] === 200 && $row['ai_rubric_status'] === 'draft' && $row['ai_design_status'] === 'idle' && decodeRubric($row['ai_rubric'])['kern'] === validRubric()['kern']);
check('criteria ongewijzigd', $row['criteria'] === $criteria);
check('opnieuw aanvragen begint bij ronde 1', requestDesign($db, $as, $g, 1) === null && pendingDesignJobs($db)[0]['round'] === 1);
claimDesign($db, $as, 'agent-1');
check('fout → failed', submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'error' => 'LLM onbereikbaar'])['status'] === 200 && $status() === 'failed');
check('na failed opnieuw aanvragen kan', requestDesign($db, $as, $g, 1) === null);

// Bulk: alle opdrachten zonder rubric in één keer naar de opdracht-assistent
$gb = addGame($db, 'draft');
$needs1 = addAssignment($db, $gb, 1);                                   // none + idle + criteria → in de wachtrij
$needs2 = addAssignment($db, $gb, 2);                                   // idem
$approved = addAssignment($db, $gb, 3, ['ai_rubric_status' => 'approved']);
$draft = addAssignment($db, $gb, 4, ['ai_rubric_status' => 'draft']);
$noCrit = addAssignment($db, $gb, 5, ['criteria' => '']);
$failed = addAssignment($db, $gb, 6);
$db->exec("UPDATE assignments SET ai_design_status = 'failed' WHERE id = $failed");  // failed telt ook als kandidaat
$busy = addAssignment($db, $gb, 7);
$db->exec("UPDATE assignments SET ai_design_status = 'pending' WHERE id = $busy");
$other = addAssignment($db, $g, 8);                                     // ander spel: blijft onaangeroerd
$c = requestDesignAll($db, $gb, 1);
check('bulk telt de categorieën', $c === ['queued' => 3, 'busy' => 1, 'approved' => 1, 'has_draft' => 1, 'no_criteria' => 1]);
$designOf = fn($id) => $db->query("SELECT ai_design_status FROM assignments WHERE id = $id")->fetchColumn();
check('kandidaten (none/failed + criteria) → pending', $designOf($needs1) === 'pending' && $designOf($needs2) === 'pending' && $designOf($failed) === 'pending');
check('AI-klaar, concept, zonder criteria blijven met rust', $designOf($approved) === 'idle' && $db->query("SELECT ai_rubric_status FROM assignments WHERE id = $draft")->fetchColumn() === 'draft' && $designOf($noCrit) === 'idle');
check('al bezige opdracht blijft pending (ronde niet gereset)', $designOf($busy) === 'pending');
check('opdracht in een ander spel onaangeroerd', $designOf($other) === 'idle');
check('bulk-audit ASSIGNMENT_AI_REQUEST_ALL', auditCount($db, 'ASSIGNMENT_AI_REQUEST_ALL') === 1);
check('niets te doen → geen audit erbij', requestDesignAll($db, $gb, 1) === ['queued' => 0, 'busy' => 4, 'approved' => 1, 'has_draft' => 1, 'no_criteria' => 1]
    && auditCount($db, 'ASSIGNMENT_AI_REQUEST_ALL') === 1);

echo "Heartbeat en agentstatus\n";
$db = freshDb();
check('geen agent → inactive', aiAgentStatus($db) === ['status' => 'inactive', 'count' => 0]);
recordHeartbeat($db, 'agent-1', false);
check('agent zonder werkend model → model_down', aiAgentStatus($db) === ['status' => 'model_down', 'count' => 1]);
recordHeartbeat($db, 'agent-2', true);
check('één agent met werkend model → active', aiAgentStatus($db) === ['status' => 'active', 'count' => 2]);
recordHeartbeat($db, 'agent-2', false);
check('heartbeat werkt model_ok bij (geen dubbele rij)', aiAgentStatus($db) === ['status' => 'model_down', 'count' => 2]);

echo "AI-replay\n";
$db = freshDb();
$game = addGame($db, 'finished');
$other = addGame($db, 'running');
$gameRow = ['id' => $game, 'name' => 'Spel finished'];
addAssignment($db, $game, 1, ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved']);
$asId = addAssignment($db, $game, 2);
$db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message) VALUES (?, 'teacher', 'De naam hoeft niet.')")->execute([$asId]);
$t1 = addTeam($db, $game, 'Tijgers', 2);
$t2 = addTeam($db, $game, 'Leeuwen', 1);
$foreign = addTeam($db, $other, 'Elders', 1);
check('replay zonder teams van dit spel → foutmelding', is_string(enqueueAiReplay($db, $gameRow, [$foreign], false, 5)));
$many = [];
for ($i = 0; $i <= AI_REPLAY_MAX_TEAMS; $i++) {
    $many[] = addTeam($db, $game, "Extra $i", 1);
}
check('meer dan ' . AI_REPLAY_MAX_TEAMS . ' teams → foutmelding', is_string(enqueueAiReplay($db, $gameRow, $many, false, 5)));
$jobId = enqueueAiReplay($db, $gameRow, [$t1, $foreign, $t2], true, 5);
check('replay in de wachtrij met alleen teams van dit spel, met audit', is_int($jobId)
    && jobParams($db->query("SELECT * FROM worker_jobs WHERE id = $jobId")->fetch(PDO::FETCH_ASSOC)) === ['game_id' => $game, 'team_ids' => [$t1, $t2], 'new_rubric' => true]
    && auditCount($db, 'AI_REPLAY_CREATE') === 1);

$m1 = addMessage($db, $t1, 1, 'team', 'Het was Jan.');
addMessage($db, $t1, 1, 'suggestion', 'GEHEIME SUGGESTIE');
$m2 = addMessage($db, $t1, 1, 'teacher', 'Klopt, door!');
$m3 = addMessage($db, $t1, 2, 'team', 'De directeur?');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, verdict, decision, reason, teacher_verdict)
    VALUES ($game, $t1, 2, $m3, 'antwoord', 'goed', 'level_up', 'Klopt', 'disagree')");
$db->exec("INSERT INTO completed_assignments (game_id, team_id, team_name, assignment_number, chat_history, leveled_by, leveled_by_name, accepted_message_id)
    VALUES ($game, $t1, 'Tijgers', 1, '', 5, 'operator', $m1)");
$db->exec("INSERT INTO completed_assignments (game_id, team_id, team_name, assignment_number, chat_history, level_started_at, accepted_message_id)
    VALUES ($game, $t1, 'Tijgers', 2, '', datetime('now'), $m3)");
logAudit($db, 5, 'TEAM_LEVEL_DOWN', "Team 'Tijgers' (ID $t1) terug naar level 2");
logAudit($db, 5, 'TEAM_LEVEL_DOWN', "Team 'Ander' (ID 999) terug naar level 1");

$data = claimAiReplay($db, 'agent-1');
check('claim geeft de taak en zet hem op running voor deze agent', $data['job_id'] === $jobId
    && $db->query("SELECT status || ':' || worker_id FROM worker_jobs WHERE id = $jobId")->fetchColumn() === 'running:agent-1');
check('een tweede claim vindt niets', claimAiReplay($db, 'agent-2') === null);
check('spel, opdrachten met rubric en verduidelijkingen', $data['game']['name'] === 'Spel finished' && $data['new_rubric'] === true
    && $data['assignments'][0]['rubric']['kern'] === validRubric()['kern'] && $data['assignments'][1]['clarifications'] === [['role' => 'teacher', 'message' => 'De naam hoeft niet.']]);
$team = $data['teams'][0];
check('alleen de gekozen teams', array_column($data['teams'], 'team_name') === ['Tijgers', 'Leeuwen']);
check('berichten zonder suggesties, met level', array_column($team['messages'], 'id') === [$m1, $m2, $m3] && $team['messages'][2]['level'] === 2
    && strpos(json_encode($data), 'GEHEIME') === false);
check('oude beoordeling met oordeel van de operator', $team['evaluations'][0]['message_id'] === $m3 && $team['evaluations'][0]['teacher_verdict'] === 'disagree');
check('level-ups: door een operator en door de AI', array_column($team['completed'], 'leveled_by') === ['operator', 'ai'] && $team['completed'][1]['accepted_message_id'] === $m3);
check('level terug alleen van dit team', array_column($team['level_downs'], 'to_level') === [2]);
check('geen e-mail of token', strpos(json_encode($data), '@school.nl') === false && strpos(json_encode($data), 'access_token') === false);

check('voortgang van de eigen agent', updateAiReplayProgress($db, $jobId, 'agent-1', 40, 'Team Tijgers, level 1')
    && (int)$db->query("SELECT progress FROM worker_jobs WHERE id = $jobId")->fetchColumn() === 40);
check('voortgang van een andere agent → false', !updateAiReplayProgress($db, $jobId, 'agent-2', 50, 'x'));
check('afronden door een andere agent → 409', finishAiReplay($db, $jobId, 'agent-2', '<html></html>', null)['status'] === 409);
$r = finishAiReplay($db, $jobId, 'agent-1', '<!doctype html><title>Rapport</title>', null);
$row = $db->query("SELECT * FROM worker_jobs WHERE id = $jobId")->fetch(PDO::FETCH_ASSOC);
check('rapport opgeslagen, taak klaar en downloadbaar', $r['status'] === 200 && $row['status'] === 'done' && $row['expires_at'] !== null
    && preg_match('#^jobs/' . $jobId . '/ai-replay-spel-finished-\d{8}-\d{4}\.html$#', $row['result_file'])
    && file_get_contents(STORAGE_DIR . '/' . $row['result_file']) === '<!doctype html><title>Rapport</title>' && jobResultPath($row) !== null
    && auditCount($db, 'JOB_DONE') === 1);
check('nogmaals afronden → 409', finishAiReplay($db, $jobId, 'agent-1', 'x', null)['status'] === 409);

$failed = enqueueAiReplay($db, $gameRow, [$t2], false, 5);
claimAiReplay($db, 'agent-1');
check('fout van de agent → mislukt', finishAiReplay($db, $failed, 'agent-1', null, 'Model weg')['job_status'] === 'failed'
    && strpos($db->query("SELECT message FROM worker_jobs WHERE id = $failed")->fetchColumn(), 'Model weg') !== false);
$stale = enqueueAiReplay($db, $gameRow, [$t2], false, 5);
claimAiReplay($db, 'agent-1');
$db->exec("UPDATE worker_jobs SET heartbeat_at = datetime('now', '-11 minutes') WHERE id = $stale");
$next = enqueueAiReplay($db, $gameRow, [$t2], false, 5);
check('een replay zonder voortgang mislukt bij de volgende claim', claimAiReplay($db, 'agent-2')['job_id'] === $next
    && $db->query("SELECT status FROM worker_jobs WHERE id = $stale")->fetchColumn() === 'failed');

// ---------------------------------------------------------------------------
// AI-leerronde, fase 1: vastleggen (reden, rubric-hash, versies, agent_version)
// ---------------------------------------------------------------------------
echo "Leren: reden bij het oordeel van de operator\n";
[$db, $game, $team, $msg] = evalSetup('auto');
$evalId = submitEvaluation($db, payload($team, $msg))['evaluation_id'];
$row = fn() => $db->query("SELECT teacher_verdict, teacher_verdict_reason, teacher_verdict_note FROM ai_evaluations WHERE id = $evalId")->fetch(PDO::FETCH_ASSOC);
check('geldige reden en notitie opgeslagen', setTeacherVerdict($db, $evalId, $game, 'disagree', 1, 'te_soepel', 'De tuinman telt niet.')
    && $row() === ['teacher_verdict' => 'disagree', 'teacher_verdict_reason' => 'te_soepel', 'teacher_verdict_note' => 'De tuinman telt niet.']);
check('onbekende reden geweigerd, niets veranderd', !setTeacherVerdict($db, $evalId, $game, 'disagree', 1, 'onzin', 'x') && $row()['teacher_verdict_reason'] === 'te_soepel');
check('zonder reden werkt het nog (lege reden = geen)', setTeacherVerdict($db, $evalId, $game, 'disagree', 1, '', null) && $row()['teacher_verdict_reason'] === null);
check('notitie van 600 tekens wordt 500', setTeacherVerdict($db, $evalId, $game, 'disagree', 1, 'anders', str_repeat('é', 600))
    && mb_strlen($row()['teacher_verdict_note'], 'UTF-8') === AI_VERDICT_NOTE_MAX_LENGTH);
check('agree na disagree wist reden en notitie', setTeacherVerdict($db, $evalId, $game, 'agree', 1, 'te_streng', 'weg')
    && $row() === ['teacher_verdict' => 'agree', 'teacher_verdict_reason' => null, 'teacher_verdict_note' => null]);
setTeacherVerdict($db, $evalId, $game, 'disagree', 1, 'te_streng', 'GEHEIME-NOTITIE');
check('de audit-regel bevat de notitie niet, wel de reden', strpos(implode("\n", $db->query("SELECT description FROM audit_logs WHERE event_type = 'AI_TEACHER_VERDICT'")->fetchAll(PDO::FETCH_COLUMN)), 'GEHEIME-NOTITIE') === false
    && strpos($db->query("SELECT description FROM audit_logs WHERE event_type = 'AI_TEACHER_VERDICT' ORDER BY id DESC")->fetchColumn(), 'te_streng') !== false);
check('beoordeling van een ander spel geweigerd', !setTeacherVerdict($db, $evalId, $game + 1, 'disagree', 1, 'te_streng'));

echo "Leren: rubricHash en versies\n";
$r1 = validRubric();
$r2 = ['verduidelijkingen_vraag' => $r1['verduidelijkingen_vraag'], 'veelgemaakte_fouten' => $r1['veelgemaakte_fouten'], 'ook_goed' => ['  de conciërge  ', ''],
       'aspecten' => array_map(fn($a) => array_reverse($a, true), $r1['aspecten']), 'kern' => "  {$r1['kern']}\n"];
check('zelfde rubric met andere sleutelvolgorde en witruimte: zelfde hash', rubricHash($r1) === rubricHash($r2) && strlen(rubricHash($r1)) === 64);
$r3 = $r1;
$r3['aspecten'][1]['voldoende'] = 'Geldnood.';
check('gewijzigde omschrijving: andere hash', rubricHash($r1) !== rubricHash($r3));
check('geen rubric: lege hash', rubricHash(null) === '' && rubricHash([]) === '');

$db = freshDb();
$g = addGame($db, 'running');
$as = addAssignment($db, $g, 1);
$versions = fn() => $db->query("SELECT source, hash FROM ai_rubric_versions WHERE assignment_id = $as ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
check('twee keer dezelfde rubric opslaan: één versie', saveRubric($db, $as, $g, $r1, 1) === null && saveRubric($db, $as, $g, $r2, 1) === null && count($versions()) === 1);
check('versie met bron operator en de juiste hash', $versions()[0] === ['source' => 'operator', 'hash' => rubricHash($r1)]);
check('wijziging: tweede versie', saveRubric($db, $as, $g, $r3, 1) === null && count($versions()) === 2);
check('ongeldige rubric: geen versie', saveRubric($db, $as, $g, ['kern' => 'x', 'aspecten' => []], 1) !== null && count($versions()) === 2);
check('recordRubricVersion weigert een onbekende bron', (function () use ($db, $g, $as, $r1) {
    try { recordRubricVersion($db, $g, $as, $r1, 'hacker', null, null); return false; } catch (InvalidArgumentException $e) { return true; }
})());
requestDesign($db, $as, $g, 1);
claimDesign($db, $as, 'agent-1');
$designed = $r1;
$designed['kern'] = 'Voorstel van de assistent.';
submitDesign($db, ['agent_id' => 'agent-1', 'assignment_id' => $as, 'rubric' => $designed]);
$all = $versions();
check('submitDesign met rubric: versie met bron assistent', end($all) === ['source' => 'assistent', 'hash' => rubricHash($designed)] && count($all) === 3);

echo "Leren: rubric_hash en agent_version bij de beoordeling\n";
[$db, $game, $team, $msg] = evalSetup('auto');
releaseTeam($db, $team, 'agent-1');
$task = aiPendingTasks($db)[0];
claimTeam($db, $team, 'agent-1');
check('de taak bevat de hash van de rubric', $task['rubric_hash'] === rubricHash(validRubric()));
$hashOf = fn($id) => $db->query("SELECT rubric_hash FROM ai_evaluations WHERE id = $id")->fetchColumn();
$sent = str_repeat('a', 64);
$e1 = submitEvaluation($db, payload($team, $msg, ['rubric_hash' => $sent, 'agent_version' => str_repeat('v', 80), 'decision' => 'reply']))['evaluation_id'];
check('ingediende hash wordt bewaard', $hashOf($e1) === $sent);
check('agent_version bewaard, afgekapt op 64 tekens', $db->query("SELECT agent_version FROM ai_evaluations WHERE id = $e1")->fetchColumn() === str_repeat('v', 64));
$msg2 = addMessage($db, $team, 1, 'team', 'En het motief?');
claimTeam($db, $team, 'agent-1');
$e2 = submitEvaluation($db, payload($team, $msg2, ['decision' => 'reply']))['evaluation_id'];
check('zonder veld: de hash van de rubric van nu', $hashOf($e2) === rubricHash(validRubric())
    && $db->query("SELECT agent_version FROM ai_evaluations WHERE id = $e2")->fetchColumn() === null);
$msg3 = addMessage($db, $team, 1, 'team', 'Nog één.');
claimTeam($db, $team, 'agent-1');
$e3 = submitEvaluation($db, payload($team, $msg3, ['decision' => 'reply', 'rubric_hash' => 'geen-hash']))['evaluation_id'];
check('ongeldige hash: de hash van nu', $hashOf($e3) === rubricHash(validRubric()));
$msg4 = addMessage($db, $team, 1, 'team', 'Laatste.');
claimTeam($db, $team, 'agent-1');
$e4 = submitEvaluation($db, payload($team, $msg4, ['decision' => 'reply', 'rubric_hash' => '']))['evaluation_id'];
check('lege hash (er was geen rubric) blijft leeg', $hashOf($e4) === '');

// ---------------------------------------------------------------------------
// AI-leerronde, fase 2 en 3: taak, gegevens, inleveren, voorstellen, vragen
// ---------------------------------------------------------------------------
echo "Leren: leerronde in de wachtrij\n";
$db = freshDb();
$game = addGame($db, 'running');
$gameRow = ['id' => $game, 'name' => 'Spel running'];
$asg1 = addAssignment($db, $game, 1, ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved']);
$asg2 = addAssignment($db, $game, 2);
check('onbekende nummers vallen weg; alleen onbekende → foutmelding', is_string(enqueueAiLearn($db, $gameRow, [7, 9], 5)));
$learnJob = enqueueAiLearn($db, $gameRow, [2, 7, 2], 5);
check('params bevatten alleen bestaande nummers, met audit', is_int($learnJob)
    && jobParams($db->query("SELECT * FROM worker_jobs WHERE id = $learnJob")->fetch(PDO::FETCH_ASSOC)) === ['game_id' => $game, 'assignments' => [2]]
    && auditCount($db, 'AI_LEARN_CREATE') === 1);
check('tweede aanvraag voor hetzelfde spel → foutmelding', is_string(enqueueAiLearn($db, $gameRow, [], 5)) && auditCount($db, 'AI_LEARN_CREATE') === 1);
$db->exec("UPDATE worker_jobs SET status = 'done' WHERE id = $learnJob");
$allJob = enqueueAiLearn($db, $gameRow, [], 5);
check('leeg = alle opdrachten', is_int($allJob) && jobParams($db->query("SELECT * FROM worker_jobs WHERE id = $allJob")->fetch(PDO::FETCH_ASSOC))['assignments'] === []);
$db->exec("UPDATE worker_jobs SET status = 'cancelled' WHERE id = $allJob");
check('spel zonder opdrachten → foutmelding', is_string(enqueueAiLearn($db, ['id' => addGame($db), 'name' => 'Leeg'], [], 5)));

echo "Leren: gegevens voor de leerronde\n";
$tA = addTeam($db, $game, 'Tijgers', 2);
$tB = addTeam($db, $game, 'Leeuwen', 2);
$db->exec("INSERT INTO assignment_ai_dialog (assignment_id, role, message) VALUES ($asg2, 'ai', 'Telt de huismeester ook?'), ($asg2, 'teacher', 'Ja.')");
$a1 = addMessage($db, $tA, 1, 'team', 'Het was Jan.');
$a2 = addMessage($db, $tA, 2, 'team', 'De huismeester!');
addMessage($db, $tA, 2, 'suggestion', 'GEHEIME SUGGESTIE');
$b2 = addMessage($db, $tB, 2, 'team', 'De tuinman.');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, team_name, assignment_number, message_id, intent, verdict, decision, reason, teacher_verdict, teacher_verdict_reason, teacher_verdict_note, rubric_hash, agent_version, escalation_hard)
    VALUES ($game, $tA, 'Tijgers', 2, $a2, 'antwoord', 'onvoldoende', 'reply', 'Verkeerd', 'disagree', 'te_streng', 'Huismeester = conciërge.', '', 'v1', 0),
           ($game, $tB, 'Leeuwen', 2, $b2, 'antwoord', 'goed', 'level_up', 'Klopt', NULL, NULL, NULL, NULL, NULL, 1),
           ($game, $tA, 'Tijgers', 1, $a1, 'antwoord', 'goed', 'level_up', 'Klopt', 'agree', NULL, NULL, NULL, NULL, 0)");
$db->exec("INSERT INTO completed_assignments (game_id, team_id, team_name, assignment_number, chat_history, leveled_by, leveled_by_name, accepted_message_id)
    VALUES ($game, $tA, 'Tijgers', 1, '', 5, 'operator', $a1)");
$learnJob = enqueueAiLearn($db, $gameRow, [2], 5);
$data = claimAiLearn($db, 'agent-1');
check('claim zet de leerronde op running voor deze agent', $data['job_id'] === $learnJob
    && $db->query("SELECT status || ':' || worker_id FROM worker_jobs WHERE id = $learnJob")->fetchColumn() === 'running:agent-1');
check('een replay-claim pakt geen leerronde', claimAiReplay($db, 'agent-2') === null);
check('alleen de gekozen opdracht', array_column($data['assignments'], 'number') === [2]);
check('alleen berichten van dat level, geen suggesties', array_merge(...array_map(fn($t) => array_column($t['messages'], 'id'), $data['teams'])) === [$a2, $b2]
    && strpos(json_encode($data), 'GEHEIME') === false);
check('alleen beoordelingen en level-ups van dat level', count($data['teams'][0]['evaluations']) === 1 && $data['teams'][0]['completed'] === []);
$ev = $data['teams'][0]['evaluations'][0];
check('nieuwe velden bij de beoordeling', $ev['teacher_verdict_reason'] === 'te_streng' && $ev['teacher_verdict_note'] === 'Huismeester = conciërge.'
    && $ev['rubric_hash'] === '' && $ev['escalation_hard'] === false && $data['teams'][1]['evaluations'][0]['escalation_hard'] === true && $ev['agent_version'] === 'v1');
check('per opdracht de huidige hash, ronde en dialoog met kind', $data['assignments'][0]['rubric_hash'] === '' && $data['assignments'][0]['learn_round'] === 1
    && $data['assignments'][0]['dialog'][0]['kind'] === 'design' && $data['assignments'][0]['clarifications'][1] === ['role' => 'teacher', 'message' => 'Ja.']);
check('grenzen en spelschakelaar mee', $data['limits']['max_turns'] === AI_LEARN_MAX_TURNS && $data['game']['grade_without_rubric'] === false);
check('geen e-mailadressen of tokens', strpos(json_encode($data), '@school.nl') === false && strpos(json_encode($data), 'access_token') === false);

echo "Leren: voortgang en inleveren\n";
check('voortgang van een andere agent → false (409)', !updateAiLearnProgress($db, $learnJob, 'agent-2', 10, 'x'));
check('replay-voortgang raakt een leerronde niet', !updateAiReplayProgress($db, $learnJob, 'agent-1', 10, 'x'));
check('voortgang van de eigen agent', updateAiLearnProgress($db, $learnJob, 'agent-1', 30, 'Opdracht 2'));
check('submit_learn door een andere agent → 409', finishAiLearn($db, $learnJob, 'agent-2', ['html' => '<p>x</p>'])['status'] === 409);
$r = finishAiLearn($db, $learnJob, 'agent-1', ['html' => '<!doctype html><title>Leerronde</title>']);
$row = $db->query("SELECT * FROM worker_jobs WHERE id = $learnJob")->fetch(PDO::FETCH_ASSOC);
check('rapport opgeslagen als ai-leerronde-<spel>-<datum>.html, taak klaar', $r['status'] === 200 && $row['status'] === 'done'
    && preg_match('#^jobs/' . $learnJob . '/ai-leerronde-spel-running-\d{8}-\d{4}\.html$#', $row['result_file'])
    && file_get_contents(STORAGE_DIR . '/' . $row['result_file']) === '<!doctype html><title>Leerronde</title>'
    && $row['message'] === 'Rapport klaar, geen voorstellen');
$failJob = enqueueAiLearn($db, $gameRow, [1], 5);
claimAiLearn($db, 'agent-1');
check('met error → mislukt', finishAiLearn($db, $failJob, 'agent-1', ['error' => 'Model weg'])['job_status'] === 'failed'
    && strpos($db->query("SELECT message FROM worker_jobs WHERE id = $failJob")->fetchColumn(), 'Model weg') !== false);
$stale = enqueueAiLearn($db, $gameRow, [1], 5);
claimAiLearn($db, 'agent-1');
$db->exec("UPDATE worker_jobs SET heartbeat_at = datetime('now', '-11 minutes') WHERE id = $stale");
check('leerronde zonder voortgang van 10 minuten mislukt bij de volgende claim', claimAiLearn($db, 'agent-2') === null
    && $db->query("SELECT status || ':' || message FROM worker_jobs WHERE id = $stale")->fetchColumn() === 'failed:Onderbroken: de AI-agent stopte tijdens deze leerronde');

echo "Leren: servercontrole op een voorstel\n";
$cur = validRubric();
$ok = $cur;
$ok['ook_goed'][] = 'de huismeester';
$ok['veelgemaakte_fouten'] = [];
$ok['aspecten'][1]['voldoende'] = 'Geldnood, zonder het bedrag.';
check('alleen lijsten en omschrijvingen wijzigen mag', validateRubricProposal($cur, $ok) === null);
foreach ([
    'verplicht' => function ($r) { $r['aspecten'][1]['verplicht'] = true; return $r; },
    'aspectnaam' => function ($r) { $r['aspecten'][0]['naam'] = 'Wie'; return $r; },
    'kern' => function ($r) { $r['kern'] = 'Alleen de dader.'; return $r; },
    'aantal aspecten' => function ($r) { $r['aspecten'][] = ['naam' => 'Tijd', 'verplicht' => false, 'onvoldoende' => 'a', 'voldoende' => 'b', 'goed' => 'c']; return $r; },
    'niveauregel' => function ($r) { $r['niveau_regel'] = 'voldoende = één aspect'; return $r; },
    'volgorde' => function ($r) { $r['aspecten'] = array_reverse($r['aspecten']); return $r; },
] as $what => $change) {
    check("voorstel dat $what wijzigt wordt geweigerd", validateRubricProposal($cur, $change($cur)) !== null);
}
check('zonder huidige rubric alleen de geldigheid', validateRubricProposal(null, $ok) === null && validateRubricProposal(null, ['kern' => 'x', 'aspecten' => []]) !== null);

echo "Leren: voorstellen inleveren en overnemen\n";
$db = freshDb();
$game = addGame($db, 'running');
$gameRow = ['id' => $game, 'name' => 'Spel running'];
$asgA = addAssignment($db, $game, 1, ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved']);
$asgB = addAssignment($db, $game, 2, ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'draft']);
$asgC = addAssignment($db, $game, 3);
$hash = rubricHash(validRubric());
$change = [['veld' => 'ook_goed', 'actie' => 'toevoegen', 'tekst' => 'de huismeester', 'waarom' => 'x', 'bij_beurten' => [1]]];
$job = enqueueAiLearn($db, $gameRow, [], 5);
claimAiLearn($db, 'agent-1');
$r = finishAiLearn($db, $job, 'agent-1', ['html' => '<p>rapport</p>', 'proposals' => [
    ['assignment_number' => 1, 'base_hash' => $hash, 'rubric' => $ok, 'changes' => $change, 'measured' => ['turns' => 3]],
    ['assignment_number' => 2, 'base_hash' => str_repeat('0', 64), 'rubric' => $ok, 'changes' => $change],
]]);
$propA = rubricProposal(findAssignmentInGame($db, $asgA, $game));
check('geldig voorstel staat in de kolom, met job_id en metingen', $propA !== null && $propA['job_id'] === $job && $propA['expired'] === false
    && $propA['rubric']['ook_goed'] === $ok['ook_goed'] && $propA['measured'] === ['turns' => 3] && $propA['first'] === false);
check('voorstel met verkeerde base_hash niet', rubricProposal(findAssignmentInGame($db, $asgB, $game)) === null);
check('één geweigerd van twee: "1 voorstel, 1 geweigerd" en status done', $r['job_status'] === 'done'
    && $db->query("SELECT status || ':' || message FROM worker_jobs WHERE id = $job")->fetchColumn() === 'done:Rapport klaar: 1 voorstel, 1 geweigerd');
check('audit van het voorstel', auditCount($db, 'ASSIGNMENT_RUBRIC_PROPOSAL') === 1);

$tX = addTeam($db, $game, 'X', 1, 'auto');
$tY = addTeam($db, $game, 'Y', 3, 'auto');
$mX = addMessage($db, $tX, 1, 'team', 'Het was Jan, de conciërge.');
updateTeamProgress($db, $tX, 1, [['naam' => 'Dader', 'niveau' => 'goed', 'bewijs' => 'het was Jan, de conciërge', 'bericht' => $mX]], 'Dader goed', $mX);
check('overnemen van een ander spel → foutmelding', applyRubricProposal($db, $asgA, $game + 99, 1) !== null && rubricProposal(findAssignmentInGame($db, $asgA, $game)) !== null);
check('overnemen: goedgekeurde rubric blijft goedgekeurd', applyRubricProposal($db, $asgA, $game, 1) === null
    && findAssignmentInGame($db, $asgA, $game)['ai_rubric_status'] === 'approved'
    && decodeRubric(findAssignmentInGame($db, $asgA, $game)['ai_rubric'])['ook_goed'] === $ok['ook_goed']);
check('voorstel gewist, versie met bron leerronde en job_id', rubricProposal(findAssignmentInGame($db, $asgA, $game)) === null
    && $db->query("SELECT source || ':' || job_id FROM ai_rubric_versions WHERE assignment_id = $asgA ORDER BY id DESC")->fetchColumn() === "leerronde:$job");
check('tussenstand van teams blijft staan', getTeamProgress($db, $tX, 1) !== null);
check('audit ASSIGNMENT_RUBRIC_PROPOSAL_APPLY', auditCount($db, 'ASSIGNMENT_RUBRIC_PROPOSAL_APPLY') === 1);

// Verlopen: de rubric veranderde na het voorstel
$job2 = enqueueAiLearn($db, $gameRow, [2], 5);
claimAiLearn($db, 'agent-1');
finishAiLearn($db, $job2, 'agent-1', ['html' => '<p>r</p>', 'proposals' => [['assignment_number' => 2, 'base_hash' => $hash, 'rubric' => $ok, 'changes' => $change]]]);
$edited = validRubric();
$edited['ook_goed'] = ['meneer De Vries'];
saveRubric($db, $asgB, $game, $edited, 1);
$propB = rubricProposal(findAssignmentInGame($db, $asgB, $game));
check('verlopen voorstel wordt geweigerd en blijft zichtbaar', $propB['expired'] === true && applyRubricProposal($db, $asgB, $game, 1) !== null
    && rubricProposal(findAssignmentInGame($db, $asgB, $game)) !== null);
check('verwerpen wist het voorstel, met audit', rejectRubricProposal($db, $asgB, $game, 1) === null && rubricProposal(findAssignmentInGame($db, $asgB, $game)) === null
    && auditCount($db, 'ASSIGNMENT_RUBRIC_PROPOSAL_REJECT') === 1 && rejectRubricProposal($db, $asgB, $game, 1) !== null);

echo "Leren: eerste rubric overnemen\n";
$mY = addMessage($db, $tY, 3, 'team', 'Om 23:15.');
$tZ = addTeam($db, $game, 'Z', 3, 'auto');
$mZ = addMessage($db, $tZ, 3, 'team', 'Om elf uur.');
updateTeamProgress($db, $tY, 3, [['naam' => 'Tijdstip', 'niveau' => 'goed', 'bewijs' => 'om 23:15', 'bericht' => $mY]], '', $mY);
updateTeamProgress($db, $tZ, 3, [['naam' => 'Tijdstip', 'niveau' => 'voldoende', 'bewijs' => 'om elf uur', 'bericht' => $mZ]], '', $mZ);
$first = function () use ($db, $gameRow, $ok) {
    $job = enqueueAiLearn($db, $gameRow, [3], 5);
    claimAiLearn($db, 'agent-1');
    finishAiLearn($db, $job, 'agent-1', ['html' => '<p>r</p>', 'proposals' => [['assignment_number' => 3, 'base_hash' => '', 'rubric' => $ok, 'changes' => []]]]);
};
$first();
check('eerste rubric: voorstel met lege base_hash', rubricProposal(findAssignmentInGame($db, $asgC, $game))['first'] === true);
check('als concept → status draft', applyRubricProposal($db, $asgC, $game, 1) === null && findAssignmentInGame($db, $asgC, $game)['ai_rubric_status'] === 'draft');
check('de tussenstand van de teams op dat level is weg, op andere levels niet', getTeamProgress($db, $tY, 3) === null && getTeamProgress($db, $tZ, 3) === null
    && getTeamProgress($db, $tX, 1) !== null);
saveRubric($db, $asgC, $game, null, 1);
$first();
check('goedkeuren → approved en aiGradeable() waar', applyRubricProposal($db, $asgC, $game, 1, true) === null
    && findAssignmentInGame($db, $asgC, $game)['ai_rubric_status'] === 'approved' && aiGradeable(['rubric_status' => 'approved']));
saveRubric($db, $asgC, $game, null, 1);
$first();
saveRubric($db, $asgC, $game, validRubric(), 1);
check('een intussen gemaakte rubric maakt het eerste voorstel verlopen', rubricProposal(findAssignmentInGame($db, $asgC, $game))['expired'] === true
    && applyRubricProposal($db, $asgC, $game, 1) !== null);

echo "Leren: vragen van de leerronde\n";
$db = freshDb();
$game = addGame($db, 'running');
$gameRow = ['id' => $game, 'name' => 'Spel running'];
$asg = addAssignment($db, $game, 1, ['ai_rubric' => json_encode(validRubric()), 'ai_rubric_status' => 'approved', 'ai_design_status' => 'idle']);
$other = addGame($db, 'running');
$otherAsg = addAssignment($db, $other, 1);
$t = addTeam($db, $game, 'T', 1, 'auto');
$m1 = addMessage($db, $t, 1, 'team', 'De huismeester.');
$m2 = addMessage($db, $t, 1, 'team', 'Hij had schulden.');
$tOther = addTeam($db, $other, 'O', 1);
$mOther = addMessage($db, $tOther, 1, 'team', 'Ander spel.');
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, verdict, decision) VALUES ($game, $t, 1, $m1, 'antwoord', 'onvoldoende', 'reply')");
$evalM1 = (int)$db->lastInsertId();
$db->exec("INSERT INTO ai_evaluations (game_id, team_id, assignment_number, message_id, intent, verdict, decision) VALUES ($other, $tOther, 1, $mOther, 'antwoord', 'goed', 'reply')");
$submitQuestions = function (array $questions) use ($db, $gameRow) {
    $job = enqueueAiLearn($db, $gameRow, [1], 5);
    claimAiLearn($db, 'agent-1');
    finishAiLearn($db, $job, 'agent-1', ['html' => '<p>r</p>', 'questions' => [['assignment_number' => 1, 'questions' => $questions]]]);
    return $job;
};
$jobQ = $submitQuestions([['tekst' => 'Telt de huismeester als de conciërge?', 'bij_beurten' => [$m1]], ['tekst' => 'En schulden?', 'bij_beurten' => [$m2, $mOther]]]);
$qs = learnQuestions($db, $asg);
check('vragen opgeslagen als ai/learn met job_id en beurten (beurt uit ander spel valt weg)', count($qs) === 2 && $qs[0]['job_id'] === $jobQ
    && $qs[0]['bij_beurten'] === [$m1] && $qs[1]['bij_beurten'] === [$m2] && $qs[0]['answer'] === null);
check('taakmelding telt de opdrachten met vragen', $db->query("SELECT message FROM worker_jobs WHERE id = $jobQ")->fetchColumn() === 'Rapport klaar: 1 opdracht met vragen');
check('een learn-rij staat niet in de clarifications van een taak', array_column(assignmentDialog($db, $asg), 'role') === []
    && (function () use ($db, $t) { $task = aiPendingTasks($db)[0] ?? null; return $task !== null && $task['clarifications'] === []; })());
check('en niet in een design-job', (function () use ($db, $asg, $game) {
    requestDesign($db, $asg, $game, 1);
    $jobs = pendingDesignJobs($db);
    $db->exec("UPDATE assignments SET ai_design_status = 'idle' WHERE id = $asg");
    return $jobs[0]['dialog'] === [];
})());
$learnRows = array_values(array_filter(aiLearnData($db, ['id' => $jobQ, 'game_id' => $game, 'params_json' => '{"assignments":[1]}', 'created_at' => ''])['assignments'][0]['dialog'], fn($d) => $d['kind'] === 'learn'));
check('wel in aiLearnData(), met kind', count($learnRows) === 2 && $learnRows[0]['tekst'] === 'Telt de huismeester als de conciërge?');

$refuse = function (array $questions) use ($db, $gameRow) {
    $job = enqueueAiLearn($db, $gameRow, [1], 5);
    claimAiLearn($db, 'agent-1');
    finishAiLearn($db, $job, 'agent-1', ['html' => '<p>r</p>', 'questions' => [['assignment_number' => 1, 'questions' => $questions]]]);
    return $db->query("SELECT message FROM worker_jobs WHERE id = $job")->fetchColumn();
};
$q4 = array_fill(0, 4, ['tekst' => 'Vraag?', 'bij_beurten' => [$m1]]);
check('meer dan 3 vragen geweigerd', $refuse($q4) === 'Rapport klaar: 1 reeks vragen geweigerd' && count(learnQuestions($db, $asg)) === 2);
check('een lege vraag geweigerd', $refuse([['tekst' => '  ', 'bij_beurten' => [$m1]]]) === 'Rapport klaar: 1 reeks vragen geweigerd');
check('een vraag zonder beurt van deze opdracht geweigerd', $refuse([['tekst' => 'Vraag?', 'bij_beurten' => [$mOther]]]) === 'Rapport klaar: 1 reeks vragen geweigerd');

echo "Leren: antwoorden, overslaan en labels\n";
$statusOf = fn() => $db->query("SELECT ai_rubric_status || ':' || ai_design_status FROM assignments WHERE id = $asg")->fetchColumn();
$learnJobs = fn() => $db->query("SELECT params_json FROM worker_jobs WHERE type = 'ai_learn' AND status = 'queued'")->fetchAll(PDO::FETCH_COLUMN);
check('vraag uit een ander spel geweigerd', addLearnAnswer($db, $qs[0]['id'], ['id' => $other, 'name' => 'x'], 'Ja', 1)['error'] !== null);
check('leeg antwoord geweigerd', addLearnAnswer($db, $qs[0]['id'], $gameRow, '  ', 1)['error'] !== null);
$r1 = addLearnAnswer($db, $qs[0]['id'], $gameRow, 'Ja, dezelfde persoon. Om 23:15 was hij in de kelder.', 1);
check('antwoord bewaard; nog een vraag open: nog geen vervolgronde', $r1['error'] === null && $r1['job_id'] === null && $learnJobs() === []
    && learnQuestions($db, $asg)[0]['answer']['antwoord'] === 'Ja, dezelfde persoon. Om 23:15 was hij in de kelder.' && auditCount($db, 'ASSIGNMENT_AI_LEARN_ANSWER') === 1);
check('nog een keer antwoorden op dezelfde vraag geweigerd', addLearnAnswer($db, $qs[0]['id'], $gameRow, 'Nee', 1)['error'] !== null);
$r2 = skipLearnQuestion($db, $qs[1]['id'], $gameRow, 1);
check('laatste vraag overgeslagen: één ai_learn-taak met alleen die opdracht, als laatste ronde', $r2['error'] === null && is_int($r2['job_id'])
    && $learnJobs() === [json_encode(['game_id' => $game, 'assignments' => [1], 'round' => AI_LEARN_MAX_ROUNDS])] && learnQuestions($db, $asg)[1]['answer']['overgeslagen'] === true);
check('rubricstatus en ai_design_status ongewijzigd', $statusOf() === 'approved:idle');
check('de antwoorden gaan niet naar de beoordelaar', assignmentDialog($db, $asg) === []);
check('vervolgronde: ronde 2 (geen vragen meer)', aiLearnRound($db, $asg) === 2);
// Ook als er intussen een rubric is overgenomen (ronde weer 1) blijft de vervolgronde de laatste
saveRubric($db, $asg, $game, validRubric() + ['ook_goed' => ['tussendoor']], 1);
approveRubric($db, $asg, $game, 1);
$followUp = claimAiLearn($db, 'agent-1');
check('vervolgronde krijgt de laatste ronde mee, ook na een nieuwe rubric', $followUp['job_id'] === $r2['job_id'] && $followUp['assignments'][0]['learn_round'] === AI_LEARN_MAX_ROUNDS);
check('vragen in de laatste ronde geweigerd', (function () use ($db, $r2, $m1, $asg) {
    finishAiLearn($db, $r2['job_id'], 'agent-1', ['html' => '<p>r</p>', 'questions' => [['assignment_number' => 1, 'questions' => [['tekst' => 'Nog één?', 'bij_beurten' => [$m1]]]]]]);
    return $db->query("SELECT message FROM worker_jobs WHERE id = {$r2['job_id']}")->fetchColumn() === 'Rapport klaar: 1 reeks vragen geweigerd' && count(learnQuestions($db, $asg)) === 2;
})());

// Alles overgeslagen: geen vervolgronde. Daarvoor eerst een nieuwe rubric (ronde weer 1) en een nieuwe vraag.
saveRubric($db, $asg, $game, validRubric() + ['niveau_regel' => 'voldoende = de dader'], 1);
approveRubric($db, $asg, $game, 1);
$db->exec("UPDATE assignment_ai_dialog SET created_at = datetime('now', '-1 minute') WHERE kind = 'learn'");
$db->exec("UPDATE ai_rubric_versions SET created_at = datetime('now', '-30 seconds')");
check('na een nieuwe rubric weer ronde 1', aiLearnRound($db, $asg) === 1);
$submitQuestions([['tekst' => 'Was dit goed?', 'bij_beurten' => [$m1]]]);
$single = array_values(array_filter(learnQuestions($db, $asg), fn($q) => $q['answer'] === null));
$before = count($learnJobs());
check('overslaan van de enige vraag geeft geen taak', count($single) === 1 && skipLearnQuestion($db, $single[0]['id'], $gameRow, 1)['job_id'] === null && count($learnJobs()) === $before
    && auditCount($db, 'ASSIGNMENT_AI_LEARN_SKIP') === 2);

// Label via een vraag over één beurt
$db->exec("UPDATE assignment_ai_dialog SET created_at = datetime('now', '-2 minute') WHERE kind = 'learn'");
$db->exec("UPDATE ai_rubric_versions SET created_at = datetime('now', '-90 seconds')");
$db->exec("UPDATE worker_jobs SET status = 'done' WHERE type = 'ai_learn'");
$jobL = $submitQuestions([['tekst' => 'Was "de huismeester" goed?', 'bij_beurten' => [$m1]], ['tekst' => 'Twee beurten?', 'bij_beurten' => [$m1, $m2]]]);
$open = array_values(array_filter(learnQuestions($db, $asg), fn($q) => $q['answer'] === null));
check('label bij een vraag over twee beurten geweigerd', labelLearnTurn($db, $open[1]['id'], $gameRow, true, 1)['error'] !== null);
check('label op een vraag uit een ander spel geweigerd', labelLearnTurn($db, $open[0]['id'], ['id' => $other, 'name' => 'x'], true, 1)['error'] !== null);
$verdictOf = fn() => $db->query("SELECT teacher_verdict || ':' || COALESCE(teacher_verdict_reason, '-') FROM ai_evaluations WHERE id = $evalM1")->fetchColumn();
$rl = labelLearnTurn($db, $open[0]['id'], $gameRow, true, 1);
check('"was goed" bij een AI die onvoldoende gaf → disagree (te streng)', $rl['error'] === null && $verdictOf() === 'disagree:te_streng'
    && learnQuestions($db, $asg)[count(learnQuestions($db, $asg)) - 2]['answer']['label'] === 'goed');
$db->exec("DELETE FROM assignment_ai_dialog WHERE role = 'teacher' AND message LIKE '%\"label\"%'");
check('"was niet goed" bij dezelfde beoordeling → agree', labelLearnTurn($db, $open[0]['id'], $gameRow, false, 1)['error'] === null && $verdictOf() === 'agree:-');

if ($failures > 0) {
    echo "\n$failures test(s) mislukt\n";
    exit(1);
}
echo "\nAlle tests geslaagd\n";
