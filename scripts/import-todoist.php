<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app.php';

function todoist_read_project(string $path, DateTimeZone $timezone, array $years, array &$used_years): array {
    if (!preg_match('/^(.+) \[([A-Za-z0-9_-]+)\]\.csv$/D', basename($path), $filename)) {
        throw new RuntimeException('Expected a Todoist project filename with a bracketed ID: ' . basename($path));
    }
    $bytes = file_get_contents($path);
    if ($bytes === false) throw new RuntimeException('Could not read ' . basename($path));
    $checksum = hash('sha256', $bytes);
    $stream = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes);
        rewind($stream);
        $columns = fgetcsv($stream, null, ',', '"', '');
        $required = ['TYPE', 'CONTENT', 'DESCRIPTION', 'PRIORITY', 'INDENT', 'DATE', 'DATE_LANG', 'TIMEZONE', 'AUTHOR', 'RESPONSIBLE'];
        if ($columns === false || array_diff($required, $columns) || count($columns) !== count(array_unique($columns))) {
            throw new RuntimeException('Invalid header in ' . basename($path));
        }

        $tasks = $sections = $issues = $stack = [];
        $section = $task = null;
        $record = 1;
        while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $record++;
            if ($cells === [null]) continue;
            $location = $filename[2] . ':' . $record;
            if (count($cells) !== count($columns)) throw new RuntimeException("Invalid CSV record {$location}");
            $row = array_combine($columns, $cells);
            if (!array_filter($row, fn($value) => $value !== '')) continue;
            switch ($row['TYPE']) {
                case 'meta':
                    break;
                case 'section':
                    $section = trim($row['CONTENT']);
                    if ($section === '') throw new RuntimeException("Empty section in {$location}");
                    $sections[$section] = $section;
                    $task = null;
                    $stack = [];
                    break;
                case 'task':
                    $depth = filter_var($row['INDENT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (!$depth || $depth > count($stack) + 1 || trim($row['CONTENT']) === '') {
                        throw new RuntimeException("Invalid task title or parent in {$location}");
                    }
                    if (!in_array($row['PRIORITY'], ['1', '2', '3', '4'], true)) {
                        throw new RuntimeException("Invalid priority in {$location}");
                    }
                    $key = $location . ':' . substr($checksum, 0, 12);
                    $active_at = null;
                    if ($row['DATE'] !== '') {
                        $date = todoist_due_date($row, $timezone, $years[$key] ?? null, $location);
                        $active_at = $date['active_at'];
                        if ($date['yearless'] && array_key_exists($key, $years)) {
                            $used_years[$key] = true;
                        } elseif ($date['yearless']) {
                            $issues[] = [
                                'key' => $key,
                                'project' => $filename[1],
                                'record' => $record,
                                'title' => $row['CONTENT'],
                                'date' => $row['DATE'],
                            ];
                        }
                    }
                    $task = count($tasks);
                    $tasks[] = [
                        'record' => $record,
                        'title' => $row['CONTENT'],
                        'description' => $row['DESCRIPTION'] === '' ? null : $row['DESCRIPTION'],
                        'priority' => (int)$row['PRIORITY'],
                        'active_at' => $active_at,
                        'parent' => $depth === 1 ? null : $stack[$depth - 2],
                        'depth' => $depth,
                        'section' => $section,
                        'notes' => [],
                        'reminders' => [],
                        'source' => array_diff_key($row, array_flip(['TYPE', 'CONTENT', 'DESCRIPTION'])),
                    ];
                    $stack = array_slice($stack, 0, $depth - 1);
                    $stack[] = $task;
                    break;
                case 'note':
                    if ($task === null || trim($row['CONTENT']) === '') {
                        throw new RuntimeException("Comment without a task or body in {$location}");
                    }
                    $stamp = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $row['DATE'], new DateTimeZone('UTC'));
                    if (!$stamp || $stamp->format('Y-m-d\TH:i:s.u\Z') !== $row['DATE']) {
                        throw new RuntimeException("Invalid comment timestamp in {$location}");
                    }
                    $tasks[$task]['notes'][] = [
                        $row['CONTENT'],
                        $row['AUTHOR'] === '' ? null : $row['AUTHOR'],
                        $stamp->format('Y-m-d H:i:s.u'),
                    ];
                    break;
                case 'reminder':
                    if ($task === null) throw new RuntimeException("Reminder without a task in {$location}");
                    $tasks[$task]['reminders'][] = $row;
                    break;
                default:
                    throw new RuntimeException("Unknown row type in {$location}");
            }
        }
    } finally {
        fclose($stream);
    }

    return [
        'id' => $filename[2], 'name' => $filename[1], 'checksum' => $checksum,
        'sections' => array_values($sections), 'tasks' => $tasks, 'issues' => $issues,
    ];
}

