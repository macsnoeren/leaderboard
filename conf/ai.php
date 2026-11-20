<?php
/**
 * Agentic AI: modus per team, rubric per opdracht, openstaande taken voor de agent, de serverregels
 * voor wat de AI mag, de tussenstand, beoordelingen, escalaties en de opdracht-assistent.
 * Ontwerp: agentic-service/README.md.
 *
 * Net als game.php: functies krijgen een PDO mee en gebruiken geen sessie, zodat ze met SQLite in het
 * geheugen te testen zijn (tests/ai_test.php). Tijden zijn UTC; vergelijk en reken in SQL.
 *
 * De PHP-app blijft de baas: de agent stelt een beslissing voor, submitEvaluation() controleert opnieuw
 * wat volgens het spel, het team en de opdracht mag (allowedDecision()) en stelt alleen omlaag bij.
 */

require_once __DIR__ . '/game.php';
require_once __DIR__ . '/worker.php';

const AI_MODES = ['off', 'suggest', 'reply', 'auto'];
const AI_MODE_LABELS = [
    'off' => 'Uit',
    'suggest' => 'Suggesties',
    'reply' => 'Antwoorden',
    'auto' => 'Automatisch',
];
const AI_MODE_DESCRIPTIONS = [
    'off' => 'De AI slaat het team over.',
    'suggest' => 'Alleen suggesties voor de operator.',
    'reply' => 'De AI antwoordt het team; level-up blijft bij de operator.',
    'auto' => 'De AI antwoordt en zet zelf een level omhoog als alles klopt.',
];
const AI_VERDICTS = ['onvoldoende', 'voldoende', 'goed'];
const AI_INTENTS = ['antwoord', 'vraag', 'overig'];
// Door de agent gevraagde beslissingen; 'stale' bepaalt alleen de server
const AI_DECISIONS = ['ignored', 'suggest', 'reply', 'level_up', 'escalate'];
// Volgorde voor "nooit hoger dan gevraagd"; escalate staat er los van
const AI_DECISION_RANK = ['ignored' => 0, 'suggest' => 1, 'reply' => 2, 'level_up' => 3];
const AI_CLAIM_MINUTES = 5;
const AI_RECENT_MINUTES = 10;
const AI_LIMIT_MIN = 1;
const AI_LIMIT_MAX = 50;
const AI_MAX_DESIGN_ROUNDS = 3;
const AI_MAX_DESIGN_QUESTIONS = 5;
const AI_JSON_MAX_BYTES = 200000;
const AI_TEXT_MAX_LENGTH = 4000;
const RUBRIC_TEXT_MAX_LENGTH = 2000;
const RUBRIC_NAME_MAX_LENGTH = 100;
const RUBRIC_DEFAULT_RULE = 'voldoende = alle verplichte aspecten minimaal voldoende; goed = alle aspecten goed';
const RUBRIC_STATUS_LABELS = ['none' => 'Geen rubric', 'draft' => 'Concept', 'approved' => 'AI-klaar ✓'];

// ---------------------------------------------------------------------------
// AI-modus per team en per spel
// ---------------------------------------------------------------------------

function isValidAiMode($mode): bool {
    return is_string($mode) && in_array($mode, AI_MODES, true);
}

function aiModeLabel(string $mode): string {
    return AI_MODE_LABELS[$mode] ?? $mode;
}

function aiModeBadge(string $mode): string {
    $class = ['off' => '', 'suggest' => ' badge-info', 'reply' => ' badge-brand', 'auto' => ' badge-success'][$mode] ?? '';
    return '<span class="badge' . $class . '" title="' . htmlspecialchars(AI_MODE_DESCRIPTIONS[$mode] ?? '') . '">' . icon('bot')
        . 'AI: ' . htmlspecialchars(aiModeLabel($mode)) . '</span>';
}

/**
 * Zet de modus van één team van dit spel. False bij een ongeldige modus of een team van een ander spel.
 */
function setTeamAiMode(PDO $db, int $teamId, int $gameId, string $mode, ?int $userId): bool {
    if (!isValidAiMode($mode)) {
        return false;
    }
    $team = findTeamInGame($db, $teamId, $gameId);
    if (!$team) {
        return false;
    }
    $db->prepare("UPDATE teams SET ai_mode = ? WHERE id = ? AND game_id = ?")->execute([$mode, $teamId, $gameId]);
    logAudit($db, $userId, 'TEAM_AI_MODE', "AI-modus van team '{$team['team_name']}' (ID $teamId) van " . ($team['ai_mode'] ?? '?') . " naar $mode");
    return true;
}

/**
 * Zet alle teams van het spel op dezelfde modus en bewaart die als standaard voor nieuwe teams.
 * Geeft het aantal gewijzigde teams terug, of null bij een ongeldige modus.
 */
function setAllTeamsAiMode(PDO $db, int $gameId, string $mode, ?int $userId): ?int {
    if (!isValidAiMode($mode)) {
        return null;
    }
    $stmt = $db->prepare("UPDATE teams SET ai_mode = ? WHERE game_id = ?");
    $stmt->execute([$mode, $gameId]);
    $db->prepare("UPDATE games SET ai_mode = ? WHERE id = ?")->execute([$mode, $gameId]);
    logAudit($db, $userId, 'GAME_AI_MODE', "AI-modus van alle {$stmt->rowCount()} teams van spel #$gameId (en de standaard) naar $mode");
    return $stmt->rowCount();
}

/**
 * AI-instellingen van een spel (blok "AI" in game.php). Geeft een foutmelding terug, of null.
 */
function updateGameAiSettings(PDO $db, int $gameId, string $mode, int $maxAttempts, int $maxQuestions, bool $gradeWithoutRubric, bool $escalationNonblocking, ?int $userId): ?string {
    if (!isValidAiMode($mode)) {
        return 'Kies een geldige AI-modus.';
    }
    foreach (['pogingen' => $maxAttempts, 'vragen' => $maxQuestions] as $label => $value) {
        if ($value < AI_LIMIT_MIN || $value > AI_LIMIT_MAX) {
            return "Het maximum aantal $label moet tussen " . AI_LIMIT_MIN . ' en ' . AI_LIMIT_MAX . ' liggen.';
        }
    }
    $db->prepare("UPDATE games SET ai_mode = ?, ai_max_attempts = ?, ai_max_questions = ?, ai_grade_without_rubric = ?, ai_escalation_nonblocking = ? WHERE id = ?")
       ->execute([$mode, $maxAttempts, $maxQuestions, $gradeWithoutRubric ? 1 : 0, $escalationNonblocking ? 1 : 0, $gameId]);
    logAudit($db, $userId, 'GAME_AI_SETTINGS', "AI-instellingen van spel #$gameId: standaardmodus $mode, max. $maxAttempts pogingen en $maxQuestions vragen per 10 minuten"
        . ', zonder rubric op de criteria: ' . ($gradeWithoutRubric ? 'aan' : 'uit')
        . ', AI beslist zelf: ' . ($escalationNonblocking ? 'aan' : 'uit'));
    return null;
}

// ---------------------------------------------------------------------------
// Rubric per opdracht
// ---------------------------------------------------------------------------

function rubricStatusBadge(string $status): string {
    $class = ['none' => '', 'draft' => ' badge-warning', 'approved' => ' badge-success'][$status] ?? '';
    return '<span class="badge rubric-badge' . $class . '">' . htmlspecialchars(RUBRIC_STATUS_LABELS[$status] ?? $status) . '</span>';
}

