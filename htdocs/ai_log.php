<?php
session_start();
require_once '../conf/config.php';
require_once '../conf/database.php';
require_once '../conf/auth.php';
require_once '../conf/game.php';

$db = getDB();
$user = requireTeacher($db);
$userId = (int)$user['id'];
$game = requireGame($db, $user);
$gameId = (int)$game['id'];

const AI_DECISION_LABELS = [
    'suggest' => 'Suggestie',
    'reply' => 'Antwoord aan team',
    'level_up' => 'Level-up',
    'escalate' => 'Escalatie',
    'stale' => 'Verouderd',
    'ignored' => 'Genegeerd',
];

// Filters uit de URL; alles wordt binnen het actieve spel gezocht
$filters = [
    'team' => (int)($_GET['team'] ?? 0),
    'assignment' => (int)($_GET['assignment'] ?? 0),
    'decision' => isset(AI_DECISION_LABELS[$_GET['decision'] ?? '']) ? $_GET['decision'] : '',
    'id' => (int)($_GET['id'] ?? 0),
    // Alleen wat nog na te kijken is: de AI besliste zelf ("AI beslist zelf") waar ze normaal een operator had
    // gevraagd, en nog niemand zette er "AI had gelijk/ongelijk" op (countNeedsReview() in conf/ai.php)
    'review' => !empty($_GET['review']) ? 1 : 0,
    // Alleen AI-fouten die nog niemand zag: de AI zelf ging stuk (countAiErrors() in conf/ai.php)
    'fout' => !empty($_GET['fout']) ? 1 : 0,
];
$query = http_build_query(array_filter($filters));
$back = 'ai_log.php' . ($query !== '' ? "?$query" : '');

// Operator markeert of de AI gelijk had; bij "ongelijk" met een optionele reden en notitie (voor de AI-leerronde)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'teacher_verdict') {
    $reason = (string)($_POST['reason'] ?? '');
    if (!verifyCsrf()) {
        flash('error', CSRF_ERROR);
    } elseif ($reason !== '' && !isset(AI_VERDICT_REASONS[$reason])) {
        flash('error', 'Kies een reden uit de lijst.');
    } elseif (!setTeacherVerdict($db, (int)($_POST['evaluation_id'] ?? 0), $gameId, (string)($_POST['verdict'] ?? ''), $userId,
                                 $reason, (string)($_POST['note'] ?? ''))) {
        flash('error', 'Deze beoordeling hoort niet bij het actieve spel.');
    } else {
        flash('success', 'Opgeslagen.');
    }
    redirect($back . '#eval-' . (int)($_POST['evaluation_id'] ?? 0));
}

// AI-leerronde starten voor de gefilterde opdracht, of voor alle opdrachten (kiezen kan in game.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ai_learn') {
    if (!verifyCsrf()) {
        flash('error', CSRF_ERROR);
        redirect($back);
    }
    $result = enqueueAiLearn($db, $game, $filters['assignment'] ? [$filters['assignment']] : [], $userId);
    if (is_string($result)) {
        flash('error', $result);
        redirect($back);
    }
    flash('success', 'De AI-leerronde staat in de wachtrij. Het rapport komt hier; voorstellen en vragen zie je daarna bij de opdracht in Opdrachten.');
    redirect('jobs.php');
}