function todoist_due_date(array $row, DateTimeZone $target, ?int $year, string $location): array {
    $months = [
        'jan' => 1, 'januar' => 1, 'feb' => 2, 'februar' => 2, 'mär' => 3, 'märz' => 3,
        'apr' => 4, 'april' => 4, 'mai' => 5, 'jun' => 6, 'juni' => 6, 'jul' => 7, 'juli' => 7,
        'aug' => 8, 'august' => 8, 'sep' => 9, 'sept' => 9, 'september' => 9,
        'okt' => 10, 'oktober' => 10, 'nov' => 11, 'november' => 11, 'dez' => 12, 'dezember' => 12,
    ];
    $input = mb_strtolower(trim($row['DATE']), 'UTF-8');
    $pattern = '/^(\d{1,2})\.?\s+(\p{L}+)\.?(?:\s+(\d{4}))?(?:\s+(\d{1,2}):(\d{2}))?$/uD';
    if ($row['DATE_LANG'] !== 'de' || !preg_match($pattern, $input, $parts, PREG_UNMATCHED_AS_NULL)) {
        throw new RuntimeException("Unsupported Todoist date format in {$location}");
    }
    [, $day, $month_name, $source_year, $hour, $minute] = $parts;
    $month = $months[$month_name] ?? 0;
    $resolved_year = $source_year === null ? $year : (int)$source_year;
    // Validate a yearless month/day against a leap year while its actual year is pending.
    if (!checkdate($month, (int)$day, $resolved_year ?? 2000) || (int)$hour > 23 || (int)$minute > 59) {
        throw new RuntimeException("Invalid Todoist date in {$location}");
    }
    $yearless = $source_year === null;
    if ($resolved_year === null) return ['active_at' => null, 'yearless' => $yearless];

    $date = sprintf('%04d-%02d-%02d', $resolved_year, $month, $day);
    if ($hour === null) return ['active_at' => resolve_active_at($date, ''), 'yearless' => $yearless];
    $local = $date . sprintf(' %02d:%02d:00', $hour, $minute);
    $source_timezone = $row['TIMEZONE'] !== '' ? new DateTimeZone($row['TIMEZONE']) : $target;
    $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $source_timezone);
    if (!$instant || $instant->format('Y-m-d H:i:s') !== $local) {
        throw new RuntimeException("Invalid due time in the source timezone in {$location}");
    }
    return ['active_at' => $instant->setTimezone($target)->format('Y-m-d H:i:s'), 'yearless' => $yearless];
}