function textLength(string $text): int {
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

function textCut(string $text, int $max): string {
    return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
}

/**
 * Controleert een rubric (als array). Geeft een foutmelding in gewone taal terug, of null.
 */
function validateRubric(array $rubric): ?string {
    if (!isset($rubric['kern']) || !is_string($rubric['kern']) || trim($rubric['kern']) === '') {
        return 'Vul de kern van het antwoord in.';
    }
    if (textLength($rubric['kern']) > RUBRIC_TEXT_MAX_LENGTH) {
        return 'De kern is te lang (maximaal ' . RUBRIC_TEXT_MAX_LENGTH . ' tekens).';
    }
    if (!isset($rubric['aspecten']) || !is_array($rubric['aspecten']) || count($rubric['aspecten']) === 0) {
        return 'Een rubric heeft minimaal één aspect.';
    }
    $names = [];
    $required = 0;
    foreach (array_values($rubric['aspecten']) as $i => $aspect) {
        $nr = $i + 1;
        if (!is_array($aspect)) {
            return "Aspect $nr is ongeldig.";
        }
        if (!isset($aspect['naam']) || !is_string($aspect['naam']) || trim($aspect['naam']) === '') {
            return "Aspect $nr heeft geen naam.";
        }
        $name = trim($aspect['naam']);
        if (textLength($name) > RUBRIC_NAME_MAX_LENGTH) {
            return "De naam van aspect $nr is te lang (maximaal " . RUBRIC_NAME_MAX_LENGTH . ' tekens).';
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if (isset($names[$key])) {
            return "Er zijn twee aspecten met de naam '$name'.";
        }
        $names[$key] = true;
        if (!isset($aspect['verplicht']) || !is_bool($aspect['verplicht'])) {
            return "Geef bij aspect '$name' aan of het verplicht is.";
        }
        $required += $aspect['verplicht'] ? 1 : 0;
        foreach (AI_VERDICTS as $level) {
            if (!isset($aspect[$level]) || !is_string($aspect[$level]) || trim($aspect[$level]) === '') {
                return "Vul bij aspect '$name' de omschrijving voor '$level' in.";
            }
            if (textLength($aspect[$level]) > RUBRIC_TEXT_MAX_LENGTH) {
                return "De omschrijving '$level' bij aspect '$name' is te lang.";
            }
        }
    }
    if ($required === 0) {
        return 'Maak minimaal één aspect verplicht.';
    }
    foreach (['ook_goed' => 'Ook goed', 'veelgemaakte_fouten' => 'Veelgemaakte fouten', 'verduidelijkingen_vraag' => 'Verduidelijkingen van de vraag'] as $field => $label) {
        if (!isset($rubric[$field])) {
            continue;
        }
        if (!is_array($rubric[$field])) {
            return "'$label' moet een lijst zijn.";
        }
        foreach ($rubric[$field] as $item) {
            if (!is_string($item) || textLength($item) > RUBRIC_TEXT_MAX_LENGTH) {
                return "'$label' bevat een ongeldige of te lange regel.";
            }
        }
    }
    if (isset($rubric['niveau_regel']) && (!is_string($rubric['niveau_regel']) || textLength($rubric['niveau_regel']) > RUBRIC_TEXT_MAX_LENGTH)) {
        return 'De niveauregel is ongeldig.';
    }
    return null;
}

/**
 * Vaste vorm van een (geldige) rubric: getrimde teksten, lege regels uit de lijsten, alleen bekende velden.
 */
function normalizeRubric(array $rubric): array {
    $list = function ($items): array {
        return array_values(array_filter(array_map('trim', is_array($items) ? array_filter($items, 'is_string') : []), function ($s) { return $s !== ''; }));
    };
    $aspects = [];
    foreach (array_values($rubric['aspecten'] ?? []) as $a) {
        $aspects[] = [
            'naam' => trim((string)$a['naam']),
            'verplicht' => (bool)$a['verplicht'],
            'onvoldoende' => trim((string)$a['onvoldoende']),
            'voldoende' => trim((string)$a['voldoende']),
            'goed' => trim((string)$a['goed']),
        ];
    }
    $rule = trim((string)($rubric['niveau_regel'] ?? ''));
    return [
        'kern' => trim((string)$rubric['kern']),
        'aspecten' => $aspects,
        'ook_goed' => $list($rubric['ook_goed'] ?? []),
        'veelgemaakte_fouten' => $list($rubric['veelgemaakte_fouten'] ?? []),
        'verduidelijkingen_vraag' => $list($rubric['verduidelijkingen_vraag'] ?? []),
        'niveau_regel' => $rule !== '' ? $rule : RUBRIC_DEFAULT_RULE,
    ];
}

function decodeRubric(?string $json): ?array {
    if ($json === null || $json === '') {
        return null;
    }
    $rubric = json_decode($json, true);
    return is_array($rubric) ? $rubric : null;
}

/**
 * Vingerafdruk van een rubric: sha256 over de genormaliseerde JSON (normalizeRubric() zet de sleutels in een vaste
 * volgorde en haalt witruimte weg), zodat dezelfde rubric altijd dezelfde hash heeft. Geen rubric: ''.
 * De hash gaat met elke taak naar de agent en terug bij de beoordeling (ai_evaluations.rubric_hash): zo weet de
 * AI-leerronde tegen welke rubric een bericht beoordeeld is, ook als de rubric intussen veranderd is.
 */
function rubricHash(?array $rubric): string {
    if (!$rubric) {
        return '';
    }
    return hash('sha256', json_encode(normalizeRubric($rubric), JSON_UNESCAPED_UNICODE));
}

// Waar een versie in ai_rubric_versions vandaan komt
const RUBRIC_VERSION_SOURCES = ['operator', 'assistent', 'leerronde', 'kopie'];

/**
 * Bewaart een opgeslagen rubric als versie (geschiedenis voor de leerronde en het rapport). Geen nieuwe rij als de
 * laatste versie van deze opdracht dezelfde hash heeft (opnieuw opslaan zonder wijziging). True = nieuwe rij.
 */
function recordRubricVersion(PDO $db, int $gameId, int $assignmentId, array $rubric, string $source, ?int $jobId, ?int $userId): bool {
    if (!in_array($source, RUBRIC_VERSION_SOURCES, true)) {
        throw new InvalidArgumentException("Onbekende bron van een rubricversie: $source");
    }
    $hash = rubricHash($rubric);
    $stmt = $db->prepare("SELECT hash FROM ai_rubric_versions WHERE assignment_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$assignmentId]);
    if ($stmt->fetchColumn() === $hash) {
        return false;
    }
    $db->prepare("INSERT INTO ai_rubric_versions (game_id, assignment_id, hash, rubric_json, source, job_id, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now'))")
       ->execute([$gameId, $assignmentId, $hash, json_encode(normalizeRubric($rubric), JSON_UNESCAPED_UNICODE), $source, $jobId, $userId]);
    return true;
}

/**
 * Een rubric uit het formulier in assignments.php (tabel + lijstvelden, één regel per item).
 * Een helemaal leeg formulier geeft null (= geen rubric).
 */
function rubricFromForm(array $post): ?array {
    $lines = function (string $field) use ($post): array {
        return preg_split('/\R/u', (string)($post[$field] ?? '')) ?: [];
    };
    $aspects = [];
    $names = (array)($post['aspect_naam'] ?? []);
    foreach ($names as $i => $name) {
        $row = [
            'naam' => trim((string)$name),
            'verplicht' => ($post['aspect_verplicht'][$i] ?? '0') === '1',
            'onvoldoende' => trim((string)($post['aspect_onvoldoende'][$i] ?? '')),
            'voldoende' => trim((string)($post['aspect_voldoende'][$i] ?? '')),
            'goed' => trim((string)($post['aspect_goed'][$i] ?? '')),
        ];
        // Een helemaal lege rij is een niet-gebruikte rij
        if ($row['naam'] === '' && $row['onvoldoende'] === '' && $row['voldoende'] === '' && $row['goed'] === '') {
            continue;
        }
        $aspects[] = $row;
    }
    $rubric = [
        'kern' => trim((string)($post['rubric_kern'] ?? '')),
        'aspecten' => $aspects,
        'ook_goed' => $lines('rubric_ook_goed'),
        'veelgemaakte_fouten' => $lines('rubric_fouten'),
        'verduidelijkingen_vraag' => $lines('rubric_verduidelijkingen'),
        'niveau_regel' => trim((string)($post['rubric_niveau_regel'] ?? '')),
    ];
    $empty = $rubric['kern'] === '' && !$aspects && !array_filter(array_map('trim', array_merge($rubric['ook_goed'], $rubric['veelgemaakte_fouten'], $rubric['verduidelijkingen_vraag'])));
    return $empty ? null : $rubric;
}

/**
 * Slaat een rubric op als concept. Null als rubric haalt hem weg (status none). Geeft een foutmelding
 * terug, of null. `criteria` (het antwoord van de docent) wordt nooit aangeraakt.
 */
function saveRubric(PDO $db, int $assignmentId, int $gameId, ?array $rubric, ?int $userId, string $source = 'operator'): ?string {
    $assignment = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$assignment) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    if ($rubric === null) {
        $db->prepare("UPDATE assignments SET ai_rubric = NULL, ai_rubric_status = 'none' WHERE id = ? AND game_id = ?")->execute([$assignmentId, $gameId]);
        logAudit($db, $userId, 'ASSIGNMENT_RUBRIC_SAVE', "Rubric van opdracht #{$assignment['assignment_number']} (ID $assignmentId, spel #$gameId) verwijderd");
        return null;
    }
    if ($error = validateRubric($rubric)) {
        return $error;
    }
    $json = json_encode(normalizeRubric($rubric), JSON_UNESCAPED_UNICODE);
    $db->prepare("UPDATE assignments SET ai_rubric = ?, ai_rubric_status = 'draft' WHERE id = ? AND game_id = ?")->execute([$json, $assignmentId, $gameId]);
    recordRubricVersion($db, $gameId, $assignmentId, $rubric, $source, null, $userId);
    logAudit($db, $userId, 'ASSIGNMENT_RUBRIC_SAVE', "Rubric van opdracht #{$assignment['assignment_number']} (ID $assignmentId, spel #$gameId) opgeslagen als concept ($source)");
    return null;
}

/**
 * Keurt de opgeslagen rubric goed (alleen als die geldig is). Geeft een foutmelding terug, of null.
 */
function approveRubric(PDO $db, int $assignmentId, int $gameId, ?int $userId): ?string {
    $assignment = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$assignment) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    $rubric = decodeRubric($assignment['ai_rubric']);
    if ($rubric === null) {
        return 'Er is nog geen rubric om goed te keuren.';
    }
    if ($error = validateRubric($rubric)) {
        return "De rubric is niet geldig: $error";
    }
    $db->prepare("UPDATE assignments SET ai_rubric_status = 'approved' WHERE id = ? AND game_id = ?")->execute([$assignmentId, $gameId]);
    logAudit($db, $userId, 'ASSIGNMENT_RUBRIC_APPROVE', "Rubric van opdracht #{$assignment['assignment_number']} (ID $assignmentId, spel #$gameId) goedgekeurd");
    return null;
}

/**
 * Status van de rubric nadat de docent de opdracht opslaat: een goedgekeurde rubric gaat terug naar
 * concept als de instructie of de criteria (het antwoord) veranderd zijn.
 */
function rubricStatusAfterEdit(array $old, array $new): string {
    $status = $old['ai_rubric_status'] ?? 'none';
    if ($status !== 'approved') {
        return $status;
    }
    foreach (['instruction', 'criteria'] as $field) {
        if (trim((string)($old[$field] ?? '')) !== trim((string)($new[$field] ?? ''))) {
            return 'draft';
        }
    }
    return 'approved';
}

// ---------------------------------------------------------------------------
// Openstaande taken voor de agent (get_pending)
// ---------------------------------------------------------------------------

/**
 * Berichten van een level voor de agent: team, docent en AI, nooit suggesties. Geen namen.
 */
function aiTaskMessages(PDO $db, int $teamId, int $level): array {
    $stmt = $db->prepare("SELECT id, sender, created_at, message FROM team_messages
        WHERE team_id = ? AND assignment_number = ? AND sender IN ('team', 'teacher', 'ai') ORDER BY created_at ASC, id ASC");
    $stmt->execute([$teamId, $level]);
    return array_map(function ($m) {
        return ['id' => (int)$m['id'], 'sender' => $m['sender'], 'time' => $m['created_at'], 'text' => $m['message']];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Aantal beoordeelde antwoorden en vragen van dit team op dit level in de laatste 10 minuten.
 */
function aiRecentCounts(PDO $db, int $teamId, int $level): array {
    $stmt = $db->prepare("SELECT intent, COUNT(*) FROM ai_evaluations
        WHERE team_id = ? AND assignment_number = ? AND intent IN ('antwoord', 'vraag')
        AND decision NOT IN ('stale', 'ignored') AND created_at > datetime('now', ?)
        GROUP BY intent");
    $stmt->execute([$teamId, $level, '-' . AI_RECENT_MINUTES . ' minutes']);
    $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['attempts' => (int)($counts['antwoord'] ?? 0), 'questions' => (int)($counts['vraag'] ?? 0)];
}

function hasOpenEscalation(PDO $db, int $teamId, int $level): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM ai_evaluations WHERE team_id = ? AND assignment_number = ? AND decision = 'escalate' AND resolved_at IS NULL");
    $stmt->execute([$teamId, $level]);
    return $stmt->fetchColumn() > 0;
}

/**
 * Blokkeert een openstaande escalatie de AI voor dit team/level? Normaal blokkeert ELKE open escalatie: de AI
 * doet niets tot een operator hem afhandelt. Staat de spelschakelaar "AI beslist zelf" aan
 * (`games.ai_escalation_nonblocking`, $autonomous), dan blokkeert NIETS meer: de agent maakt in die modus geen
 * escalaties meer (policy.autonomous() in de agent), en wat er nog aan oude of foutmeldings-escalaties open
 * staat (een modelfout blijft een escalatie) mag het team niet tegenhouden. Een open escalatie blijft wel als
 * melding in Berichten en het logboek staan.
 */
function aiEscalationBlocks(PDO $db, int $teamId, int $level, bool $autonomous): bool {
    if ($autonomous) {
        return false;
    }
    return hasOpenEscalation($db, $teamId, $level);
}

function getTeamProgress(PDO $db, int $teamId, int $level): ?array {
    $stmt = $db->prepare("SELECT * FROM ai_team_progress WHERE team_id = ? AND assignment_number = ?");
    $stmt->execute([$teamId, $level]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $aspects = json_decode((string)$row['aspects_json'], true);
    return [
        'aspects' => is_array($aspects) ? $aspects : [],
        'summary' => (string)$row['summary'],
        'last_message_id' => $row['last_message_id'] === null ? null : (int)$row['last_message_id'],
        'updated_at' => $row['updated_at'],
    ];
}

/**
 * De dialoog met de opdracht-assistent (kind 'design'): gaat als verduidelijking naar de beoordelaar en terug naar de
 * assistent. Vragen van de AI-leerronde (kind 'learn') horen er bewust niet bij: een antwoord daarop mag het lopende
 * spel pas veranderen via een rubric die gemeten en door een operator overgenomen is (assignmentDialogAll()).
 */
function assignmentDialog(PDO $db, int $assignmentId): array {
    $stmt = $db->prepare("SELECT id, role, message, created_at FROM assignment_ai_dialog WHERE assignment_id = ? AND COALESCE(kind, 'design') = 'design' ORDER BY id ASC");
    $stmt->execute([$assignmentId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * FROM/WHERE voor de wachtrij van de AI: teams waarvan het laatste teambericht nog geen reactie (docent, AI
 * of suggestie) en nog geen (niet-verouderde) beoordeling heeft, in lopende of gepauzeerde spellen, met
 * AI-modus ≠ off, en waarvoor een operator de AI niet heeft geannuleerd. Gedeeld door aiPendingTasks(),
 * aiQueueStats() en aiActivity(); `tm` is dat laatste bericht.
 */
function aiWaitingSql(): string {
    return "FROM teams t
        JOIN games g ON g.id = t.game_id
        JOIN assignments a ON a.game_id = t.game_id AND a.assignment_number = t.current_level
        JOIN team_messages tm ON tm.id = (SELECT MAX(id) FROM team_messages WHERE team_id = t.id AND assignment_number = t.current_level AND sender = 'team')
        WHERE " . effectiveStatusSql('g') . " IN ('running', 'paused')
        AND COALESCE(t.ai_mode, 'suggest') != 'off'
        AND tm.id > COALESCE(t.ai_cancelled_message_id, 0)
        AND NOT EXISTS (SELECT 1 FROM team_messages r WHERE r.team_id = t.id AND r.assignment_number = t.current_level
                        AND r.sender IN ('teacher', 'ai', 'suggestion') AND r.id > tm.id)
        AND NOT EXISTS (SELECT 1 FROM ai_evaluations e WHERE e.team_id = t.id AND e.message_id = tm.id AND e.decision != 'stale')";
}

/**
 * De wachtrij van de AI zonder de teams die een agent nu verwerkt (actieve claim), oudste bericht eerst.
 * Per team alles wat de agent nodig heeft. $limit: alleen de eerste zoveel (de agent haalt zo vlak voor
 * elk team een verse lijst op, zonder elke keer alle chats).
 */
function aiPendingTasks(PDO $db, ?int $limit = null): array {
    $stmt = $db->prepare("
        SELECT t.id AS team_id, t.team_name, t.game_id, t.current_level, t.ai_mode,
               " . effectiveStatusSql('g') . " AS game_status, g.ai_max_attempts, g.ai_max_questions, g.ai_grade_without_rubric, g.ai_escalation_nonblocking,
               a.id AS assignment_id, a.title AS assignment_title, a.description, a.instruction, a.criteria, a.time_limit,
               a.ai_rubric, a.ai_rubric_status, a.ai_auto_allowed,
               tm.id AS message_id, tm.created_at AS message_time
        " . aiWaitingSql() . "
        AND (t.ai_processing_at IS NULL OR t.ai_processing_at <= datetime('now', ?))
        ORDER BY tm.created_at ASC, tm.id ASC" . ($limit !== null ? ' LIMIT ' . max(1, $limit) : '')
    );
    $stmt->execute(['-' . AI_CLAIM_MINUTES . ' minutes']);
    $tasks = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $teamId = (int)$row['team_id'];
        $level = (int)$row['current_level'];
        $counts = aiRecentCounts($db, $teamId, $level);
        $tasks[] = [
            'team_id' => $teamId,
            'team_name' => $row['team_name'], // alleen voor logging; gaat nooit naar het model
            'game_id' => (int)$row['game_id'],
            'game_status' => $row['game_status'],
            'current_level' => $level,
            'assignment_id' => (int)$row['assignment_id'],
            'assignment_title' => $row['assignment_title'],
            'description' => (string)$row['description'],
            'instruction' => (string)$row['instruction'],
            'criteria' => (string)$row['criteria'],
            'time_limit' => (int)$row['time_limit'],
            'message_id' => (int)$row['message_id'],
            'message_time' => $row['message_time'],
            'ai_mode' => $row['ai_mode'] ?: 'suggest',
            'ai_auto_allowed' => (int)$row['ai_auto_allowed'] === 1,
            'grade_without_rubric' => (int)($row['ai_grade_without_rubric'] ?? 0) === 1,
            // "AI beslist zelf": de agent escaleert dan niet meer maar beslist met needs_review (policy.autonomous())
            'autonomous' => (int)($row['ai_escalation_nonblocking'] ?? 0) === 1,
            'rubric' => decodeRubric($row['ai_rubric']),
            // Terug bij submit_evaluation: tegen welke rubric deze beoordeling liep (ai_evaluations.rubric_hash)
            'rubric_hash' => rubricHash(decodeRubric($row['ai_rubric'])),
            'rubric_status' => $row['ai_rubric_status'] ?: 'none',
            'clarifications' => array_map(function ($d) {
                return ['role' => $d['role'], 'message' => $d['message']];
            }, assignmentDialog($db, (int)$row['assignment_id'])),
            'recent_attempts' => $counts['attempts'],
            'recent_questions' => $counts['questions'],
            'max_attempts' => (int)($row['ai_max_attempts'] ?? 5),
            'max_questions' => (int)($row['ai_max_questions'] ?? 5),
            'escalation_open' => aiEscalationBlocks($db, $teamId, $level, (int)($row['ai_escalation_nonblocking'] ?? 0) === 1),
            'progress' => getTeamProgress($db, $teamId, $level),
            'messages' => aiTaskMessages($db, $teamId, $level),
        ];
    }
    return $tasks;
}

/**
 * Hoe druk de AI het spel heeft: teams in de wachtrij (ook die een agent nu verwerkt), hoe lang het oudste
 * bericht al wacht, en over het afgelopen uur het aantal beoordelingen, de gemiddelde reactietijd (bericht
 * → beoordeling, inclusief wachten) en de gemiddelde verwerkingstijd van de agent. Tijden in seconden;
 * null als er niets is.
 */
function aiQueueStats(PDO $db, int $gameId): array {
    $stmt = $db->prepare("SELECT COUNT(*) AS waiting, MAX(strftime('%s', 'now') - strftime('%s', tm.created_at)) AS oldest
        " . aiWaitingSql() . " AND t.game_id = ?");
    $stmt->execute([$gameId]);
    $queue = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $db->prepare("SELECT COUNT(*) AS n, AVG(strftime('%s', e.created_at) - strftime('%s', tm.created_at)) AS response,
            AVG(e.duration_ms) AS duration
        FROM ai_evaluations e
        JOIN team_messages tm ON tm.id = e.message_id
        WHERE e.game_id = ? AND e.decision != 'stale' AND e.created_at > datetime('now', '-60 minutes')");
    $stmt->execute([$gameId]);
    $recent = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'waiting' => (int)$queue['waiting'],
        'oldest_seconds' => $queue['oldest'] !== null ? max(0, (int)$queue['oldest']) : null,
        'evaluated' => (int)$recent['n'],
        'avg_response_seconds' => $recent['response'] !== null ? max(0, (int)round((float)$recent['response'])) : null,
        'avg_processing_seconds' => $recent['duration'] !== null ? (int)round((float)$recent['duration'] / 1000) : null,
    ];
}

// Wacht het oudste bericht langer dan dit (seconden), dan kleurt de tegel op het dashboard oranje
const AI_QUEUE_WARNING_SECONDS = 300;

/**
 * Tekst voor de tegel "Wacht op AI" op het dashboard (ook voor de live update): aantal, oudste wachttijd,
 * gemiddelden van het afgelopen uur en of het achterloopt.
 */
function aiQueueSummary(array $stats): array {
    $average = $stats['avg_response_seconds'] === null
        ? 'Nog geen beoordelingen in het afgelopen uur'
        : 'Gem. reactie ' . formatWaitSeconds($stats['avg_response_seconds'])
            . ($stats['avg_processing_seconds'] !== null ? ', waarvan verwerking ' . formatWaitSeconds($stats['avg_processing_seconds']) : '')
            . ' (' . $stats['evaluated'] . ' in het afgelopen uur)';
    return [
        'count' => $stats['waiting'],
        'oldest' => $stats['oldest_seconds'] === null ? 'Niemand wacht' : 'Oudste wacht ' . formatWaitSeconds($stats['oldest_seconds']),
        'average' => $average,
        'warning' => $stats['oldest_seconds'] !== null && $stats['oldest_seconds'] >= AI_QUEUE_WARNING_SECONDS,
    ];
}

/**
 * Korte duur voor het dashboard: "45 s", "3 min", "1 u 5 min".
 */
function formatWaitSeconds(int $seconds): string {
    if ($seconds < 60) {
        return $seconds . ' s';
    }
    $minutes = intdiv($seconds, 60);
    if ($minutes < 60) {
        return $minutes . ' min';
    }
    return intdiv($minutes, 60) . ' u' . ($minutes % 60 ? ' ' . ($minutes % 60) . ' min' : '');
}

/**
 * Claimt een team voor een agent (lock van 5 minuten, of verlengen door dezelfde agent). Weigert als een
 * operator de AI voor het laatste teambericht heeft geannuleerd: zo stopt een agent die al bezig is bij
 * zijn volgende verlenging.
 */
function claimTeam(PDO $db, int $teamId, string $agentId): bool {
    $stmt = $db->prepare("UPDATE teams SET ai_processing_by = ?, ai_processing_at = datetime('now')
        WHERE id = ? AND (ai_processing_at IS NULL OR ai_processing_at <= datetime('now', ?) OR ai_processing_by = ?)
        AND (ai_cancelled_message_id IS NULL OR ai_cancelled_message_id < COALESCE((SELECT MAX(id) FROM team_messages
            WHERE team_id = teams.id AND assignment_number = teams.current_level AND sender = 'team'), 0))");
    $stmt->execute([$agentId, $teamId, '-' . AI_CLAIM_MINUTES . ' minutes', $agentId]);
    return $stmt->rowCount() > 0;
}

function releaseTeam(PDO $db, int $teamId, string $agentId): void {
    $db->prepare("UPDATE teams SET ai_processing_by = NULL, ai_processing_at = NULL WHERE id = ? AND ai_processing_by = ?")->execute([$teamId, $agentId]);
}

/**
 * Wat de AI nu doet met het laatste bericht van een team: 'processing' (een agent heeft het team geclaimd),
 * 'queued' (staat in de wachtrij) of null (niets: beantwoord, beoordeeld, AI uit of geannuleerd).
 */
function aiActivity(PDO $db, int $teamId): ?string {
    $stmt = $db->prepare("SELECT t.ai_processing_by IS NOT NULL AND t.ai_processing_at > datetime('now', ?) " . aiWaitingSql() . " AND t.id = ?");
    $stmt->execute(['-' . AI_CLAIM_MINUTES . ' minutes', $teamId]);
    $busy = $stmt->fetchColumn();
    if ($busy === false) {
        return null;
    }
    return (int)$busy === 1 ? 'processing' : 'queued';
}

/**
 * Een operator annuleert de AI voor het laatste teambericht (hij antwoordt zelf). Het bericht verdwijnt uit
 * de wachtrij, de claim vervalt en een agent die er nog mee bezig is, stopt bij zijn volgende verlenging of
 * krijgt bij het indienen een 409. Een nieuw teambericht gaat weer gewoon naar de AI.
 */
function cancelAiTask(PDO $db, int $teamId, ?int $userId): bool {
    if (aiActivity($db, $teamId) === null) {
        return false;
    }
    $stmt = $db->prepare("SELECT MAX(tm.id) FROM team_messages tm JOIN teams t ON t.id = tm.team_id
        WHERE tm.team_id = ? AND tm.assignment_number = t.current_level AND tm.sender = 'team'");
    $stmt->execute([$teamId]);
    $messageId = (int)$stmt->fetchColumn();
    $db->prepare("UPDATE teams SET ai_cancelled_message_id = ?, ai_processing_by = NULL, ai_processing_at = NULL WHERE id = ?")
       ->execute([$messageId, $teamId]);
    logAudit($db, $userId, 'AI_CANCEL', "AI-beoordeling van bericht ID $messageId van team ID $teamId geannuleerd");
    return true;
}

// ---------------------------------------------------------------------------
// Serverregels: wat mag de AI?
// ---------------------------------------------------------------------------

/**
 * Mag de AI deze opdracht automatisch beoordelen (antwoorden/level-up), of hooguit een suggestie doen?
 * Normaal is een GOEDGEKEURDE rubric nodig. Maar staat de spelschakelaar `grade_without_rubric` aan en heeft
 * de opdracht een ingevulde criteria (het modelantwoord), dan telt die criteria ook als maatstaf. Dezelfde
 * regel geldt in de agent (effective_mode() in policy.py) en wordt hier door de server opnieuw gecontroleerd.
 */
function aiGradeable(array $ctx): bool {
    if (($ctx['rubric_status'] ?? 'none') === 'approved') {
        return true;
    }
    return !empty($ctx['grade_without_rubric']) && !empty($ctx['has_criteria']);
}

/**
 * Bijgestelde beslissing. $ctx: game_status, ai_mode, ai_auto_allowed, rubric_status, escalation_open,
 * grade_without_rubric (spelschakelaar), has_criteria (opdracht heeft een modelantwoord), hard_flag (het
 * voorfilter of de validator zag manipulatie), autonomous (spelschakelaar "AI beslist zelf").
 * De uitkomst is nooit hoger dan gevraagd (ignored < suggest < reply < level_up); escalate blijft escalate.
 */
function allowedDecision(array $ctx, string $requested): string {
    if ($requested === 'escalate') {
        return 'escalate';
    }
    if (!isset(AI_DECISION_RANK[$requested])) {
        return 'suggest';
    }
    $mode = $ctx['ai_mode'] ?? 'suggest';
    $status = $ctx['game_status'] ?? '';
    if ($requested === 'ignored' || $mode === 'off' || !in_array($status, ['running', 'paused'], true)) {
        return 'ignored';
    }
    $max = 'level_up';
    if ($mode === 'reply' || ($mode === 'auto' && empty($ctx['ai_auto_allowed']))) {
        $max = 'reply';
    }
    // Zonder een maatstaf (goedgekeurde rubric, of een criteria met de schakelaar aan) hooguit een suggestie
    if (!in_array($mode, ['reply', 'auto'], true) || $status !== 'running'
        || !aiGradeable($ctx) || !empty($ctx['escalation_open'])) {
        $max = 'suggest';
    }
    // Manipulatie: nooit een level-up op een mogelijk bespeeld oordeel. Normaal hoort dit een escalatie te zijn
    // (de agent doet dat zelf); vraagt de agent toch iets anders, dan hooguit een suggestie. Met "AI beslist
    // zelf" stuurt de agent het team een vaste afwijzing: een reactie mag dan, een level-up nog steeds niet.
    if (!empty($ctx['hard_flag'])) {
        $cap = empty($ctx['autonomous']) ? 'suggest' : 'reply';
        if (AI_DECISION_RANK[$cap] < AI_DECISION_RANK[$max]) {
            $max = $cap;
        }
    }
    return AI_DECISION_RANK[$requested] <= AI_DECISION_RANK[$max] ? $requested : $max;
}

// ---------------------------------------------------------------------------
// Tussenstand per team per level
// ---------------------------------------------------------------------------

/**
 * Tekst voor de citaat-check: kleine letters, aanhalingstekens weg, witruimte samengevoegd.
 */
function normalizeQuoteText(string $text): string {
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    $text = str_replace(['"', "'", '“', '”', '„', '‘', '’', '‚', '«', '»', '`', '´'], '', $text);
    return trim(preg_replace('/\s+/u', ' ', $text));
}

/**
 * Staat het citaat echt in dat teambericht van dit team en dit level?
 */
function quoteInTeamMessage(PDO $db, int $teamId, int $level, int $messageId, string $quote): bool {
    $needle = normalizeQuoteText($quote);
    if ($needle === '' || $messageId <= 0) {
        return false;
    }
    $stmt = $db->prepare("SELECT message FROM team_messages WHERE id = ? AND team_id = ? AND assignment_number = ? AND sender = 'team'");
    $stmt->execute([$messageId, $teamId, $level]);
    $message = $stmt->fetchColumn();
    return $message !== false && strpos(normalizeQuoteText((string)$message), $needle) !== false;
}

/**
 * Werkt de tussenstand bij: per aspect het laatste standpunt van het team, met een citaat dat echt in het
 * genoemde teambericht van dit team en dit level staat. Alleen een aspect met een citaat uit een nieuwer
 * bericht verandert, ook omlaag (het team zegt er iets fouts over en gaat de verkeerde kant op). Een aspect
 * zonder (geldig) citaat verandert niet: gaat een later bericht over iets anders, dan blijft het staan
 * (teams geven hun antwoord vaak in delen). Hetzelfde bericht opnieuw beoordeeld: alleen omhoog.
 */
function updateTeamProgress(PDO $db, int $teamId, int $level, array $aspects, ?string $summary, int $messageId): void {
    $team = $db->prepare("SELECT game_id FROM teams WHERE id = ?");
    $team->execute([$teamId]);
    $gameId = $team->fetchColumn();
    if ($gameId === false) {
        return;
    }
    $current = getTeamProgress($db, $teamId, $level);
    $byName = [];
    foreach ($current['aspects'] ?? [] as $a) {
        $byName[normalizeQuoteText((string)($a['naam'] ?? ''))] = $a;
    }
    foreach ($aspects as $a) {
        if (!is_array($a) || !isset($a['naam'], $a['niveau'], $a['bewijs'], $a['bericht']) || !in_array($a['niveau'], AI_VERDICTS, true)) {
            continue;
        }
        $key = normalizeQuoteText((string)$a['naam']);
        $msgId = (int)$a['bericht'];
        if ($key === '' || !quoteInTeamMessage($db, $teamId, $level, $msgId, (string)$a['bewijs'])) {
            continue;
        }
        if (isset($byName[$key])) {
            $rank = array_flip(AI_VERDICTS);
            $oldMsg = (int)$byName[$key]['bericht'];
            if ($msgId < $oldMsg || ($msgId === $oldMsg && $rank[$a['niveau']] < $rank[$byName[$key]['niveau']])) {
                continue; // er staat al een nieuwer standpunt, of hetzelfde bericht hoger
            }
        }
        $byName[$key] = ['naam' => trim((string)$a['naam']), 'niveau' => $a['niveau'], 'bewijs' => (string)$a['bewijs'], 'bericht' => $msgId];
    }
    $summary = $summary !== null && trim($summary) !== '' ? textCut(trim($summary), AI_TEXT_MAX_LENGTH) : ($current['summary'] ?? '');
    $db->prepare("INSERT INTO ai_team_progress (game_id, team_id, assignment_number, aspects_json, summary, last_message_id, updated_at)
                  VALUES (?, ?, ?, ?, ?, ?, datetime('now'))
                  ON CONFLICT(team_id, assignment_number) DO UPDATE SET aspects_json = excluded.aspects_json,
                  summary = excluded.summary, last_message_id = excluded.last_message_id, updated_at = excluded.updated_at")
       ->execute([(int)$gameId, $teamId, $level, json_encode(array_values($byName), JSON_UNESCAPED_UNICODE), $summary, $messageId]);
}

function clearTeamProgress(PDO $db, int $teamId, int $level, ?int $userId = null): bool {
    $stmt = $db->prepare("DELETE FROM ai_team_progress WHERE team_id = ? AND assignment_number = ?");
    $stmt->execute([$teamId, $level]);
    if ($stmt->rowCount() > 0) {
        logAudit($db, $userId, 'AI_PROGRESS_CLEAR', "AI-tussenstand van team ID $teamId op level $level gewist");
        return true;
    }
    return false;
}

// ---------------------------------------------------------------------------
// Beoordelingen indienen (submit_evaluation)
// ---------------------------------------------------------------------------

function aiString($value, int $max = AI_TEXT_MAX_LENGTH): string {
    return is_string($value) ? textCut(trim($value), $max) : '';
}

function aiJson($value): ?string {
    if ($value === null) {
        return null;
    }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($json === false) {
        return null;
    }
    // Afkappen zou ongeldige JSON geven; dan liever een melding
    return strlen($json) <= AI_JSON_MAX_BYTES ? $json : json_encode(['error' => 'Uitvoer te groot om op te slaan (' . strlen($json) . ' bytes)']);
}

/**
 * Vaste opmaak van een suggestie in de docentenchat. messages.php toont de beoordeling zelf via
 * ai_evaluation_id; deze tekst is het spoor in de database en de terugval.
 */
function formatSuggestion(array $e): string {
    $lines = [$e['decision'] === 'escalate' ? '🙋 Operator nodig (AI)' : '🤖 AI-suggestie'];
    $lines[] = 'Intentie: ' . $e['intent'];
    if ($e['verdict']) {
        $lines[] = 'Oordeel: ' . $e['verdict'] . (in_array($e['verdict'], ['voldoende', 'goed'], true) ? ' → level-up-advies' : '');
    }
    if ($e['reason'] !== '') {
        $lines[] = 'Reden: ' . $e['reason'];
    }
    if ($e['reply_text'] !== '') {
        $lines[] = 'Voorgestelde reactie:';
        $lines[] = $e['reply_text'];
    }
    return implode("\n", $lines);
}

/**
 * Oudere AI-suggesties van dit level verdwijnen uit de chat zodra de AI iets nieuws zegt; een open escalatie
 * blijft staan (met haar knoppen). De beoordelingen blijven in ai_evaluations (ai_log.php) en hun aspecten
 * in de tussenstand. Berichten die het team zag (sender 'ai') blijven altijd staan.
 */
function clearOldSuggestions(PDO $db, int $teamId, int $level): void {
    $db->prepare("DELETE FROM team_messages WHERE team_id = ? AND assignment_number = ? AND sender = 'suggestion'
        AND (ai_evaluation_id IS NULL OR ai_evaluation_id NOT IN (SELECT id FROM ai_evaluations WHERE decision = 'escalate' AND resolved_at IS NULL))")
       ->execute([$teamId, $level]);
}

function insertTeamMessage(PDO $db, int $teamId, int $level, string $sender, string $message, ?int $evaluationId = null): void {
    $db->prepare("INSERT INTO team_messages (team_id, assignment_number, sender, message, is_read, ai_evaluation_id) VALUES (?, ?, ?, ?, 0, ?)")
       ->execute([$teamId, $level, $sender, $message, $evaluationId]);
}

/**
 * Verwerkt een beoordeling van de agent. Geeft ['status' => HTTP-code, ...] terug: bij 200 ook
 * 'decision' (wat er echt is uitgevoerd) en 'evaluation_id', anders 'error'.
 */
function submitEvaluation(PDO $db, array $p): array {
    $agentId = aiString($p['agent_id'] ?? '', 100);
    $teamId = (int)($p['team_id'] ?? 0);
    $level = (int)($p['level'] ?? 0);
    $messageId = (int)($p['message_id'] ?? 0);
    $intent = $p['intent'] ?? '';
    $requested = $p['decision'] ?? '';
    $verdict = $p['verdict'] ?? null;
    if ($agentId === '' || $teamId <= 0 || $level <= 0 || $messageId <= 0) {
        return ['status' => 400, 'error' => 'agent_id, team_id, level en message_id zijn verplicht'];
    }
    if (!in_array($intent, AI_INTENTS, true) || !in_array($requested, AI_DECISIONS, true)) {
        return ['status' => 400, 'error' => 'Ongeldige intent of decision'];
    }
    if ($verdict !== null && !in_array($verdict, AI_VERDICTS, true)) {
        return ['status' => 400, 'error' => 'Ongeldig verdict'];
    }
    if ($intent !== 'antwoord') {
        $verdict = null; // een vraag of overig levert nooit een oordeel
    }
    if ($intent === 'vraag' && $requested === 'level_up') {
        $requested = 'reply'; // een vraag levert nooit een level-up
    }
    $stmt = $db->prepare("SELECT t.*, " . effectiveStatusSql('g') . " AS game_status, g.ai_grade_without_rubric, g.ai_escalation_nonblocking FROM teams t JOIN games g ON g.id = t.game_id WHERE t.id = ?");
    $stmt->execute([$teamId]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$team) {
        return ['status' => 404, 'error' => 'Team niet gevonden'];
    }
    if ((string)$team['ai_processing_by'] !== $agentId) {
        return ['status' => 409, 'error' => 'Dit team is niet door deze agent geclaimd'];
    }

    $currentLevel = (int)$team['current_level'];
    $stmt = $db->prepare("SELECT MAX(id) FROM team_messages WHERE team_id = ? AND assignment_number = ? AND sender = 'team'");
    $stmt->execute([$teamId, $currentLevel]);
    $lastMessage = (int)$stmt->fetchColumn();
    // Ook verouderd: een operator heeft de AI voor dit bericht geannuleerd
    $stale = $level !== $currentLevel || $messageId !== $lastMessage || $messageId <= (int)$team['ai_cancelled_message_id'];

    $assignment = null;
    if (!$stale) {
        $stmt = $db->prepare("SELECT * FROM assignments WHERE game_id = ? AND assignment_number = ?");
        $stmt->execute([(int)$team['game_id'], $level]);
        $assignment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $stale = $assignment === null;
    }
    // Hard = het voorfilter zag injectie of de validator manipulatie. Zo'n beoordeling krijgt escalation_hard = 1
    // (zichtbaar in het logboek) en mag nooit een level-up worden, wat de agent ook vraagt (allowedDecision()).
    // De validator-uitvoer kan genest zijn ({"vraag": …, "antwoord": …}) als een vraag alsnog als antwoord is
    // beoordeeld; de vlag staat dan in het antwoord-deel.
    $prefilter = is_array($p['prefilter'] ?? null) ? $p['prefilter'] : [];
    $validatorOut = is_array($p['validator_json'] ?? null) ? $p['validator_json'] : [];
    $validatorAnswer = is_array($validatorOut['antwoord'] ?? null) ? $validatorOut['antwoord'] : $validatorOut;
    $validatorAnswer = is_array($validatorAnswer['output'] ?? null) ? $validatorAnswer['output'] : $validatorAnswer;
    $escalationHard = !empty($prefilter['flag_injection']) || !empty($validatorAnswer['manipulatie_gedetecteerd']);
    // Spelschakelaar "AI beslist zelf": niets blokkeert, de agent escaleert niet meer (zie aiEscalationBlocks())
    $autonomous = (int)($team['ai_escalation_nonblocking'] ?? 0) === 1;
    $escalationOpen = !$stale && aiEscalationBlocks($db, $teamId, $level, $autonomous);
    $decision = $stale ? 'stale' : allowedDecision([
        'game_status' => $team['game_status'],
        'ai_mode' => $team['ai_mode'] ?: 'suggest',
        'ai_auto_allowed' => (int)$assignment['ai_auto_allowed'] === 1,
        'rubric_status' => $assignment['ai_rubric_status'] ?: 'none',
        'grade_without_rubric' => (int)($team['ai_grade_without_rubric'] ?? 0) === 1,
        'has_criteria' => trim((string)($assignment['criteria'] ?? '')) !== '',
        'escalation_open' => $escalationOpen,
        'hard_flag' => $escalationHard,
        'autonomous' => $autonomous,
    ], $requested);
    // De agent ging door waar hij normaal een operator had gevraagd (alleen met "AI beslist zelf"): markering
    // voor het nakijken achteraf in ai_log.php. Alleen zinvol bij iets dat het team bereikte of een level
    // veranderde; een suggestie of escalatie ziet de operator toch al.
    $needsReview = !$stale && !empty($p['needs_review']) && in_array($decision, ['reply', 'level_up'], true);
    // De AI zelf ging stuk (model, ongeldige uitvoer, crash in de agent): los bewaard, zodat de operator het ziet
    // op de tegel "AI-fout" en in ai_log.php?fout=1, ook als het team met "AI beslist zelf" alleen een melding kreeg
    $aiError = aiString($p['error'] ?? '', 500);

    $replyText = aiString($p['reply_text'] ?? '');
    $reason = aiString($p['reason'] ?? '');
    if (in_array($decision, ['reply', 'level_up'], true) && $replyText === '') {
        $decision = 'suggest'; // zonder tekst valt er niets naar het team te sturen
    }
    $models = is_array($p['models'] ?? null) ? implode(', ', array_filter($p['models'], 'is_string')) : aiString($p['models'] ?? '', 500);
    $models = textCut($models, 500);
    // Tegen welke rubric de agent beoordeelde: de hash uit de taak (klopt ook als de rubric tijdens de beoordeling
    // veranderde). Zonder veld (een oudere agent) de hash van de rubric van nu. '' = er was geen rubric.
    if (is_string($p['rubric_hash'] ?? null) && preg_match('/^([0-9a-f]{64})?$/', $p['rubric_hash'])) {
        $rubricHash = $p['rubric_hash'];
    } else {
        $stmt = $db->prepare("SELECT ai_rubric FROM assignments WHERE game_id = ? AND assignment_number = ?");
        $stmt->execute([(int)$team['game_id'], $level]);
        $rubricHash = rubricHash(decodeRubric(($stmt->fetchColumn() ?: null)));
    }
    // Hash over de prompts van de agent: is een afwijking van vóór een promptwijziging?
    $agentVersion = aiString($p['agent_version'] ?? '', 64);

    $db->prepare("INSERT INTO ai_evaluations (game_id, team_id, team_name, assignment_number, message_id, intent, intent_json, helper_json,
                  assessor_json, validator_json, verdict, decision, reason, reply_text, escalation_reason, agent_id, models, duration_ms, escalation_hard, needs_review, ai_error,
                  rubric_hash, agent_version, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))")
       ->execute([(int)$team['game_id'], $teamId, $team['team_name'], $level, $messageId, $intent,
                  aiJson($p['intent_json'] ?? null), aiJson($p['helper_json'] ?? null), aiJson($p['assessor_json'] ?? null),
                  aiJson($p['validator_json'] ?? null), $verdict, $decision, $reason, $replyText,
                  $decision === 'escalate' ? ($reason !== '' ? $reason : 'Onzeker') : null,
                  $agentId, $models, isset($p['duration_ms']) ? (int)$p['duration_ms'] : null,
                  $escalationHard ? 1 : 0, $needsReview ? 1 : 0, $aiError !== '' ? $aiError : null,
                  $rubricHash, $agentVersion !== '' ? $agentVersion : null]);
    $evaluationId = (int)$db->lastInsertId();

    if ($stale) {
        releaseTeam($db, $teamId, $agentId);
        return ['status' => 200, 'decision' => 'stale', 'evaluation_id' => $evaluationId];
    }

    if ($intent === 'antwoord' && is_array($p['progress'] ?? null)) {
        updateTeamProgress($db, $teamId, $level, is_array($p['progress']['aspects'] ?? null) ? $p['progress']['aspects'] : [],
            is_string($p['progress']['summary'] ?? null) ? $p['progress']['summary'] : null, $messageId);
    }

    $e = ['intent' => $intent, 'verdict' => $verdict, 'decision' => $decision, 'reason' => $reason, 'reply_text' => $replyText];
    $who = "agent $agentId" . ($models !== '' ? ", model $models" : '');
    $where = "team ID $teamId, level $level, beoordeling #$evaluationId";
    $levelUpAdvice = in_array($verdict, ['voldoende', 'goed'], true);

    if ($decision !== 'ignored') {
        clearOldSuggestions($db, $teamId, $level);
    }
    switch ($decision) {
        case 'suggest':
        case 'escalate':
            insertTeamMessage($db, $teamId, $level, 'suggestion', formatSuggestion($e), $evaluationId);
            logAudit($db, null, $decision === 'escalate' ? 'AI_ESCALATE' : 'AI_SUGGEST', ($decision === 'escalate' ? 'Escalatie' : 'Suggestie') . " ($where, $who)");
            break;
        case 'reply':
            insertTeamMessage($db, $teamId, $level, 'ai', $replyText, $evaluationId);
            if ($levelUpAdvice) {
                // In reply beslist de docent over het level: advies in de docentenchat
                insertTeamMessage($db, $teamId, $level, 'suggestion', formatSuggestion(['decision' => 'suggest', 'reason' => $reason, 'reply_text' => ''] + $e), $evaluationId);
            }
            logAudit($db, null, 'AI_REPLY', "AI-reactie aan het team ($where, $who)" . ($levelUpAdvice ? ', met level-up-advies' : '') . ($needsReview ? ', nakijken' : ''));
            break;
        case 'level_up':
            if (!levelUp($db, $teamId, null)) {
                // Kan niet (bijv. al op Finish): dan alleen een suggestie
                $db->prepare("UPDATE ai_evaluations SET decision = 'suggest' WHERE id = ?")->execute([$evaluationId]);
                $e['decision'] = $decision = 'suggest';
                insertTeamMessage($db, $teamId, $level, 'suggestion', formatSuggestion($e), $evaluationId);
                logAudit($db, null, 'AI_SUGGEST', "Suggestie, level-up niet mogelijk ($where, $who)");
                break;
            }
            // Feedback op het nieuwe level, zodat het team hem ziet
            insertTeamMessage($db, $teamId, $level + 1, 'ai', $replyText, $evaluationId);
            logAudit($db, null, 'AI_LEVEL_UP', "AI zette het team een level omhoog ($where, $who)" . ($needsReview ? ', nakijken' : ''));
            break;
    }
    releaseTeam($db, $teamId, $agentId);
    return ['status' => 200, 'decision' => $decision, 'evaluation_id' => $evaluationId];
}

// ---------------------------------------------------------------------------
// Escalaties
// ---------------------------------------------------------------------------

/**
 * Sluit de open escalaties van een team op een level (docent antwoordt, level verandert of een
 * escalatieknop). $teacherVerdict: 'agree' | 'disagree' | null. Geeft het aantal gesloten escalaties.
 */
function resolveEscalations(PDO $db, int $teamId, int $level, ?int $userId, ?string $teacherVerdict = null): int {
    // "AI had gelijk" wist een eerdere reden bij "ongelijk" (zelfde regel als setTeacherVerdict())
    $stmt = $db->prepare("UPDATE ai_evaluations SET resolved_by = ?, resolved_at = datetime('now'), teacher_verdict = COALESCE(?, teacher_verdict),
        teacher_verdict_reason = CASE WHEN ? = 'agree' THEN NULL ELSE teacher_verdict_reason END,
        teacher_verdict_note = CASE WHEN ? = 'agree' THEN NULL ELSE teacher_verdict_note END
        WHERE team_id = ? AND assignment_number = ? AND decision = 'escalate' AND resolved_at IS NULL");
    $stmt->execute([$userId, $teacherVerdict, $teacherVerdict, $teacherVerdict, $teamId, $level]);
    return $stmt->rowCount();
}

/**
 * Beoordelingen om na te kijken: de AI ging door waar ze normaal een operator had gevraagd ("AI beslist
 * zelf") en nog niemand heeft er "AI had gelijk/ongelijk" op gezet. Dat oordeel is het nakijken: daarna
 * telt de beoordeling niet meer mee. Voor de tegel op het dashboard en de kop van ai_log.php.
 */
function countNeedsReview(PDO $db, int $gameId): int {
    $stmt = $db->prepare("SELECT COUNT(*) FROM ai_evaluations WHERE game_id = ? AND needs_review = 1 AND teacher_verdict IS NULL");
    $stmt->execute([$gameId]);
    return (int)$stmt->fetchColumn();
}

/**
 * AI-fouten die nog niemand zag: de agent of het model ging stuk bij deze beoordeling (ai_error) en de operator
 * heeft hem nog niet afgehandeld (escalatie open) of nagekeken (teacher_verdict). Met "AI beslist zelf" kreeg het
 * team alleen ERROR_TEXT; zonder zo'n telling zou de fout stilletjes tussen de Nakijken-regels verdwijnen. Voor de
 * tegel "AI-fout" op het dashboard (ook via AJAX) en de kop van ai_log.php.
 */
function countAiErrors(PDO $db, int $gameId): int {
    $stmt = $db->prepare("SELECT COUNT(*) FROM ai_evaluations WHERE game_id = ? AND ai_error IS NOT NULL AND teacher_verdict IS NULL AND resolved_at IS NULL");
    $stmt->execute([$gameId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Open escalaties per team in het spel (alleen het huidige level van elk team): [team_id => aantal].
 */
function openEscalationsByTeam(PDO $db, int $gameId): array {
    $stmt = $db->prepare("SELECT e.team_id, COUNT(*) FROM ai_evaluations e JOIN teams t ON t.id = e.team_id
        WHERE t.game_id = ? AND e.decision = 'escalate' AND e.resolved_at IS NULL AND e.assignment_number = t.current_level
        GROUP BY e.team_id");
    $stmt->execute([$gameId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * Aantal teams met een open escalatie ("🙋 Docent nodig").
 */
function countOpenEscalations(PDO $db, int $gameId): int {
    return count(openEscalationsByTeam($db, $gameId));
}

function findEvaluationInGame(PDO $db, int $id, int $gameId): ?array {
    $stmt = $db->prepare("SELECT * FROM ai_evaluations WHERE id = ? AND game_id = ?");
    $stmt->execute([$id, $gameId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Wat er mis was bij "AI had ongelijk" (ai_log.php); de AI-leerronde gebruikt het om de richting te kiezen
const AI_VERDICT_REASONS = [
    'te_streng' => 'Te streng: het antwoord was goed genoeg',
    'te_soepel' => 'Te soepel: het antwoord was niet goed genoeg',
    'verklapt' => 'De reactie gaf te veel weg',
    'intentie' => 'Vraag als antwoord gezien, of omgekeerd',
    'anders' => 'Iets anders',
];
const AI_VERDICT_NOTE_MAX_LENGTH = 500;

/**
 * Operator markeert een beoordeling als juist ('agree') of onjuist ('disagree') in ai_log.php. Bij 'disagree' mag
 * er een reden (een sleutel uit AI_VERDICT_REASONS, of null) en een notitie bij (tekst van de operator, afgekapt op
 * AI_VERDICT_NOTE_MAX_LENGTH); bij 'agree' worden beide gewist. Een onbekende reden: false, niets opgeslagen.
 * De notitie komt niet in de audit: het is vrije tekst die kan citeren uit een teambericht.
 */
function setTeacherVerdict(PDO $db, int $evaluationId, int $gameId, string $verdict, ?int $userId, ?string $reason = null, ?string $note = null): bool {
    if (!in_array($verdict, ['agree', 'disagree'], true) || !findEvaluationInGame($db, $evaluationId, $gameId)) {
        return false;
    }
    $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
    if ($reason !== null && !isset(AI_VERDICT_REASONS[$reason])) {
        return false;
    }
    $note = $note === null || trim($note) === '' ? null : textCut(trim($note), AI_VERDICT_NOTE_MAX_LENGTH);
    if ($verdict === 'agree') {
        $reason = $note = null;
    }
    $db->prepare("UPDATE ai_evaluations SET teacher_verdict = ?, teacher_verdict_reason = ?, teacher_verdict_note = ? WHERE id = ? AND game_id = ?")
       ->execute([$verdict, $reason, $note, $evaluationId, $gameId]);
    logAudit($db, $userId, 'AI_TEACHER_VERDICT', "AI-beoordeling #$evaluationId gemarkeerd als " . ($verdict === 'agree' ? 'juist' : 'onjuist')
        . ($reason !== null ? " (reden: $reason)" : '') . ($note !== null ? ', met notitie' : ''));
    return true;
}

// ---------------------------------------------------------------------------
// Opdracht-assistent
// ---------------------------------------------------------------------------

/**
 * Docent vraagt de AI om mee te kijken (alleen met instructie en criteria). Foutmelding of null.
 */
function requestDesign(PDO $db, int $assignmentId, int $gameId, ?int $userId): ?string {
    $a = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$a) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    if (trim((string)$a['instruction']) === '' || trim((string)$a['criteria']) === '') {
        return 'Vul eerst de instructie en de beoordelingscriteria (het antwoord) in en sla de opdracht op.';
    }
    if (!in_array($a['ai_design_status'] ?: 'idle', ['idle', 'failed'], true)) {
        return 'De AI is al met deze opdracht bezig.';
    }
    $db->prepare("UPDATE assignments SET ai_design_status = 'pending', ai_design_round = 0, ai_processing_by = NULL, ai_processing_at = NULL WHERE id = ?")->execute([$assignmentId]);
    logAudit($db, $userId, 'ASSIGNMENT_AI_REQUEST', "AI gevraagd mee te kijken bij opdracht #{$a['assignment_number']} (ID $assignmentId, spel #$gameId)");
    return null;
}

/**
 * Zet in één keer alle opdrachten van een spel die nog een rubric nodig hebben bij de opdracht-assistent in de
 * wachtrij (de agent verwerkt ze op de achtergrond, net als een losse aanvraag). Slaat opdrachten over die al
 * AI-klaar zijn, al een conceptrubric hebben, al in behandeling zijn, of waar instructie/criteria nog ontbreken.
 * Geeft de aantallen per categorie terug voor de melding. Verandert nooit een `criteria`.
 */
function requestDesignAll(PDO $db, int $gameId, ?int $userId): array {
    $stmt = $db->prepare("SELECT id, instruction, criteria, ai_rubric_status, ai_design_status FROM assignments WHERE game_id = ? ORDER BY assignment_number ASC");
    $stmt->execute([$gameId]);
    $counts = ['queued' => 0, 'busy' => 0, 'approved' => 0, 'has_draft' => 0, 'no_criteria' => 0];
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $design = $a['ai_design_status'] ?: 'idle';
        $rubric = $a['ai_rubric_status'] ?: 'none';
        // Eén categorie per opdracht, in volgorde van voorrang: al bezig > AI-klaar > concept > zonder antwoord
        if (in_array($design, ['pending', 'questions'], true)) {
            $counts['busy']++;
        } elseif ($rubric === 'approved') {
            $counts['approved']++;
        } elseif ($rubric === 'draft') {
            $counts['has_draft']++;
        } elseif (trim((string)$a['instruction']) === '' || trim((string)$a['criteria']) === '') {
            $counts['no_criteria']++;
        } else {
            $ids[] = (int)$a['id'];
        }
    }
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE assignments SET ai_design_status = 'pending', ai_design_round = 0, ai_processing_by = NULL, ai_processing_at = NULL WHERE id IN ($in)")->execute($ids);
        $counts['queued'] = count($ids);
        logAudit($db, $userId, 'ASSIGNMENT_AI_REQUEST_ALL', count($ids) . " opdrachten naar de opdracht-assistent (spel #$gameId)");
    }
    return $counts;
}

/**
 * Antwoord van de docent op de vragen van de AI; daarna een nieuwe ronde. Foutmelding of null.
 */
function addTeacherAnswer(PDO $db, int $assignmentId, int $gameId, string $message, ?int $userId): ?string {
    $a = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$a) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    $message = trim($message);
    if ($message === '') {
        return 'Typ eerst een antwoord.';
    }
    if (($a['ai_design_status'] ?? '') !== 'questions') {
        return 'De AI wacht niet op een antwoord.';
    }
    $db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message, teacher_id) VALUES (?, 'teacher', ?, ?)")
       ->execute([$assignmentId, textCut($message, AI_TEXT_MAX_LENGTH), $userId]);
    $db->prepare("UPDATE assignments SET ai_design_status = 'pending' WHERE id = ?")->execute([$assignmentId]);
    logAudit($db, $userId, 'ASSIGNMENT_AI_ANSWER', "Operator beantwoordde de vragen van de AI bij opdracht #{$a['assignment_number']} (ID $assignmentId)");
    return null;
}

/**
 * Opdrachten waar de AI naar moet kijken (pending, niet geclaimd), met de dialoog.
 */
function pendingDesignJobs(PDO $db): array {
    $stmt = $db->prepare("SELECT * FROM assignments WHERE ai_design_status = 'pending'
        AND (ai_processing_at IS NULL OR ai_processing_at <= datetime('now', ?)) ORDER BY id ASC");
    $stmt->execute(['-' . AI_CLAIM_MINUTES . ' minutes']);
    return array_map(function ($a) use ($db) {
        return [
            'assignment_id' => (int)$a['id'],
            'game_id' => (int)$a['game_id'],
            'assignment_number' => (int)$a['assignment_number'],
            'title' => (string)$a['title'],
            'description' => (string)$a['description'],
            'instruction' => (string)$a['instruction'],
            'criteria' => (string)$a['criteria'],
            'has_attachment' => !empty($a['artifact_file']),
            'rubric' => decodeRubric($a['ai_rubric']),
            'round' => (int)$a['ai_design_round'] + 1,
            'max_rounds' => AI_MAX_DESIGN_ROUNDS,
            'dialog' => array_map(function ($d) {
                return ['role' => $d['role'], 'message' => $d['message']];
            }, assignmentDialog($db, (int)$a['id'])),
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function claimDesign(PDO $db, int $assignmentId, string $agentId): bool {
    $stmt = $db->prepare("UPDATE assignments SET ai_processing_by = ?, ai_processing_at = datetime('now')
        WHERE id = ? AND ai_design_status = 'pending'
        AND (ai_processing_at IS NULL OR ai_processing_at <= datetime('now', ?) OR ai_processing_by = ?)");
    $stmt->execute([$agentId, $assignmentId, '-' . AI_CLAIM_MINUTES . ' minutes', $agentId]);
    return $stmt->rowCount() > 0;
}

/**
 * Uitkomst van de opdracht-assistent: {assignment_id, agent_id} plus `questions` (1–5 vragen),
 * `rubric` (voorstel, wordt concept) of `error` (status failed). `criteria` blijft altijd ongewijzigd.
 */
function submitDesign(PDO $db, array $p): array {
    $agentId = aiString($p['agent_id'] ?? '', 100);
    $assignmentId = (int)($p['assignment_id'] ?? 0);
    if ($agentId === '' || $assignmentId <= 0) {
        return ['status' => 400, 'error' => 'agent_id en assignment_id zijn verplicht'];
    }
    $stmt = $db->prepare("SELECT * FROM assignments WHERE id = ?");
    $stmt->execute([$assignmentId]);
    $a = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$a) {
        return ['status' => 404, 'error' => 'Opdracht niet gevonden'];
    }
    if ($a['ai_design_status'] !== 'pending' || (string)$a['ai_processing_by'] !== $agentId) {
        return ['status' => 409, 'error' => 'Deze opdracht is niet door deze agent geclaimd'];
    }
    $where = "opdracht #{$a['assignment_number']} (ID $assignmentId, spel #{$a['game_id']}), agent $agentId";
    $release = ", ai_processing_by = NULL, ai_processing_at = NULL";

    if (isset($p['error'])) {
        $db->prepare("UPDATE assignments SET ai_design_status = 'failed'$release WHERE id = ?")->execute([$assignmentId]);
        logAudit($db, null, 'ASSIGNMENT_AI_FAILED', "Opdracht-assistent mislukt bij $where");
        return ['status' => 200, 'result' => 'failed'];
    }

    if (isset($p['questions'])) {
        $questions = is_array($p['questions']) ? array_values(array_filter(array_map(function ($q) {
            return aiString($q, 1000);
        }, $p['questions']), function ($q) { return $q !== ''; })) : [];
        if (!$questions || count($questions) > AI_MAX_DESIGN_QUESTIONS) {
            return ['status' => 400, 'error' => 'Geef 1 tot ' . AI_MAX_DESIGN_QUESTIONS . ' vragen'];
        }
        if ((int)$a['ai_design_round'] >= AI_MAX_DESIGN_ROUNDS) {
            return ['status' => 400, 'error' => 'Na ' . AI_MAX_DESIGN_ROUNDS . ' vraagrondes alleen nog een rubric'];
        }
        $text = count($questions) === 1 ? $questions[0] : implode("\n", array_map(function ($q, $i) {
            return ($i + 1) . '. ' . $q;
        }, $questions, array_keys($questions)));
        $db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message) VALUES (?, 'ai', ?)")->execute([$assignmentId, $text]);
        $db->prepare("UPDATE assignments SET ai_design_status = 'questions', ai_design_round = ai_design_round + 1$release WHERE id = ?")->execute([$assignmentId]);
        logAudit($db, null, 'ASSIGNMENT_AI_QUESTIONS', count($questions) . " vragen van de opdracht-assistent bij $where");
        return ['status' => 200, 'result' => 'questions'];
    }

    if (isset($p['rubric'])) {
        if (!is_array($p['rubric'])) {
            return ['status' => 400, 'error' => 'De rubric moet een object zijn'];
        }
        if ($error = validateRubric($p['rubric'])) {
            return ['status' => 400, 'error' => "Ongeldige rubric: $error"];
        }
        $json = json_encode(normalizeRubric($p['rubric']), JSON_UNESCAPED_UNICODE);
        $db->prepare("UPDATE assignments SET ai_rubric = ?, ai_rubric_status = 'draft', ai_design_status = 'idle'$release WHERE id = ?")->execute([$json, $assignmentId]);
        recordRubricVersion($db, (int)$a['game_id'], $assignmentId, $p['rubric'], 'assistent', null, null);
        logAudit($db, null, 'ASSIGNMENT_AI_RUBRIC', "Rubric-voorstel van de opdracht-assistent bij $where");
        return ['status' => 200, 'result' => 'rubric'];
    }

    return ['status' => 400, 'error' => 'Geef questions, rubric of error mee'];
}

// ---------------------------------------------------------------------------
// AI-agentstatus (heartbeat)
// ---------------------------------------------------------------------------

function recordHeartbeat(PDO $db, string $agentId, bool $modelOk): void {
    $db->prepare("REPLACE INTO ai_service_status (agent_id, last_heartbeat, model_ok) VALUES (?, strftime('%s', 'now'), ?)")
       ->execute([$agentId, $modelOk ? 1 : 0]);
    // Hartslagen ouder dan 10 minuten opruimen
    $db->exec("DELETE FROM ai_service_status WHERE last_heartbeat < (strftime('%s', 'now') - 600)");
}

/**
 * 'active' als een agent in de laatste 120 s een hartslag stuurde met een werkend model, 'model_down'
 * als er wel agents zijn maar geen enkel model werkt, anders 'inactive'. Plus het aantal agents.
 */
function aiAgentStatus(PDO $db): array {
    $row = $db->query("SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN COALESCE(model_ok, 1) = 1 THEN 1 ELSE 0 END), 0) AS ok
        FROM ai_service_status WHERE last_heartbeat > (strftime('%s', 'now') - 120)")->fetch(PDO::FETCH_ASSOC);
    $n = (int)$row['n'];
    return ['status' => $n === 0 ? 'inactive' : ((int)$row['ok'] > 0 ? 'active' : 'model_down'), 'count' => $n];
}

// ---------------------------------------------------------------------------
// Taken van de AI-agent in worker_jobs: AI-replay en AI-leerronde
// ---------------------------------------------------------------------------
//
// Een taak in worker_jobs, maar uitgevoerd door de AI-agent (alleen die bereikt de modellen); de worker slaat
// deze typen over (AGENT_JOB_TYPES). De agent claimt de taak via api.php, krijgt de gegevens, meldt voortgang en
// levert een HTML-rapport in, dat net als een export bij Taken te downloaden is. Claimen, voortgang en afronden
// zijn voor beide typen dezelfde functies (claimAgentJob(), updateAgentJobProgress(), finishAgentJob()).

// Per type: naam in meldingen en audit, begin van de bestandsnaam van het rapport, "deze …" in foutmeldingen
const AGENT_JOBS = [
    'ai_replay' => ['label' => 'AI-replay', 'file' => 'ai-replay', 'noun' => 'deze replay'],
    'ai_learn' => ['label' => 'AI-leerronde', 'file' => 'ai-leerronde', 'noun' => 'deze leerronde'],
];
const AI_REPLAY_MAX_TEAMS = 10;
const AI_REPLAY_MAX_BYTES = 20 * 1024 * 1024;
// Zonder voortgangsmelding van de agent zo lang: de agent stopte, de taak is mislukt
const AI_REPLAY_ORPHAN_MINUTES = 10;

function agentJobInfo(string $type): array {
    if (!isset(AGENT_JOBS[$type])) {
        throw new InvalidArgumentException("Geen taak van de AI-agent: $type");
    }
    return AGENT_JOBS[$type];
}

/**
 * Claimt de oudste taak van dit type in de wachtrij voor deze agent en geeft de rij, of null. Een taak van dit type
 * zonder voortgang van de laatste AI_REPLAY_ORPHAN_MINUTES minuten (de agent stopte) mislukt eerst.
 */
function claimAgentJob(PDO $db, string $type, string $agentId): ?array {
    $info = agentJobInfo($type);
    $stmt = $db->prepare("UPDATE worker_jobs SET status = 'failed', message = ?,
        finished_at = datetime('now') WHERE type = ? AND status = 'running' AND (heartbeat_at IS NULL OR heartbeat_at < datetime('now', ?))");
    $stmt->execute(["Onderbroken: de AI-agent stopte tijdens {$info['noun']}", $type, '-' . AI_REPLAY_ORPHAN_MINUTES . ' minutes']);
    $stmt = $db->prepare("UPDATE worker_jobs SET status = 'running', worker_id = ?, progress = 0, message = 'De AI-agent is begonnen',
        started_at = datetime('now'), heartbeat_at = datetime('now')
        WHERE id = (SELECT id FROM worker_jobs WHERE type = ? AND status = 'queued' ORDER BY id LIMIT 1) AND status = 'queued'");
    $stmt->execute([$agentId, $type]);
    if ($stmt->rowCount() !== 1) {
        return null;
    }
    $stmt = $db->prepare("SELECT * FROM worker_jobs WHERE type = ? AND status = 'running' AND worker_id = ? ORDER BY started_at DESC, id DESC LIMIT 1");
    $stmt->execute([$type, $agentId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Voortgang van de agent (ook zijn heartbeat voor deze taak). False als de taak niet (meer) van hem is.
 */
function updateAgentJobProgress(PDO $db, string $type, int $jobId, string $agentId, int $progress, string $message): bool {
    agentJobInfo($type);
    $stmt = $db->prepare("UPDATE worker_jobs SET progress = ?, message = ?, heartbeat_at = datetime('now')
        WHERE id = ? AND type = ? AND status = 'running' AND worker_id = ?");
    $stmt->execute([max(0, min(99, $progress)), textCut($message, 500), $jobId, $type, $agentId]);
    return $stmt->rowCount() === 1;
}

/**
 * De lopende taak van dit type en deze agent (met de naam van het spel), of null.
 */
function runningAgentJob(PDO $db, string $type, int $jobId, string $agentId): ?array {
    $stmt = $db->prepare("SELECT w.*, g.name AS game_name FROM worker_jobs w LEFT JOIN games g ON g.id = w.game_id
        WHERE w.id = ? AND w.type = ? AND w.status = 'running' AND w.worker_id = ?");
    $stmt->execute([$jobId, $type, $agentId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Rondt een taak van de agent af: met $html het rapport in storage/jobs/<id>/ (downloadbaar zoals een export), met
 * $error mislukt. $onDone(array $job): string wordt vlak voor het opslaan van het rapport aangeroepen (de leerronde
 * bewaart daar haar voorstellen en vragen) en geeft de taakmelding. Geeft ['status' => HTTP-code, ...].
 */
function finishAgentJob(PDO $db, string $type, int $jobId, string $agentId, ?string $html, ?string $error, ?callable $onDone = null): array {
    $info = agentJobInfo($type);
    $job = runningAgentJob($db, $type, $jobId, $agentId);
    if (!$job) {
        return ['status' => 409, 'error' => ucfirst($info['noun']) . ' is niet (meer) van deze agent'];
    }
    if ($error !== null || $html === null || $html === '') {
        $message = 'Mislukt: ' . textCut($error ?? 'geen rapport ontvangen', 400);
        $db->prepare("UPDATE worker_jobs SET status = 'failed', message = ?, finished_at = datetime('now') WHERE id = ?")->execute([$message, $jobId]);
        logAudit($db, null, 'JOB_FAILED', "{$info['label']} mislukt (taak #$jobId)");
        return ['status' => 200, 'job_status' => 'failed'];
    }
    if (strlen($html) > AI_REPLAY_MAX_BYTES) {
        return ['status' => 413, 'error' => 'Rapport te groot'];
    }
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$job['game_name'])), '-') ?: 'spel';
    $name = $info['file'] . '-' . substr($slug, 0, 60) . '-' . gmdate('Ymd-Hi') . '.html';
    $dir = storageDir() . '/jobs/' . $jobId;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return ['status' => 500, 'error' => 'Opslag niet beschikbaar'];
    }
    $message = $onDone ? $onDone($job) : 'Rapport klaar';
    if (file_put_contents("$dir/$name", $html) === false) {
        return ['status' => 500, 'error' => 'Rapport kon niet worden opgeslagen'];
    }
    $db->prepare("UPDATE worker_jobs SET status = 'done', progress = 100, message = ?, result_file = ?, result_name = ?, result_size = ?,
                  finished_at = datetime('now'), heartbeat_at = datetime('now'), expires_at = datetime('now', ?) WHERE id = ?")
       ->execute([textCut($message, 500), "jobs/$jobId/$name", $name, strlen($html), '+' . resultTtlDays() . ' days', $jobId]);
    logAudit($db, null, 'JOB_DONE', "{$info['label']} klaar (taak #$jobId)");
    return ['status' => 200, 'job_status' => 'done'];
}

// ---------------------------------------------------------------------------
// AI-replay: de huidige AI beoordeelt de chats van gekozen teams opnieuw
// ---------------------------------------------------------------------------

/**
 * Zet een replay in de wachtrij voor teams van dit spel (andere id's vallen weg). Geeft het taak-id of een
 * foutmelding (string).
 */
function enqueueAiReplay(PDO $db, array $game, array $teamIds, bool $newRubric, int $userId) {
    $teams = [];
    foreach (array_unique(array_map('intval', $teamIds)) as $id) {
        $team = findTeamInGame($db, $id, (int)$game['id']);
        if ($team) {
            $teams[(int)$team['id']] = $team['team_name'];
        }
    }
    if (!$teams) {
        return 'Kies minstens één team.';
    }
    if (count($teams) > AI_REPLAY_MAX_TEAMS) {
        return 'Kies hooguit ' . AI_REPLAY_MAX_TEAMS . ' teams per replay.';
    }
    return enqueueJob($db, 'ai_replay', (int)$game['id'], ['game_id' => (int)$game['id'], 'team_ids' => array_keys($teams), 'new_rubric' => $newRubric],
        $userId, "AI-replay van " . count($teams) . " team(s) in spel '{$game['name']}'" . ($newRubric ? ', met nieuwe rubric' : ''));
}

function claimAiReplay(PDO $db, string $agentId): ?array {
    $job = claimAgentJob($db, 'ai_replay', $agentId);
    return $job ? aiReplayData($db, $job) : null;
}

function updateAiReplayProgress(PDO $db, int $jobId, string $agentId, int $progress, string $message): bool {
    return updateAgentJobProgress($db, 'ai_replay', $jobId, $agentId, $progress, $message);
}

function finishAiReplay(PDO $db, int $jobId, string $agentId, ?string $html, ?string $error): array {
    return finishAgentJob($db, 'ai_replay', $jobId, $agentId, $html, $error);
}

/**
 * Opdrachten van een spel voor een taak van de agent ($numbers: alleen deze nummers; null = alle), met rubric en
 * verduidelijkingen. De verduidelijkingen zijn alleen die van de opdracht-assistent (kind 'design'): precies wat
 * de beoordelaar in het spel ook krijgt. Met $learn ook wat de AI-leerronde nodig heeft (hash, dialoog met kind).
 */
function aiJobAssignments(PDO $db, int $gameId, ?array $numbers = null, bool $learn = false): array {
    $stmt = $db->prepare("SELECT * FROM assignments WHERE game_id = ? ORDER BY assignment_number");
    $stmt->execute([$gameId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if ($numbers !== null && !in_array((int)$a['assignment_number'], $numbers, true)) {
            continue;
        }
        $row = [
            'number' => (int)$a['assignment_number'],
            'title' => (string)$a['title'],
            'description' => (string)$a['description'],
            'instruction' => (string)$a['instruction'],
            'criteria' => (string)$a['criteria'],
            'time_limit' => (int)$a['time_limit'],
            'has_attachment' => !empty($a['artifact_file']),
            'rubric' => decodeRubric($a['ai_rubric']),
            'rubric_status' => $a['ai_rubric_status'] ?: 'none',
            'clarifications' => array_map(function ($d) {
                return ['role' => $d['role'], 'message' => $d['message']];
            }, assignmentDialog($db, (int)$a['id'])),
        ];
        if ($learn) {
            $row['rubric_hash'] = rubricHash($row['rubric']);
            $row['dialog'] = assignmentDialogAll($db, (int)$a['id']);
            $row['learn_round'] = aiLearnRound($db, (int)$a['id']);
            $row['max_rounds'] = AI_LEARN_MAX_ROUNDS;
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Wat een taak van de agent van één team nodig heeft: de berichten (zonder suggesties), de oude AI-beoordelingen,
 * de level-ups (wie zette door, welk bericht) en de keren dat een operator het team terugzette. $levels: alleen deze
 * levels (null = alle). Met $learn ook de velden voor de leerronde bij elke beoordeling. Teamnamen zijn voor het
 * rapport; ze gaan nooit naar een model.
 */
function aiJobTeam(PDO $db, int $gameId, array $team, ?array $levels = null, bool $learn = false): array {
    $id = (int)$team['id'];
    $inLevel = function (int $level) use ($levels) {
        return $levels === null || in_array($level, $levels, true);
    };
    $stmt = $db->prepare("SELECT id, assignment_number, sender, message, created_at FROM team_messages
        WHERE team_id = ? AND sender IN ('team', 'teacher', 'ai') ORDER BY created_at ASC, id ASC");
    $stmt->execute([$id]);
    $messages = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if ($inLevel((int)$m['assignment_number'])) {
            $messages[] = ['id' => (int)$m['id'], 'level' => (int)$m['assignment_number'], 'sender' => $m['sender'], 'time' => $m['created_at'], 'text' => $m['message']];
        }
    }
    $stmt = $db->prepare("SELECT * FROM ai_evaluations WHERE team_id = ? ORDER BY id");
    $stmt->execute([$id]);
    $evaluations = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
        if (!$inLevel((int)$e['assignment_number'])) {
            continue;
        }
        $row = ['message_id' => (int)$e['message_id'], 'level' => (int)$e['assignment_number'], 'intent' => $e['intent'], 'verdict' => $e['verdict'],
                'decision' => $e['decision'], 'reason' => (string)$e['reason'], 'reply_text' => (string)$e['reply_text'],
                'teacher_verdict' => $e['teacher_verdict'], 'time' => $e['created_at']];
        if ($learn) {
            $row += ['id' => (int)$e['id'], 'teacher_verdict_reason' => $e['teacher_verdict_reason'], 'teacher_verdict_note' => $e['teacher_verdict_note'],
                     'rubric_hash' => $e['rubric_hash'], 'agent_version' => $e['agent_version'], 'escalation_hard' => (int)$e['escalation_hard'] === 1,
                     'ai_error' => $e['ai_error'], 'models' => (string)$e['models']];
        }
        $evaluations[] = $row;
    }
    $stmt = $db->prepare("SELECT assignment_number, accepted_message_id, leveled_by, leveled_by_name, level_started_at, created_at
        FROM completed_assignments WHERE game_id = ? AND team_id = ? ORDER BY id");
    $stmt->execute([$gameId, $id]);
    $completed = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (!$inLevel((int)$c['assignment_number'])) {
            continue;
        }
        // Wie zette door: operator, AI, of onbekend (rijen van vóór leveled_by)
        $by = $c['leveled_by'] !== null || $c['leveled_by_name'] !== null ? 'operator' : ($c['level_started_at'] !== null ? 'ai' : null);
        $completed[] = ['level' => (int)$c['assignment_number'], 'accepted_message_id' => $c['accepted_message_id'] === null ? null : (int)$c['accepted_message_id'],
                        'leveled_by' => $by, 'time' => $c['created_at']];
    }
    // levelDown() schrijft "Team '…' (ID n) terug naar level k"
    $stmt = $db->prepare("SELECT description, created_at FROM audit_logs WHERE event_type = 'TEAM_LEVEL_DOWN' AND description LIKE ? ORDER BY id");
    $stmt->execute(["%(ID $id) terug naar level %"]);
    $levelDowns = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (preg_match('/\(ID ' . $id . '\) terug naar level (\d+)$/', (string)$row['description'], $m) && $inLevel((int)$m[1])) {
            $levelDowns[] = ['to_level' => (int)$m[1], 'time' => $row['created_at']];
        }
    }
    return ['team_id' => $id, 'team_name' => $team['team_name'], 'current_level' => (int)$team['current_level'],
            'messages' => $messages, 'evaluations' => $evaluations, 'completed' => $completed, 'level_downs' => $levelDowns];
}

/**
 * De gegevens voor een replay: alle opdrachten met rubric en verduidelijkingen, en de gekozen teams (aiJobTeam()).
 */
function aiReplayData(PDO $db, array $job): array {
    $params = jobParams($job);
    $gameId = (int)$job['game_id'];
    $stmt = $db->prepare("SELECT * FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $teams = [];
    foreach ((array)($params['team_ids'] ?? []) as $teamId) {
        $team = findTeamInGame($db, (int)$teamId, $gameId);
        if ($team) { // intussen verwijderd: overslaan
            $teams[] = aiJobTeam($db, $gameId, $team);
        }
    }
    return [
        'job_id' => (int)$job['id'],
        'game' => ['name' => (string)($game['name'] ?? ''), 'ai_max_attempts' => (int)($game['ai_max_attempts'] ?? 5),
                   'ai_max_questions' => (int)($game['ai_max_questions'] ?? 5)],
        'new_rubric' => !empty($params['new_rubric']),
        'created_at' => $job['created_at'],
        'assignments' => aiJobAssignments($db, $gameId),
        'teams' => $teams,
    ];
}

// ---------------------------------------------------------------------------
// AI-leerronde: voorstellen voor de rubrics op grond van de oordelen van operators
// ---------------------------------------------------------------------------
//
// Ontwerp: agentic-service/README.md, "AI-leerronde". De agent zoekt per opdracht de beurten waar de AI van toen
// het oneens was met de operator, laat een leer-agent wijzigingen in de rubric voorstellen (of een eerste rubric),
// meet het voorstel naast de huidige rubric en levert een rapport plus de voorstellen in. Een voorstel staat
// los van de rubric in gebruik (assignments.ai_rubric_proposal) tot een operator het overneemt.

// Zoveel beurten met een label meet de agent hooguit per taak (alle afwijkingen gaan altijd mee)
const AI_LEARN_MAX_TURNS = 200;
// Zoveel wijzigingen hooguit per opdracht, zodat een voorstel na te kijken blijft
const AI_LEARN_MAX_CHANGES = 8;
// Vragen van de leer-agent: hooguit zoveel per opdracht per ronde, en zoveel rondes (de laatste zonder vragen)
const AI_LEARN_MAX_QUESTIONS = 3;
const AI_LEARN_MAX_ROUNDS = 2;

/**
 * Zet een leerronde in de wachtrij voor dit spel. $numbers: de opdrachtnummers (leeg = alle); nummers die niet in
 * het spel bestaan vallen weg. Weigert als er voor dit spel al een leerronde in de wachtrij staat of loopt (twee
 * tegelijk zouden elkaars voorstellen vervangen). Geeft het taak-id of een foutmelding (string).
 */
function enqueueAiLearn(PDO $db, array $game, array $numbers, int $userId, string $note = '', ?int $round = null) {
    $gameId = (int)$game['id'];
    $stmt = $db->prepare("SELECT assignment_number FROM assignments WHERE game_id = ? ORDER BY assignment_number");
    $stmt->execute([$gameId]);
    $existing = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (!$existing) {
        return 'Dit spel heeft nog geen opdrachten.';
    }
    $chosen = array_values(array_intersect($existing, array_unique(array_map('intval', $numbers))));
    if ($numbers && !$chosen) {
        return 'Kies minstens één opdracht van dit spel.';
    }
    $stmt = $db->prepare("SELECT COUNT(*) FROM worker_jobs WHERE type = 'ai_learn' AND game_id = ? AND status IN ('queued', 'running')");
    $stmt->execute([$gameId]);
    if ($stmt->fetchColumn() > 0) {
        return 'Er staat al een AI-leerronde voor dit spel in de wachtrij of ze loopt nog. Wacht tot die klaar is (zie Taken).';
    }
    $what = $chosen ? (count($chosen) === 1 ? "opdracht {$chosen[0]}" : 'opdrachten ' . implode(', ', $chosen)) : 'alle opdrachten';
    // $round: een vervolgronde na antwoorden van de operator is altijd de laatste ronde (geen nieuwe vragen), ook als
    // er intussen een rubric is overgenomen (waarna aiLearnRound() weer bij 1 begint)
    $params = ['game_id' => $gameId, 'assignments' => $chosen] + ($round !== null ? ['round' => $round] : []);
    return enqueueJob($db, 'ai_learn', $gameId, $params,
        $userId, "AI-leerronde voor $what van spel '{$game['name']}'" . ($note !== '' ? " ($note)" : ''));
}

/**
 * De gegevens voor een leerronde: de gekozen opdrachten (aiJobAssignments() met de velden voor de leerronde) en
 * van alle teams van het spel alleen de berichten, beoordelingen, level-ups en terugzettingen van die levels.
 * Teams zonder berichten op die levels vallen weg. Bij elke beoordeling ook de reden en notitie van de operator,
 * de rubric-hash, de promptversie, escalation_hard en een eventuele AI-fout.
 */
function aiLearnData(PDO $db, array $job): array {
    $params = jobParams($job);
    $gameId = (int)$job['game_id'];
    $stmt = $db->prepare("SELECT * FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $numbers = array_map('intval', (array)($params['assignments'] ?? []));
    $assignments = aiJobAssignments($db, $gameId, $numbers ?: null, true);
    foreach ($assignments as &$a) {
        $a['learn_round'] = max($a['learn_round'], (int)($params['round'] ?? 1));
    }
    unset($a);
    $levels = array_column($assignments, 'number');
    $stmt = $db->prepare("SELECT * FROM teams WHERE game_id = ? ORDER BY id");
    $stmt->execute([$gameId]);
    $teams = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $team) {
        $data = aiJobTeam($db, $gameId, $team, $levels, true);
        if ($data['messages']) {
            $teams[] = $data;
        }
    }
    return [
        'job_id' => (int)$job['id'],
        'game' => ['name' => (string)($game['name'] ?? ''), 'ai_max_attempts' => (int)($game['ai_max_attempts'] ?? 5),
                   'ai_max_questions' => (int)($game['ai_max_questions'] ?? 5),
                   'grade_without_rubric' => (int)($game['ai_grade_without_rubric'] ?? 0) === 1],
        'created_at' => $job['created_at'],
        'limits' => ['max_turns' => AI_LEARN_MAX_TURNS, 'max_changes' => AI_LEARN_MAX_CHANGES,
                     'max_questions' => AI_LEARN_MAX_QUESTIONS, 'max_rounds' => AI_LEARN_MAX_ROUNDS],
        'assignments' => $assignments,
        'teams' => $teams,
    ];
}

function claimAiLearn(PDO $db, string $agentId): ?array {
    $job = claimAgentJob($db, 'ai_learn', $agentId);
    return $job ? aiLearnData($db, $job) : null;
}

function updateAiLearnProgress(PDO $db, int $jobId, string $agentId, int $progress, string $message): bool {
    return updateAgentJobProgress($db, 'ai_learn', $jobId, $agentId, $progress, $message);
}

/**
 * Alle dialoogregels van een opdracht met hun soort: 'design' (opdracht-assistent, platte tekst) en 'learn' (vragen
 * van de leerronde en de antwoorden erop; de tekst is JSON, zie learnDialogEntry()). Voor de leerronde en de pagina.
 */
function assignmentDialogAll(PDO $db, int $assignmentId): array {
    $stmt = $db->prepare("SELECT id, role, message, created_at, COALESCE(kind, 'design') AS kind, job_id FROM assignment_ai_dialog
        WHERE assignment_id = ? ORDER BY id ASC");
    $stmt->execute([$assignmentId]);
    return array_map('learnDialogEntry', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Eén dialoogregel als array. Een regel van de leerronde (kind 'learn') bewaart zijn inhoud als JSON:
 *   vraag (role ai):         {"tekst": "…", "bij_beurten": [berichtnummers]}
 *   antwoord (role teacher): {"vraag": <id van de vraag>, "antwoord": "…"} of {"vraag": id, "label": "goed"|"niet_goed"}
 *   overgeslagen:            {"vraag": id, "overgeslagen": true} (door de operator, of "vervallen": true door een nieuwere ronde)
 */
function learnDialogEntry(array $d): array {
    $entry = ['id' => (int)$d['id'], 'kind' => $d['kind'] ?? 'design', 'role' => $d['role'], 'job_id' => isset($d['job_id']) ? ((int)$d['job_id'] ?: null) : null,
              'created_at' => $d['created_at']];
    if ($entry['kind'] !== 'learn') {
        return $entry + ['message' => $d['message']];
    }
    $data = json_decode((string)$d['message'], true);
    $data = is_array($data) ? $data : [];
    if ($d['role'] === 'ai') {
        return $entry + ['tekst' => (string)($data['tekst'] ?? ''), 'bij_beurten' => array_values(array_map('intval', (array)($data['bij_beurten'] ?? [])))];
    }
    return $entry + ['vraag' => (int)($data['vraag'] ?? 0), 'antwoord' => (string)($data['antwoord'] ?? ''), 'label' => $data['label'] ?? null,
                     'overgeslagen' => !empty($data['overgeslagen']), 'vervallen' => !empty($data['vervallen'])];
}

/**
 * De vragen van de leerronde bij een opdracht, elk met het antwoord erop (of null zolang hij open staat).
 */
function learnQuestions(PDO $db, int $assignmentId): array {
    $all = array_filter(assignmentDialogAll($db, $assignmentId), function ($d) { return $d['kind'] === 'learn'; });
    $answers = [];
    foreach ($all as $d) {
        if ($d['role'] === 'teacher') {
            $answers[$d['vraag']] = $d;
        }
    }
    $out = [];
    foreach ($all as $d) {
        if ($d['role'] === 'ai') {
            $out[] = $d + ['answer' => $answers[$d['id']] ?? null];
        }
    }
    return $out;
}

/**
 * In welke ronde zit de leerronde voor deze opdracht? 1 + het aantal eerdere vraagrondes (leerrondes die vragen
 * stelden) sinds de laatste opgeslagen rubric: een nieuwe rubric begint weer bij ronde 1. In ronde
 * AI_LEARN_MAX_ROUNDS mag de leer-agent geen vragen meer stellen.
 */
function aiLearnRound(PDO $db, int $assignmentId): int {
    $stmt = $db->prepare("SELECT COUNT(DISTINCT d.job_id) FROM assignment_ai_dialog d WHERE d.assignment_id = ? AND d.kind = 'learn' AND d.role = 'ai'
        AND d.created_at >= COALESCE((SELECT MAX(v.created_at) FROM ai_rubric_versions v WHERE v.assignment_id = d.assignment_id), '')");
    $stmt->execute([$assignmentId]);
    return 1 + (int)$stmt->fetchColumn();
}

/**
 * Servercontrole op een voorstel van de leerronde, los van wat de agent al controleerde: de rubric moet geldig zijn
 * (validateRubric()), en ten opzichte van de huidige rubric mogen alleen de lijsten (ook_goed, veelgemaakte_fouten,
 * verduidelijkingen_vraag) en de omschrijvingen per aspect anders zijn. De kern, de niveauregel, de aspecten zelf
 * (aantal, namen, volgorde) en wat verplicht is blijven gelijk: de tussenstand van teams hangt aan de aspectnamen,
 * en "verplicht" bepaalt direct wie doorgaat. Zonder huidige rubric (een eerste rubric) alleen de geldigheid.
 * Geeft een foutmelding of null.
 */
function validateRubricProposal(?array $current, array $proposal): ?string {
    if ($error = validateRubric($proposal)) {
        return $error;
    }
    if ($current === null) {
        return null;
    }
    $old = normalizeRubric($current);
    $new = normalizeRubric($proposal);
    if ($old['kern'] !== $new['kern']) {
        return 'Het voorstel verandert de kern; dat mag alleen een operator.';
    }
    if ($old['niveau_regel'] !== $new['niveau_regel']) {
        return 'Het voorstel verandert de niveauregel; dat mag alleen een operator.';
    }
    if (count($old['aspecten']) !== count($new['aspecten'])) {
        return 'Het voorstel voegt aspecten toe of haalt ze weg; dat mag alleen een operator.';
    }
    foreach ($old['aspecten'] as $i => $a) {
        $b = $new['aspecten'][$i];
        if ($a['naam'] !== $b['naam']) {
            return "Het voorstel hernoemt of verplaatst aspect '{$a['naam']}'; dat mag alleen een operator.";
        }
        if ($a['verplicht'] !== $b['verplicht']) {
            return "Het voorstel verandert of aspect '{$a['naam']}' verplicht is; dat mag alleen een operator.";
        }
    }
    return null;
}

/**
 * Een ronde van een leerronde afronden: rapport plus voorstellen en vragen. $p: proposals
 * ([{assignment_number, base_hash, rubric, changes, measured, first}]) en questions
 * ([{assignment_number, questions: [{tekst, bij_beurten}]}]). Elk voorstel en elke reeks vragen wordt hier opnieuw
 * gecontroleerd; wat niet deugt wordt overgeslagen en geteld in de taakmelding. Het rapport wordt hoe dan ook bewaard.
 */
function finishAiLearn(PDO $db, int $jobId, string $agentId, array $p): array {
    $html = is_string($p['html'] ?? null) ? $p['html'] : null;
    $error = is_string($p['error'] ?? null) ? $p['error'] : null;
    $proposals = is_array($p['proposals'] ?? null) ? $p['proposals'] : [];
    $questions = is_array($p['questions'] ?? null) ? $p['questions'] : [];
    return finishAgentJob($db, 'ai_learn', $jobId, $agentId, $html, $error, function (array $job) use ($db, $proposals, $questions) {
        $counts = ['proposals' => 0, 'refused' => 0, 'questions' => 0, 'questions_refused' => 0];
        foreach ($proposals as $proposal) {
            $ok = is_array($proposal) && storeRubricProposal($db, $job, $proposal) === null;
            $counts[$ok ? 'proposals' : 'refused']++;
        }
        foreach ($questions as $set) {
            $ok = is_array($set) && storeLearnQuestions($db, $job, $set) === null;
            $counts[$ok ? 'questions' : 'questions_refused']++;
        }
        return learnJobMessage($counts);
    });
}

/**
 * Taakmelding van een leerronde: "2 voorstellen, 1 geweigerd, 1 opdracht met vragen".
 */
function learnJobMessage(array $c): string {
    $parts = [];
    if ($c['proposals'] || $c['refused']) {
        $parts[] = $c['proposals'] . ' voorstel' . ($c['proposals'] === 1 ? '' : 'len');
    }
    if ($c['refused']) {
        $parts[] = $c['refused'] . ' geweigerd';
    }
    if ($c['questions']) {
        $parts[] = $c['questions'] . ' opdracht' . ($c['questions'] === 1 ? '' : 'en') . ' met vragen';
    }
    if ($c['questions_refused']) {
        $parts[] = $c['questions_refused'] . ' reeks vragen geweigerd';
    }
    return $parts ? 'Rapport klaar: ' . implode(', ', $parts) : 'Rapport klaar, geen voorstellen';
}

/**
 * De opdracht uit een voorstel of vragenreeks: hoort bij het spel van de taak en bij de gekozen opdrachten.
 */
function learnJobAssignment(PDO $db, array $job, $number): ?array {
    $chosen = array_map('intval', (array)(jobParams($job)['assignments'] ?? []));
    if (!is_int($number) && !ctype_digit((string)$number)) {
        return null;
    }
    if ($chosen && !in_array((int)$number, $chosen, true)) {
        return null;
    }
    $stmt = $db->prepare("SELECT * FROM assignments WHERE game_id = ? AND assignment_number = ?");
    $stmt->execute([(int)$job['game_id'], (int)$number]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Bewaart één voorstel bij de opdracht (vervangt een ouder voorstel). Foutmelding of null. `base_hash` moet de hash
 * van de rubric van nu zijn ('' = er was geen rubric, een eerste rubric): anders is de rubric intussen veranderd
 * en meet het voorstel iets wat er niet meer is.
 */
function storeRubricProposal(PDO $db, array $job, array $proposal): ?string {
    $a = learnJobAssignment($db, $job, $proposal['assignment_number'] ?? null);
    if (!$a) {
        return 'onbekende opdracht';
    }
    $current = decodeRubric($a['ai_rubric']);
    if (!is_string($proposal['base_hash'] ?? null) || $proposal['base_hash'] !== rubricHash($current)) {
        return 'de rubric is intussen veranderd';
    }
    if (!is_array($proposal['rubric'] ?? null) || validateRubricProposal($current, $proposal['rubric']) !== null) {
        return 'ongeldig voorstel';
    }
    $changes = is_array($proposal['changes'] ?? null) ? array_values($proposal['changes']) : [];
    if ($current !== null && (!$changes || count($changes) > AI_LEARN_MAX_CHANGES)) {
        return 'geen of te veel wijzigingen';
    }
    if ($current !== null && rubricHash($proposal['rubric']) === rubricHash($current)) {
        return 'het voorstel is gelijk aan de huidige rubric';
    }
    $json = json_encode([
        'job_id' => (int)$job['id'],
        'created_at' => gmdate('Y-m-d H:i:s'),
        'base_hash' => $proposal['base_hash'],
        'first' => $current === null,
        'rubric' => normalizeRubric($proposal['rubric']),
        'changes' => $changes,
        'measured' => is_array($proposal['measured'] ?? null) ? $proposal['measured'] : null,
    ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($json === false || strlen($json) > AI_JSON_MAX_BYTES) {
        return 'voorstel te groot';
    }
    $db->prepare("UPDATE assignments SET ai_rubric_proposal = ? WHERE id = ?")->execute([$json, (int)$a['id']]);
    logAudit($db, null, 'ASSIGNMENT_RUBRIC_PROPOSAL', "AI-leerronde (taak #{$job['id']}) stelt een " . ($current === null ? 'eerste rubric' : 'aanpassing van de rubric')
        . " voor bij opdracht #{$a['assignment_number']} (ID {$a['id']}, spel #{$job['game_id']})");
    return null;
}

/**
 * Bewaart de vragen van de leer-agent bij één opdracht: 1 tot AI_LEARN_MAX_QUESTIONS, elk met tekst en minstens één
 * beurt (een teambericht van dat level in dit spel), en niet in de laatste ronde. Oudere vragen bij deze opdracht
 * die nog open stonden vervallen. Foutmelding of null.
 */
function storeLearnQuestions(PDO $db, array $job, array $set): ?string {
    $a = learnJobAssignment($db, $job, $set['assignment_number'] ?? null);
    if (!$a) {
        return 'onbekende opdracht';
    }
    if (max(aiLearnRound($db, (int)$a['id']), (int)(jobParams($job)['round'] ?? 1)) >= AI_LEARN_MAX_ROUNDS) {
        return 'laatste ronde: geen vragen meer';
    }
    $items = is_array($set['questions'] ?? null) ? array_values($set['questions']) : [];
    if (!$items || count($items) > AI_LEARN_MAX_QUESTIONS) {
        return 'geef 1 tot ' . AI_LEARN_MAX_QUESTIONS . ' vragen';
    }
    $turn = $db->prepare("SELECT COUNT(*) FROM team_messages tm JOIN teams t ON t.id = tm.team_id
        WHERE tm.id = ? AND t.game_id = ? AND tm.assignment_number = ? AND tm.sender = 'team'");
    $clean = [];
    foreach ($items as $q) {
        $text = is_array($q) ? aiString($q['tekst'] ?? '', 1000) : '';
        $turns = [];
        foreach (is_array($q['bij_beurten'] ?? null) ? $q['bij_beurten'] : [] as $id) {
            $turn->execute([(int)$id, (int)$job['game_id'], (int)$a['assignment_number']]);
            if ((int)$turn->fetchColumn() === 1) {
                $turns[] = (int)$id;
            }
        }
        if ($text === '' || !$turns) {
            return 'elke vraag heeft een tekst en minstens één beurt van deze opdracht';
        }
        $clean[] = ['tekst' => $text, 'bij_beurten' => array_values(array_unique($turns))];
    }
    foreach (learnQuestions($db, (int)$a['id']) as $old) {
        if ($old['answer'] === null) {
            $db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message, kind, job_id) VALUES (?, 'teacher', ?, 'learn', ?)")
               ->execute([(int)$a['id'], json_encode(['vraag' => $old['id'], 'vervallen' => true]), $old['job_id']]);
        }
    }
    $insert = $db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message, kind, job_id, created_at) VALUES (?, 'ai', ?, 'learn', ?, datetime('now'))");
    foreach ($clean as $q) {
        $insert->execute([(int)$a['id'], json_encode($q, JSON_UNESCAPED_UNICODE), (int)$job['id']]);
    }
    logAudit($db, null, 'ASSIGNMENT_AI_LEARN_QUESTIONS', count($clean) . " vragen van de AI-leerronde (taak #{$job['id']}) bij opdracht #{$a['assignment_number']} (ID {$a['id']}, spel #{$job['game_id']})");
    return null;
}

/**
 * Het voorstel van de leerronde bij een opdracht (gedecodeerd, met 'expired': de rubric is sinds het voorstel
 * veranderd), of null.
 */
function rubricProposal(array $assignment): ?array {
    $proposal = json_decode((string)($assignment['ai_rubric_proposal'] ?? ''), true);
    if (!is_array($proposal) || !is_array($proposal['rubric'] ?? null)) {
        return null;
    }
    $proposal['expired'] = (string)($proposal['base_hash'] ?? '') !== rubricHash(decodeRubric($assignment['ai_rubric'] ?? null));
    return $proposal;
}

/**
 * Een operator neemt het voorstel van de leerronde over. Een aanpassing van een bestaande rubric houdt de status
 * (goedgekeurd blijft goedgekeurd: overnemen ís de goedkeuring), en de tussenstand van teams blijft staan omdat de
 * aspectnamen niet veranderen. Een eerste rubric wordt concept, of met $approve meteen goedgekeurd; dan wordt de
 * tussenstand van die opdracht voor alle teams gewist, want die gebruikte aspectnamen die de beoordelaar zonder
 * rubric zelf koos en die niet op de nieuwe rubric passen. Weigert een verlopen voorstel (de rubric veranderde
 * intussen). Foutmelding of null.
 */
function applyRubricProposal(PDO $db, int $assignmentId, int $gameId, ?int $userId, bool $approve = false): ?string {
    $a = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$a) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    $proposal = rubricProposal($a);
    if (!$proposal) {
        return 'Er is geen voorstel om over te nemen.';
    }
    if ($proposal['expired']) {
        return 'De rubric is veranderd sinds dit voorstel; het is verlopen. Start een nieuwe AI-leerronde.';
    }
    $current = decodeRubric($a['ai_rubric']);
    if ($error = validateRubricProposal($current, $proposal['rubric'])) {
        return "Het voorstel is niet geldig: $error";
    }
    $first = $current === null;
    $status = $first ? ($approve ? 'approved' : 'draft') : (($a['ai_rubric_status'] ?? '') === 'approved' ? 'approved' : 'draft');
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE assignments SET ai_rubric = ?, ai_rubric_status = ?, ai_rubric_proposal = NULL WHERE id = ? AND game_id = ?")
           ->execute([json_encode(normalizeRubric($proposal['rubric']), JSON_UNESCAPED_UNICODE), $status, $assignmentId, $gameId]);
        recordRubricVersion($db, $gameId, $assignmentId, $proposal['rubric'], 'leerronde', isset($proposal['job_id']) ? (int)$proposal['job_id'] : null, $userId);
        $cleared = 0;
        if ($first) {
            $stmt = $db->prepare("DELETE FROM ai_team_progress WHERE game_id = ? AND assignment_number = ?");
            $stmt->execute([$gameId, (int)$a['assignment_number']]);
            $cleared = $stmt->rowCount();
        }
        logAudit($db, $userId, 'ASSIGNMENT_RUBRIC_PROPOSAL_APPLY', "Voorstel van de AI-leerronde overgenomen bij opdracht #{$a['assignment_number']} (ID $assignmentId, spel #$gameId)"
            . ($first ? ', eerste rubric als ' . ($status === 'approved' ? 'goedgekeurd' : 'concept') . ", tussenstand van $cleared team(s) gewist" : ", status $status"));
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return null;
}

function rejectRubricProposal(PDO $db, int $assignmentId, int $gameId, ?int $userId): ?string {
    $a = findAssignmentInGame($db, $assignmentId, $gameId);
    if (!$a) {
        return 'Deze opdracht hoort niet bij het actieve spel.';
    }
    if (!rubricProposal($a)) {
        return 'Er is geen voorstel om te verwerpen.';
    }
    $db->prepare("UPDATE assignments SET ai_rubric_proposal = NULL WHERE id = ? AND game_id = ?")->execute([$assignmentId, $gameId]);
    logAudit($db, $userId, 'ASSIGNMENT_RUBRIC_PROPOSAL_REJECT', "Voorstel van de AI-leerronde verworpen bij opdracht #{$a['assignment_number']} (ID $assignmentId, spel #$gameId)");
    return null;
}

/**
 * Een open vraag van de leerronde in dit spel, met de opdracht erbij, of null.
 */
function findOpenLearnQuestion(PDO $db, int $questionId, int $gameId): ?array {
    $stmt = $db->prepare("SELECT d.*, a.id AS a_id, a.assignment_number, a.game_id FROM assignment_ai_dialog d JOIN assignments a ON a.id = d.assignment_id
        WHERE d.id = ? AND d.kind = 'learn' AND d.role = 'ai' AND a.game_id = ?");
    $stmt->execute([$questionId, $gameId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    foreach (learnQuestions($db, (int)$row['a_id']) as $q) {
        if ($q['id'] === $questionId) {
            return $q['answer'] === null ? $q + ['assignment_id' => (int)$row['a_id'], 'assignment_number' => (int)$row['assignment_number']] : null;
        }
    }
    return null;
}

/**
 * Antwoord van de operator op een vraag van de leerronde ($answer: ['antwoord' => tekst] of ['label' => 'goed'|'niet_goed']
 * of ['overgeslagen' => true]). Verandert niets aan de rubric, de rubricstatus of ai_design_status, en gaat niet naar
 * de beoordelaar: het is invoer voor de leer-agent. Zijn alle vragen van de opdracht beantwoord of overgeslagen en is
 * er minstens één echt antwoord bij, dan staat er een vervolgronde voor alleen die opdracht klaar.
 * Geeft ['error' => ?string, 'job_id' => ?int, 'notice' => ?string].
 */
function recordLearnAnswer(PDO $db, int $questionId, array $game, array $answer, ?int $userId): array {
    $q = findOpenLearnQuestion($db, $questionId, (int)$game['id']);
    if (!$q) {
        return ['error' => 'Deze vraag bestaat niet (meer) of is al beantwoord.', 'job_id' => null, 'notice' => null];
    }
    $db->prepare("INSERT INTO assignment_ai_dialog (assignment_id, role, message, teacher_id, kind, job_id) VALUES (?, 'teacher', ?, ?, 'learn', ?)")
       ->execute([$q['assignment_id'], json_encode(['vraag' => $questionId] + $answer, JSON_UNESCAPED_UNICODE), $userId, $q['job_id']]);
    $skipped = !empty($answer['overgeslagen']);
    logAudit($db, $userId, $skipped ? 'ASSIGNMENT_AI_LEARN_SKIP' : 'ASSIGNMENT_AI_LEARN_ANSWER', ($skipped ? 'Vraag van de AI-leerronde overgeslagen' : 'Operator beantwoordde een vraag van de AI-leerronde')
        . " bij opdracht #{$q['assignment_number']} (vraag #$questionId, ID {$q['assignment_id']}, spel #{$game['id']})");
    $questions = learnQuestions($db, $q['assignment_id']);
    $open = array_filter($questions, function ($x) { return $x['answer'] === null; });
    if ($open) {
        return ['error' => null, 'job_id' => null, 'notice' => 'Nog ' . count($open) . ' vraag/vragen open bij deze opdracht; daarna kijkt de AI opnieuw.'];
    }
    $answered = array_filter($questions, function ($x) use ($q) {
        return $x['job_id'] === $q['job_id'] && $x['answer'] && !$x['answer']['overgeslagen'] && !$x['answer']['vervallen'];
    });
    if (!$answered) {
        return ['error' => null, 'job_id' => null, 'notice' => null];
    }
    $job = enqueueAiLearn($db, $game, [$q['assignment_number']], (int)$userId, 'vervolgronde na een antwoord', AI_LEARN_MAX_ROUNDS);
    if (is_string($job)) {
        return ['error' => null, 'job_id' => null, 'notice' => 'Je antwoord is bewaard. ' . $job . ' Het antwoord gaat mee in de volgende leerronde van deze opdracht.'];
    }
    return ['error' => null, 'job_id' => $job, 'notice' => null];
}

function addLearnAnswer(PDO $db, int $questionId, array $game, string $text, ?int $userId): array {
    $text = trim($text);
    if ($text === '') {
        return ['error' => 'Typ eerst een antwoord.', 'job_id' => null, 'notice' => null];
    }
    return recordLearnAnswer($db, $questionId, $game, ['antwoord' => textCut($text, AI_TEXT_MAX_LENGTH)], $userId);
}

function skipLearnQuestion(PDO $db, int $questionId, array $game, ?int $userId): array {
    return recordLearnAnswer($db, $questionId, $game, ['overgeslagen' => true], $userId);
}

/**
 * "Dit antwoord was goed / niet goed" bij een vraag over één beurt: zet het oordeel van de operator op de
 * beoordeling van die beurt (agree als het de AI van toen gelijk geeft, anders disagree met de passende reden), zodat
 * het ook meetelt in de overeenstemming en een latere replay, en telt als antwoord op de vraag.
 */
function labelLearnTurn(PDO $db, int $questionId, array $game, bool $good, ?int $userId): array {
    $q = findOpenLearnQuestion($db, $questionId, (int)$game['id']);
    if (!$q || count($q['bij_beurten']) !== 1) {
        return ['error' => 'Bij deze vraag kun je geen label geven.', 'job_id' => null, 'notice' => null];
    }
    $stmt = $db->prepare("SELECT * FROM ai_evaluations WHERE game_id = ? AND message_id = ? AND decision != 'stale' ORDER BY id DESC LIMIT 1");
    $stmt->execute([(int)$game['id'], $q['bij_beurten'][0]]);
    $e = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$e) {
        return ['error' => 'De AI heeft dit bericht niet beoordeeld.', 'job_id' => null, 'notice' => null];
    }
    $passed = $e['intent'] === 'antwoord' && in_array($e['verdict'], ['voldoende', 'goed'], true);
    $agree = $passed === $good;
    $reason = $agree ? null : ($e['intent'] !== 'antwoord' ? 'intentie' : ($good ? 'te_streng' : 'te_soepel'));
    setTeacherVerdict($db, (int)$e['id'], (int)$game['id'], $agree ? 'agree' : 'disagree', $userId, $reason, null);
    return recordLearnAnswer($db, $questionId, $game, ['label' => $good ? 'goed' : 'niet_goed'], $userId);
}

/**
 * Per opdracht van het spel: is er een voorstel van de leerronde, en hoeveel vragen staan open? Voor de badges in
 * assignments.php (?ajax=design_overview). [assignment_id => ['proposal' => bool, 'expired' => bool, 'questions' => int]]
 */
function learnOverview(PDO $db, int $gameId): array {
    $stmt = $db->prepare("SELECT * FROM assignments WHERE game_id = ?");
    $stmt->execute([$gameId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $proposal = rubricProposal($a);
        $open = count(array_filter(learnQuestions($db, (int)$a['id']), function ($q) { return $q['answer'] === null; }));
        if ($proposal || $open) {
            $out[(int)$a['id']] = ['proposal' => $proposal !== null, 'expired' => $proposal ? $proposal['expired'] : false, 'questions' => $open];
        }
    }
    return $out;
}
