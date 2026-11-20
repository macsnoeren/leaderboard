<?php
/**
 * Schematest: een verse installatie (htdocs/setup.php + bin/migrate.php) heeft alle kolommen en tabellen die de
 * code verwacht, en migrate.php mag twee keer draaien. Werkt op een kopie van conf/, htdocs/setup.php en
 * bin/migrate.php in een tijdelijke map met een eigen config.php, zodat de echte database en config.php (die
 * niet in git staat) er buiten blijven.
 * Uitvoeren: docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/schema_test.php
 */

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? '  ok   ' : '  FOUT ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

function copyTree(string $from, string $to): void {
    @mkdir($to, 0775, true);
    foreach (scandir($from) as $name) {
        if ($name === '.' || $name === '..' || $name === 'config.php') {
            continue;
        }
        is_dir("$from/$name") ? copyTree("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
    }
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/schema_test_' . bin2hex(random_bytes(4));
copyTree("$root/conf", "$tmp/conf");
@mkdir("$tmp/htdocs", 0775, true);
@mkdir("$tmp/bin", 0775, true);
@mkdir("$tmp/database", 0775, true);
copy("$root/htdocs/setup.php", "$tmp/htdocs/setup.php");
copy("$root/bin/migrate.php", "$tmp/bin/migrate.php");
file_put_contents("$tmp/conf/config.php", "<?php\ndefine('DB_FILE', __DIR__ . '/../database/test.db');\ndefine('STORAGE_DIR', __DIR__ . '/../storage');\n"
    . "define('ENABLE_EMAIL', false);\ndefine('BASE_URL', 'http://localhost');\n");

$php = escapeshellarg(PHP_BINARY);
exec("cd " . escapeshellarg("$tmp/htdocs") . " && $php setup.php 2>&1", $out, $setupStatus);
check('setup.php draait', $setupStatus === 0);
exec("$php " . escapeshellarg("$tmp/bin/migrate.php") . " 2>&1", $out1, $first);
check('migrate.php draait', $first === 0);
exec("$php " . escapeshellarg("$tmp/bin/migrate.php") . " 2>&1", $out2, $second);
check('migrate.php twee keer draaien geeft geen fout', $second === 0 && strpos(implode("\n", $out2), 'mislukt') === false);

$db = new PDO('sqlite:' . "$tmp/database/test.db");
function columns(PDO $db, string $table): array {
    return array_column($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
}
$evaluation = columns($db, 'ai_evaluations');
foreach (['teacher_verdict_reason', 'teacher_verdict_note', 'rubric_hash', 'agent_version'] as $column) {
    check("ai_evaluations.$column", in_array($column, $evaluation, true));
}
check('assignments.ai_rubric_proposal', in_array('ai_rubric_proposal', columns($db, 'assignments'), true));
$dialog = columns($db, 'assignment_ai_dialog');
check('assignment_ai_dialog.kind en job_id', in_array('kind', $dialog, true) && in_array('job_id', $dialog, true));
check('tabel ai_rubric_versions', columns($db, 'ai_rubric_versions') === ['id', 'game_id', 'assignment_id', 'hash', 'rubric_json', 'source', 'job_id', 'created_by', 'created_at']);

// Een database van vóór de leerronde: bestaande dialoogregels worden 'design'
$old = "$tmp/database/old.db";
$odb = new PDO("sqlite:$old");
$odb->exec("CREATE TABLE assignment_ai_dialog (id INTEGER PRIMARY KEY AUTOINCREMENT, assignment_id INTEGER NOT NULL, role TEXT NOT NULL, message TEXT NOT NULL, teacher_id INTEGER, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$odb->exec("INSERT INTO assignment_ai_dialog (assignment_id, role, message) VALUES (1, 'ai', 'Vraag?')");
$odb = null;
file_put_contents("$tmp/conf/config.php", str_replace('test.db', 'old.db', file_get_contents("$tmp/conf/config.php")));
exec("cd " . escapeshellarg("$tmp/htdocs") . " && $php setup.php 2>&1", $out3, $oldSetup);
exec("$php " . escapeshellarg("$tmp/bin/migrate.php") . " 2>&1", $out4, $oldMigrate);
$odb = new PDO("sqlite:$old");
check('bestaande dialoogregel krijgt kind design', $oldMigrate === 0 && $odb->query("SELECT kind FROM assignment_ai_dialog")->fetchColumn() === 'design');

exec('rm -rf ' . escapeshellarg($tmp));
if ($failures > 0) {
    echo "\n$failures test(s) mislukt\n";
    exit(1);
}
echo "\nAlle tests geslaagd\n";