function todoist_import(PDO $db, int $uid, array $projects, bool $dry_run): array {
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('BEGIN IMMEDIATE');
    try {
        $account = $db->prepare('SELECT 1 FROM users WHERE id=?');
        $account->execute([$uid]);
        if (!$account->fetchColumn()) throw new RuntimeException('The selected account does not exist');
        db_init($db, true);
        $db->exec("
            CREATE TABLE IF NOT EXISTS todoist_import_projects (
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                project_id TEXT NOT NULL,
                checksum TEXT NOT NULL,
                PRIMARY KEY (user_id, project_id)
            );
            CREATE TABLE IF NOT EXISTS todoist_import_tasks (
                todo_id INTEGER PRIMARY KEY REFERENCES todos(id) ON DELETE CASCADE,
                project_id TEXT NOT NULL,
                source_record INTEGER NOT NULL,
                source_metadata TEXT NOT NULL,
                reminders TEXT NOT NULL
            );
        ");

        $summary = array_fill_keys([
            'projects', 'unchanged_projects', 'sections', 'tags_created', 'tasks', 'subtasks', 'grandchildren',
            'descriptions', 'comments', 'reminders_preserved', 'assigned_tasks', 'scheduled_tasks', 'existing_title_matches',
        ], 0);
        $summary['dry_run'] = $dry_run;
        $summary['user_id'] = $uid;
        $summary['unresolved_dates'] = [];
        $summary['title_matches'] = [];
        $lookup = $db->prepare('SELECT checksum FROM todoist_import_projects WHERE user_id=? AND project_id=?');
        $pending = [];
        foreach ($projects as $project) {
            $lookup->execute([$uid, $project['id']]);
            $previous = $lookup->fetchColumn();
            if ($previous === $project['checksum']) {
                $summary['unchanged_projects']++;
                continue;
            }
            if ($previous !== false) throw new RuntimeException("Already imported a different version of project {$project['id']}");
            $pending[] = $project;
            array_push($summary['unresolved_dates'], ...$project['issues']);
        }
        if (!$dry_run && $summary['unresolved_dates']) {
            throw new RuntimeException('Resolve or explicitly omit every yearless date with --date-years before applying');
        }

        $titles = $db->prepare('SELECT title, id, active_at FROM todos WHERE user_id=? ORDER BY id');
        $titles->execute([$uid]);
        $existing_titles = $titles->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
        $tag_count = $db->prepare('SELECT COUNT(*) FROM tags WHERE user_id=?');
        $tag_count->execute([$uid]);
        $initial_tags = (int)$tag_count->fetchColumn();
        $insert_project = $db->prepare('INSERT INTO todoist_import_projects VALUES (?,?,?)');
        $insert_todo = $db->prepare('INSERT INTO todos (user_id,title,description,active_at,priority,parent_id) VALUES (?,?,?,?,?,?)');
        $insert_source = $db->prepare('INSERT INTO todoist_import_tasks VALUES (?,?,?,?,?)');
        $insert_tag = $db->prepare('INSERT INTO todo_tags (todo_id,tag_id) VALUES (?,?)');
        $mark_section_tag = $db->prepare('UPDATE tags SET task_only=1 WHERE id=?');
        $insert_comment = $db->prepare('INSERT INTO comments (todo_id,user_id,body,source_author,created_at) VALUES (?,?,?,?,?)');
        foreach ($pending as $project) {
            $insert_project->execute([$uid, $project['id'], $project['checksum']]);
            $summary['projects']++;
            $project_tag = find_or_create_tag($uid, $project['name'], $db);
            $section_tags = [];
            foreach ($project['sections'] as $section) {
                $section_tag = find_or_create_tag($uid, $project['name'] . ' / ' . $section, $db);
                $section_tags[$section] = $section_tag;
                $mark_section_tag->execute([$section_tag]);
            }
            $summary['sections'] += count($project['sections']);
            $ids = [];
            foreach ($project['tasks'] as $index => $task) {
                $parent_id = $task['parent'] === null ? null : $ids[$task['parent']];
                $insert_todo->execute([$uid, $task['title'], $task['description'], $task['active_at'], $task['priority'], $parent_id]);
                $id = $ids[$index] = (int)$db->lastInsertId();
                $insert_tag->execute([$id, $project_tag]);
                if ($task['section'] !== null) $insert_tag->execute([$id, $section_tags[$task['section']]]);
                $insert_source->execute([
                    $id, $project['id'], $task['record'],
                    json_encode($task['source'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    json_encode($task['reminders'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
                foreach ($task['notes'] as $note) $insert_comment->execute([$id, $uid, ...$note]);

                $summary['tasks']++;
                $summary['subtasks'] += (int)($task['depth'] === 2);
                $summary['grandchildren'] += (int)($task['depth'] >= 3);
                $summary['descriptions'] += (int)($task['description'] !== null);
                $summary['comments'] += count($task['notes']);
                $summary['reminders_preserved'] += count($task['reminders']);
                $summary['assigned_tasks'] += (int)($task['source']['RESPONSIBLE'] !== '');
                $summary['scheduled_tasks'] += (int)($task['active_at'] !== null);
                if (isset($existing_titles[$task['title']])) {
                    $summary['existing_title_matches']++;
                    $summary['title_matches'][] = [
                        'project' => $project['name'], 'record' => $task['record'], 'title' => $task['title'],
                        'imported_active_at' => $task['active_at'], 'existing' => $existing_titles[$task['title']],
                    ];
                }
            }
        }
        $tag_count->execute([$uid]);
        $summary['tags_created'] = (int)$tag_count->fetchColumn() - $initial_tags;
        if ($db->query('PRAGMA foreign_key_check')->fetch()) {
            throw new RuntimeException('Foreign key check failed');
        }
        $db->exec($dry_run ? 'ROLLBACK' : 'COMMIT');
        return $summary;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function todoist_rehearse(string $source, int $uid, array $projects): array {
    $temp = tempnam(sys_get_temp_dir(), 'todoist-rehearsal-');
    if ($temp === false) throw new RuntimeException('Could not create a temporary database');
    try {
        $original = new SQLite3($source, SQLITE3_OPEN_READONLY);
        $original->enableExceptions(true);
        $original->busyTimeout(5000);
        $copy = new SQLite3($temp, SQLITE3_OPEN_READWRITE);
        $copy->enableExceptions(true);
        if (!$original->backup($copy)) throw new RuntimeException('Could not snapshot the database');
        $copy->close();
        $original->close();
        return todoist_import(new PDO('sqlite:' . $temp), $uid, $projects, true);
    } finally {
        unlink($temp);
    }
}

function todoist_import_cli(): void {
    $usage = "Usage: php scripts/import-todoist.php --db FILE --user-id ID --source DIR --timezone ZONE [--date-years FILE] [--apply]\n";
    $options = getopt('', ['db:', 'user-id:', 'source:', 'timezone:', 'date-years:', 'apply', 'help'], $rest);
    if (isset($options['help'])) {
        echo $usage;
        return;
    }
    foreach (['db', 'user-id', 'source', 'timezone'] as $required) {
        if (!isset($options[$required]) || !is_string($options[$required]) || $options[$required] === '') {
            throw new RuntimeException($usage);
        }
    }
    if ($rest !== $_SERVER['argc']) throw new RuntimeException($usage);
    $db_path = realpath($options['db']);
    $source = realpath($options['source']);
    $uid = filter_var($options['user-id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$uid || $db_path === false || !is_file($db_path) || $source === false || !is_dir($source)) {
        throw new RuntimeException('Provide an existing database, export directory and positive account ID');
    }
    $timezone = new DateTimeZone($options['timezone']);
    $years = [];
    if (isset($options['date-years'])) {
        $json = file_get_contents($options['date-years']);
        if ($json === false) throw new RuntimeException('Could not read --date-years file');
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) throw new RuntimeException('Expected a JSON object in --date-years');
        $years = (array)$decoded;
        foreach ($years as $year) {
            if ($year !== null && (!is_int($year) || $year < 1 || $year > 9999)) {
                throw new RuntimeException('Year decisions must be calendar years or null to leave a task unscheduled');
            }
        }
    }

    $files = glob($source . '/*.csv');
    if (!$files) throw new RuntimeException('The export directory has no CSV files');
    $projects = $used_years = [];
    foreach ($files as $file) {
        $project = todoist_read_project($file, $timezone, $years, $used_years);
        if (isset($projects[$project['id']])) throw new RuntimeException("Duplicate project {$project['id']}");
        $projects[$project['id']] = $project;
    }
    if (array_diff_key($years, $used_years)) throw new RuntimeException('One or more year decisions do not match these CSVs');

    $summary = isset($options['apply'])
        ? todoist_import(new PDO('sqlite:' . $db_path), $uid, $projects, false)
        : todoist_rehearse($db_path, $uid, $projects);
    echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

try {
    todoist_import_cli();
} catch (Throwable $e) {
    fwrite(STDERR, rtrim($e->getMessage()) . PHP_EOL);
    exit(1);
}