$where = ['e.game_id = ?'];
$params = [$gameId];
foreach (['team' => 'e.team_id = ?', 'assignment' => 'e.assignment_number = ?', 'decision' => 'e.decision = ?', 'id' => 'e.id = ?'] as $key => $sql) {
    if ($filters[$key]) {
        $where[] = $sql;
        $params[] = $filters[$key];
    }
}
if ($filters['review']) {
    $where[] = 'e.needs_review = 1 AND e.teacher_verdict IS NULL';
}
if ($filters['fout']) {
    $where[] = 'e.ai_error IS NOT NULL AND e.teacher_verdict IS NULL AND e.resolved_at IS NULL';
}
$reviewCount = countNeedsReview($db, $gameId);
$aiErrorCount = countAiErrors($db, $gameId);
$stmt = $db->prepare("SELECT e.*, tm.message AS team_message FROM ai_evaluations e
    LEFT JOIN team_messages tm ON tm.id = e.message_id AND tm.team_id = e.team_id
    WHERE " . implode(' AND ', $where) . " ORDER BY e.id DESC LIMIT 200");
$stmt->execute($params);
$evaluations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Overeenstemming per opdracht: hoe vaak was de docent het met de AI eens?
$stmt = $db->prepare("SELECT e.assignment_number, a.title,
        COUNT(*) AS total,
        SUM(CASE WHEN e.decision = 'level_up' THEN 1 ELSE 0 END) AS level_ups,
        SUM(CASE WHEN e.decision = 'escalate' THEN 1 ELSE 0 END) AS escalations,
        SUM(CASE WHEN e.teacher_verdict = 'agree' THEN 1 ELSE 0 END) AS agree,
        SUM(CASE WHEN e.teacher_verdict = 'disagree' THEN 1 ELSE 0 END) AS disagree
    FROM ai_evaluations e LEFT JOIN assignments a ON a.game_id = e.game_id AND a.assignment_number = e.assignment_number
    WHERE e.game_id = ? AND e.decision NOT IN ('stale', 'ignored')
    GROUP BY e.assignment_number ORDER BY e.assignment_number");
$stmt->execute([$gameId]);
$agreement = $stmt->fetchAll(PDO::FETCH_ASSOC);

$teams = $db->prepare("SELECT DISTINCT team_id, team_name FROM ai_evaluations WHERE game_id = ? ORDER BY team_name");
$teams->execute([$gameId]);
$teams = $teams->fetchAll(PDO::FETCH_ASSOC);
$numbers = $db->prepare("SELECT DISTINCT assignment_number FROM ai_evaluations WHERE game_id = ? ORDER BY assignment_number");
$numbers->execute([$gameId]);
$numbers = $numbers->fetchAll(PDO::FETCH_COLUMN);

// Agentuitvoer leesbaar: per agent de uitvoer en (ingeklapt) de redenering van het model
function renderAgentJson(string $title, ?string $json): string {
    if ($json === null || $json === '') {
        return '';
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return '';
    }
    $runs = isset($data['output']) || isset($data['error']) ? [$data] : array_values(array_filter($data, 'is_array'));
    $html = '<div class="agent"><h4>' . htmlspecialchars($title) . '</h4>';
    foreach ($runs as $run) {
        $meta = array_filter([$run['model'] ?? null, isset($run['think']) ? 'think ' . $run['think'] : null, isset($run['duration_ms']) ? round($run['duration_ms'] / 1000, 1) . ' s' : null]);
        if ($meta) {
            $html .= '<div class="muted small">' . htmlspecialchars(implode(' · ', $meta)) . '</div>';
        }
        if (isset($run['error'])) {
            $html .= '<div class="agent-error">' . htmlspecialchars((string)$run['error']) . '</div>';
        }
        if (isset($run['output'])) {
            $html .= '<pre>' . htmlspecialchars(json_encode($run['output'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre>';
        }
        if (!empty($run['thinking'])) {
            $html .= '<details><summary>Redenering</summary><pre class="thinking">' . htmlspecialchars((string)$run['thinking']) . '</pre></details>';
        }
    }
    return $html . '</div>';
}

$pageTitle = 'AI-logboek';
$decisionClass = ['level_up' => 'badge-success', 'reply' => 'badge-info', 'escalate' => 'badge-warning', 'suggest' => 'badge-brand', 'stale' => '', 'ignored' => ''];
$extraCSS = '<style>
    .eval-head { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: flex-start; }
    .eval-meta { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; font-size: 14px; }
    .eval-meta .sep { color: var(--line-strong); }
    .eval-id { font-family: var(--font-mono); font-weight: 700; }
    .eval .quote { background: var(--brand-soft); border-radius: var(--radius-sm); padding: 8px 12px; margin: 12px 0 8px; font-size: 14px; }
    .eval-body { font-size: 14px; display: grid; gap: 4px; }
    .agents { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 10px; margin-top: 10px; }
    .agent { background: var(--surface-2); border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 10px 12px; font-size: 13px; min-width: 0; }
    .agent h4 { margin-bottom: 4px; font-size: 13px; }
    .agent pre { white-space: pre-wrap; word-break: break-word; font-family: var(--font-mono); font-size: 12px; background: var(--surface); border: 1px solid var(--line); padding: 6px 8px; border-radius: 4px; margin-top: 4px; }
    .agent pre.thinking { color: var(--text-muted); max-height: 300px; overflow-y: auto; }
    .agent-error { background: var(--danger-soft); color: var(--danger); border-radius: 4px; padding: 6px 8px; margin: 4px 0; }
    .eval details > summary { cursor: pointer; color: var(--brand); font-size: 14px; margin-top: 10px; }
    .agreement-cell { font-family: var(--font-mono); font-weight: 700; }
</style>';
include 'admin_header.php';
?>
    <?= pageHeader('AI-logboek', gameSubtitle($game)) ?>

    <?= renderFlash() ?>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><?= icon('trending-up') ?>Overeenstemming per opdracht</div>
            <form method="POST" action="<?= htmlspecialchars($back) ?>" class="inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="ai_learn">
                <button type="submit" class="btn btn-sm btn-secondary" title="De AI stelt op grond van deze oordelen een aanpassing van de rubric voor; het rapport komt bij Taken. Kiezen per opdracht kan in Spelinstellingen."><?= icon('play') ?>AI-leerronde<?= $filters['assignment'] ? ' voor opdracht ' . (int)$filters['assignment'] : '' ?></button>
            </form>
        </div>
        <p class="muted text-sm" style="margin-bottom: 12px;">Markeer beoordelingen hieronder met <em>AI had gelijk</em> of <em>AI had ongelijk</em> (de escalatieknoppen in Berichten tellen ook mee). Voorstel: zet <strong>Automatisch</strong> pas aan bij ≥ 90 % overeenstemming en nul onterechte level-ups.</p>
        <?php if ($aiErrorCount > 0 || $filters['fout']): ?>
            <?= alertBox($aiErrorCount > 0 ? 'error' : 'info', '<strong>AI-fout:</strong> ' . ($aiErrorCount > 0
                ? "$aiErrorCount " . ($aiErrorCount === 1 ? 'beoordeling' : 'beoordelingen') . ' waarbij de AI zelf stukging (model niet bereikbaar, ongeldige uitvoer of een fout in de agent). Het team kreeg met <em>AI beslist zelf</em> alleen de vraag het bericht opnieuw te sturen; zonder die schakelaar staat het als escalatie bij Berichten. Blijft het terugkomen, kijk dan naar de AI-agent (status onderaan). Markeer de beoordeling met <em>AI had gelijk/ongelijk</em> als je hem gezien hebt.'
                    . ($filters['fout'] ? '' : ' <a href="ai_log.php?fout=1">Toon alleen die</a>.')
                : 'geen onbekeken AI-fouten. <a href="ai_log.php">Alle beoordelingen</a>.')) ?>
        <?php endif; ?>
        <?php if ($reviewCount > 0 || $filters['review']): ?>
            <?= alertBox($reviewCount > 0 ? 'warning' : 'info', '<strong>Nakijken:</strong> ' . ($reviewCount > 0
                ? "$reviewCount " . ($reviewCount === 1 ? 'beoordeling' : 'beoordelingen') . ' waarbij de AI zelf doorging (reactie of level-up) waar ze zonder de schakelaar <em>AI beslist zelf</em> een operator had gevraagd. Markeer ze met <em>AI had gelijk</em> of <em>AI had ongelijk</em>; dan zijn ze nagekeken. Een onterechte level-up draai je terug met <em>Level omlaag</em> bij het team.'
                    . ($filters['review'] ? '' : ' <a href="ai_log.php?review=1">Toon alleen die</a>.')
                : 'alles is nagekeken. <a href="ai_log.php">Alle beoordelingen</a>.')) ?>
        <?php endif; ?>
        <?php if (!$agreement): ?>
            <?= emptyState('bot', 'Nog geen beoordelingen in dit spel.') ?>
        <?php else: ?>
        <div class="table-scroll">
            <table class="table">
                <thead><tr><th>#</th><th>Opdracht</th><th class="col-num">Beoordelingen</th><th class="col-num">Level-ups</th><th class="col-num">Escalaties</th><th class="col-num">Gemarkeerd</th><th class="col-num">Overeenstemming</th></tr></thead>
                <tbody>
                    <?php foreach ($agreement as $row): $marked = (int)$row['agree'] + (int)$row['disagree']; ?>
                        <tr>
                            <td class="mono"><?= (int)$row['assignment_number'] ?></td>
                            <td><?= htmlspecialchars((string)($row['title'] ?? '—')) ?></td>
                            <td class="col-num"><?= (int)$row['total'] ?></td>
                            <td class="col-num"><?= (int)$row['level_ups'] ?></td>
                            <td class="col-num"><?= (int)$row['escalations'] ?></td>
                            <td class="col-num"><?= $marked ?></td>
                            <td class="col-num agreement-cell"><?= $marked ? round((int)$row['agree'] / $marked * 100) . ' %' : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <form method="GET" class="toolbar">
            <div class="field"><label for="f-team">Team</label><select name="team" id="f-team"><option value="">Alle teams</option>
                <?php foreach ($teams as $t): ?><option value="<?= (int)$t['team_id'] ?>" <?= $filters['team'] === (int)$t['team_id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$t['team_name']) ?></option><?php endforeach; ?>
            </select></div>
            <div class="field"><label for="f-asg">Opdracht</label><select name="assignment" id="f-asg"><option value="">Alle opdrachten</option>
                <?php foreach ($numbers as $n): ?><option value="<?= (int)$n ?>" <?= $filters['assignment'] === (int)$n ? 'selected' : '' ?>>Opdracht <?= (int)$n ?></option><?php endforeach; ?>
            </select></div>
            <div class="field"><label for="f-dec">Beslissing</label><select name="decision" id="f-dec"><option value="">Alle beslissingen</option>
                <?php foreach (AI_DECISION_LABELS as $key => $label): ?><option value="<?= $key ?>" <?= $filters['decision'] === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option><?php endforeach; ?>
            </select></div>
            <label class="check field" style="align-self: end;"><input type="checkbox" name="review" value="1" <?= $filters['review'] ? 'checked' : '' ?>><span>Alleen nakijken</span></label>
            <label class="check field" style="align-self: end;"><input type="checkbox" name="fout" value="1" <?= $filters['fout'] ? 'checked' : '' ?>><span>Alleen AI-fouten</span></label>
            <button type="submit" class="btn btn-primary"><?= icon('search') ?>Filteren</button>
            <?php if ($query !== ''): ?><a href="ai_log.php" class="btn btn-ghost"><?= icon('x') ?>Wissen</a><?php endif; ?>
        </form>
    </div>

    <?php foreach ($evaluations as $e): ?>
        <div class="card eval" id="eval-<?= (int)$e['id'] ?>">
            <div class="eval-head">
                <div class="eval-meta">
                    <span class="eval-id">#<?= (int)$e['id'] ?></span><span class="sep">·</span>
                    <span class="muted"><?= htmlspecialchars(formatDateTime($e['created_at'])) ?></span><span class="sep">·</span>
                    <a href="ai_log.php?team=<?= (int)$e['team_id'] ?>"><?= htmlspecialchars((string)$e['team_name']) ?></a><span class="sep">·</span>
                    <span>opdracht <?= (int)$e['assignment_number'] ?></span><span class="sep">·</span>
                    <span><?= htmlspecialchars((string)$e['intent']) ?></span>
                    <?php if ($e['verdict']): ?><span class="badge badge-<?= htmlspecialchars($e['verdict']) ?>"><?= htmlspecialchars($e['verdict']) ?></span><?php endif; ?>
                    <span class="badge <?= $decisionClass[$e['decision']] ?? '' ?>"><?= htmlspecialchars(AI_DECISION_LABELS[$e['decision']] ?? (string)$e['decision']) ?></span>
                    <?php if ($e['decision'] === 'escalate'): ?><span class="muted small"><?= $e['resolved_at'] ? '(afgehandeld ' . htmlspecialchars(formatDateTime($e['resolved_at'])) . ')' : '(open)' ?></span><?php endif; ?>
                    <?php if ((int)($e['needs_review'] ?? 0) === 1): ?><span class="badge <?= $e['teacher_verdict'] ? '' : 'badge-warning' ?>" title="De AI ging hier zelf door waar ze normaal een operator had gevraagd (schakelaar AI beslist zelf)"><?= $e['teacher_verdict'] ? 'Nagekeken' : 'Nakijken' ?></span><?php endif; ?>
                    <?php if (!empty($e['ai_error'])): ?><span class="badge badge-danger" title="<?= htmlspecialchars((string)$e['ai_error']) ?>">AI-fout</span><?php endif; ?>
                </div>
                <div class="btn-row">
                    <?php $agreed = $e['teacher_verdict'] === 'agree'; $disagreed = $e['teacher_verdict'] === 'disagree'; ?>
                    <form method="POST" action="<?= htmlspecialchars($back) ?>" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="teacher_verdict">
                        <input type="hidden" name="evaluation_id" value="<?= (int)$e['id'] ?>">
                        <input type="hidden" name="verdict" value="agree">
                        <button type="submit" class="btn btn-sm <?= $agreed ? 'btn-success' : 'btn-secondary' ?>" aria-pressed="<?= $agreed ? 'true' : 'false' ?>"><?= icon('thumbs-up') ?>AI had gelijk</button>
                    </form>
                    <button type="button" class="btn btn-sm <?= $disagreed ? 'btn-danger' : 'btn-secondary' ?>" aria-pressed="<?= $disagreed ? 'true' : 'false' ?>" data-open="verdict-<?= (int)$e['id'] ?>"><?= icon('thumbs-down') ?>AI had ongelijk…</button>
                </div>
            </div>
            <dialog class="modal" id="verdict-<?= (int)$e['id'] ?>" aria-labelledby="verdict-title-<?= (int)$e['id'] ?>">
                <form method="POST" action="<?= htmlspecialchars($back) ?>">
                    <div class="modal-header">
                        <h2 id="verdict-title-<?= (int)$e['id'] ?>">AI had ongelijk (#<?= (int)$e['id'] ?>)</h2>
                        <button type="button" class="btn btn-ghost btn-icon" data-close aria-label="Sluiten"><?= icon('x') ?></button>
                    </div>
                    <div class="modal-body">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="teacher_verdict">
                        <input type="hidden" name="evaluation_id" value="<?= (int)$e['id'] ?>">
                        <input type="hidden" name="verdict" value="disagree">
                        <p class="text-sm">Wat was er mis? Niet verplicht, maar de AI-leerronde gebruikt het om de rubric van deze opdracht bij te stellen.</p>
                        <div class="field">
                            <label for="verdict-reason-<?= (int)$e['id'] ?>">Reden</label>
                            <select name="reason" id="verdict-reason-<?= (int)$e['id'] ?>">
                                <option value="">Geen reden opgeven</option>
                                <?php foreach (AI_VERDICT_REASONS as $key => $label): ?><option value="<?= $key ?>" <?= ($e['teacher_verdict_reason'] ?? '') === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="verdict-note-<?= (int)$e['id'] ?>">Notitie <span class="muted">(optioneel)</span></label>
                            <textarea name="note" id="verdict-note-<?= (int)$e['id'] ?>" rows="3" maxlength="<?= AI_VERDICT_NOTE_MAX_LENGTH ?>" placeholder="Bijvoorbeeld: de huismeester is dezelfde persoon als de conciërge."><?= htmlspecialchars((string)($e['teacher_verdict_note'] ?? '')) ?></textarea>
                            <div class="hint">Maximaal <?= AI_VERDICT_NOTE_MAX_LENGTH ?> tekens. Gaat naar de AI-leerronde als tekst van de operator; noem geen teamnamen.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-close>Annuleren</button>
                        <button type="submit" class="btn btn-danger"><?= icon('thumbs-down') ?>AI had ongelijk</button>
                    </div>
                </form>
            </dialog>
            <?php if ($e['team_message'] !== null): ?><div class="quote"><strong>Team:</strong> <?= nl2br(htmlspecialchars($e['team_message'])) ?></div><?php endif; ?>
            <div class="eval-body">
                <?php if (trim((string)$e['reason']) !== ''): ?><div><strong>Reden:</strong> <?= nl2br(htmlspecialchars($e['reason'])) ?></div><?php endif; ?>
                <?php if (trim((string)$e['reply_text']) !== ''): ?><div><strong><?= in_array($e['decision'], ['reply', 'level_up'], true) ? 'Verstuurd aan het team' : 'Voorgestelde reactie' ?>:</strong> <?= nl2br(htmlspecialchars($e['reply_text'])) ?></div><?php endif; ?>
                <?php if ($e['teacher_verdict'] === 'disagree' && (($e['teacher_verdict_reason'] ?? null) !== null || ($e['teacher_verdict_note'] ?? null) !== null)): ?>
                    <div><strong>Operator: AI had ongelijk</strong><?= ($e['teacher_verdict_reason'] ?? null) !== null ? ' — ' . htmlspecialchars(AI_VERDICT_REASONS[$e['teacher_verdict_reason']] ?? $e['teacher_verdict_reason']) : '' ?><?= ($e['teacher_verdict_note'] ?? null) !== null ? '<br><span class="muted">“' . nl2br(htmlspecialchars($e['teacher_verdict_note'])) . '”</span>' : '' ?></div>
                <?php endif; ?>
                <div class="muted small">Agent <?= htmlspecialchars((string)$e['agent_id']) ?> · <?= htmlspecialchars((string)$e['models']) ?><?= $e['duration_ms'] !== null ? ' · ' . round((int)$e['duration_ms'] / 1000, 1) . ' s' : '' ?></div>
            </div>
            <details>
                <summary>Uitvoer van de agents</summary>
                <div class="agents">
                    <?= renderAgentJson('Intentie', $e['intent_json']) ?>
                    <?= renderAgentJson('Hulp-agent', $e['helper_json']) ?>
                    <?= renderAgentJson('Beoordelaar', $e['assessor_json']) ?>
                    <?= renderAgentJson('Validator', $e['validator_json']) ?>
                </div>
            </details>
        </div>
    <?php endforeach; ?>
    <?php if (!$evaluations): ?>
        <div class="card"><?= emptyState('search', 'Geen beoordelingen gevonden.') ?></div>
    <?php endif; ?>
<?php include 'admin_footer.php'; ?>
