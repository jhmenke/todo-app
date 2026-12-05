<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app.php';

function expect_import(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function run_import(array $args): array {
    $script = dirname(__DIR__) . '/scripts/import-todoist.php';
    $process = proc_open([PHP_BINARY, $script, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch the importer');
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $output, $error];
}

$directory = sys_get_temp_dir() . '/todoist-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$database = $directory . '/test.sqlite3';
$export = $directory . '/Example [project1].csv';
$decisions = $directory . '/years.json';
try {
    $db = new PDO('sqlite:' . $database);
    db_init($db);
    $db->exec("INSERT INTO users (id,email,password_hash) VALUES (1,'owner@example.test','test')");

    $headers = ['TYPE', 'CONTENT', 'DESCRIPTION', 'PRIORITY', 'INDENT', 'DATE', 'DATE_LANG', 'TIMEZONE', 'AUTHOR', 'RESPONSIBLE', 'REMINDER_OFFSET'];
    $out = fopen($export, 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ',', '"', '');
    $comment = "File, details\n[Example](https://example.test/a)";
    foreach ([
        ['TYPE' => 'section', 'CONTENT' => 'Ideas'],
        ['TYPE' => 'task', 'CONTENT' => 'Parent', 'PRIORITY' => '1', 'INDENT' => '1'],
        ['TYPE' => 'task', 'CONTENT' => 'Child', 'PRIORITY' => '2', 'INDENT' => '2'],
        ['TYPE' => 'task', 'CONTENT' => 'Grandchild', 'DESCRIPTION' => "A\nB", 'PRIORITY' => '3', 'INDENT' => '3',
            'DATE' => '29. Feb. 10:00', 'DATE_LANG' => 'de', 'TIMEZONE' => 'Europe/Berlin'],
        ['TYPE' => 'reminder', 'CONTENT' => 'Reminder', 'REMINDER_OFFSET' => '0'],
        ['TYPE' => 'note', 'CONTENT' => $comment, 'AUTHOR' => 'Source Author (1)', 'DATE' => '2024-02-28T15:22:05.123456Z'],
    ] as $row) {
        fputcsv($out, array_map(fn($column) => $row[$column] ?? '', $headers), ',', '"', '');
    }
    fclose($out);

    $args = ['--db', $database, '--user-id', '1', '--source', $directory, '--timezone', 'UTC'];
    $before = hash_file('sha256', $database);
    [$code, $output, $error] = run_import($args);
    expect_import($code === 0, $error);
    $preview = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect_import($preview['dry_run'] && $preview['grandchildren'] === 1, 'Expected one staged grandchild');
    expect_import(count($preview['unresolved_dates']) === 1, 'Expected a year decision');
    expect_import(hash_file('sha256', $database) === $before, 'Preview modified the source database');
    [$code] = run_import([...$args, '--apply']);
    expect_import($code !== 0 && hash_file('sha256', $database) === $before, 'An unresolved apply modified the source database');

    file_put_contents($decisions, json_encode([$preview['unresolved_dates'][0]['key'] => 2024], JSON_THROW_ON_ERROR));
    $apply = [...$args, '--date-years', $decisions, '--apply'];
    [$code, $output, $error] = run_import($apply);
    expect_import($code === 0, $error);
    $applied = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect_import($applied['tasks'] === 3 && $applied['comments'] === 1, 'Apply returned unexpected counts');
    $child = $db->query("SELECT t.active_at, t.description, p.title AS parent
        FROM todos t JOIN todos p ON p.id=t.parent_id WHERE t.title='Grandchild'")->fetch(PDO::FETCH_ASSOC);
    expect_import($child === ['active_at' => '2024-02-29 09:00:00', 'description' => "A\nB", 'parent' => 'Child'], 'Grandchild fields changed');
    $note = $db->query('SELECT body, source_author, created_at FROM comments')->fetch(PDO::FETCH_ASSOC);
    expect_import($note === ['body' => $comment, 'source_author' => 'Source Author (1)', 'created_at' => '2024-02-28 15:22:05.123456'], 'Comment fields changed');
    $tag_visibility = $db->query('SELECT name, task_only FROM tags ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    expect_import($tag_visibility === ['Example' => 0, 'Example / Ideas' => 1], 'Only the project should be in the sidebar');
    [$code, $output, $error] = run_import($apply);
    expect_import($code === 0, $error);
    $repeat = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect_import($repeat['unchanged_projects'] === 1 && $repeat['tasks'] === 0, 'Identical run duplicated tasks');
    file_put_contents($export, "\n", FILE_APPEND);
    [$code, , $error] = run_import([...$args, '--apply']);
    expect_import($code !== 0 && str_contains($error, 'different version'), 'A changed export should require reconciliation');
    expect_import((int)$db->query('SELECT COUNT(*) FROM todos')->fetchColumn() === 3, 'Changed export inserted tasks');

    $legacy = new PDO('sqlite::memory:');
    $legacy->exec("
        CREATE TABLE tags (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT);
        CREATE TABLE todo_tags (todo_id INTEGER, tag_id INTEGER);
        CREATE TABLE todoist_import_tasks (todo_id INTEGER);
        INSERT INTO tags VALUES (1,1,'Example'), (2,1,'Example / Ideas'), (3,1,'Example / Empty'),
            (4,1,'Other / Tag'), (5,2,'Example / Ideas');
        INSERT INTO todoist_import_tasks VALUES (100);
        INSERT INTO todo_tags VALUES (100,1), (100,2);
    ");
    migrate_todoist_section_tags($legacy, false);
    migrate_todoist_section_tags($legacy, false);
    $visible = $legacy->query('SELECT id FROM tags WHERE task_only=0 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    expect_import($visible === [1,4,5], 'Legacy migration must hide all imported sections for the importing account');
    echo "Todoist importer checks passed.\n";
} finally {
    $db = null;
    foreach (glob($directory . '/*') as $path) unlink($path);
    rmdir($directory);
}
