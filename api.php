<?php
// Catch fatal errors (missing extensions, etc.) and return JSON instead of empty 500
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log($e['message'] . ' in ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        echo json_encode(['error' => 'Server error']);
    }
});

require_once __DIR__ . '/app.php';

start_session();

header('Content-Type: application/json');

try {

$user   = session_user();
$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!$user) { json_out(['error' => t('error.unauthenticated')], 401); }

$read_actions = ['todos','todo','tags','comments','shares','find_user','settings','get_files'];
if (!in_array($action, $read_actions, true) && $method !== 'POST') {
    json_out(['error' => t('error.method')], 405);
}

if ($method === 'POST' && !csrf_verify()) {
    json_out(['error' => t('error.csrf')], 403);
}

$uid = (int)$user['id'];
$body = json_in();

// ─── Route ────────────────────────────────────────────────────
match ($action) {
    'todos'           => get_todos($uid),
    'todo'            => get_todo($uid),
    'preview_todo_schedule' => preview_todo_schedule($body),
    'create_todo'     => create_todo($uid, $body),
    'update_todo'     => update_todo($uid, $body),
    'delete_todo'     => delete_todo($uid, $body),
    'complete_todo'   => complete_todo($uid, $body),
    'uncomplete_todo' => uncomplete_todo($uid, $body),
    'tags'            => get_tags($uid),
    'create_tag'      => create_tag($uid, $body),
    'update_tag'      => update_tag($uid, $body),
    'delete_tag'      => delete_tag($uid, $body),
    'delete_project'  => delete_project($uid, $body),
    'comments'        => get_comments($uid),
    'add_comment'     => add_comment($uid, $body),
    'shares'          => get_shares($uid),
    'add_share'       => add_share($uid, $body),
    'remove_share'    => remove_share($uid, $body),
    'find_user'       => find_user($uid),
    'settings'        => get_settings($uid),
    'update_settings' => update_settings($uid, $body),
    'verify_email'    => send_verification_email($uid),
    'telegram_link'   => telegram_link($uid),
    'telegram_unlink' => telegram_unlink($uid),
    'change_password' => change_password($uid, $body),
    'logout'          => logout(),
    'get_files'       => get_files($uid),
    'upload_file'     => upload_file($uid),
    'delete_file'     => delete_file($uid, $body),
    default           => json_out(['error' => t('error.unknown')], 400),
};

} catch (Throwable $e) {
    error_log($e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    json_out(['error' => t('error.server')], 500);
}

// ─── Todos ────────────────────────────────────────────────────
function get_todos(int $uid): never {
    $tag_id = isset($_GET['tag_id']) && $_GET['tag_id'] !== '' ? (int)$_GET['tag_id'] : null;
    $status = $_GET['status'] ?? 'pending';
    $sort   = in_array($_GET['sort'] ?? '', ['active_at','created_at','title','completed_at','priority']) ? $_GET['sort'] : 'active_at';
    $dir    = ($_GET['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
    $q      = trim((string)($_GET['q'] ?? ''));
    $include_summary = ($_GET['include_summary'] ?? '') === '1';

    $access = '(t.user_id = :uid OR EXISTS (SELECT 1 FROM todo_shares ts WHERE ts.todo_id = t.id AND ts.user_id = :uid))';
    $where  = [$access];
    $params = [':uid' => $uid];

    if ($status === 'pending') {
        $where[] = 't.completed_at IS NULL AND (t.active_at IS NULL OR t.active_at > datetime("now", "localtime"))';
    } elseif ($status === 'active') {
        $where[] = 't.completed_at IS NULL AND t.active_at IS NOT NULL AND t.active_at <= datetime("now", "localtime")';
    } elseif ($status === 'today') {
        $where[] = 't.completed_at IS NULL AND t.active_at IS NOT NULL AND date(t.active_at) <= date("now", "localtime")';
    } elseif ($status === 'scheduled') {
        $where[] = 't.completed_at IS NULL AND t.active_at IS NOT NULL';
    } elseif ($status === 'scheduled_today') {
        $where[] = 't.completed_at IS NULL AND date(t.active_at) = date("now", "localtime")';
    } elseif ($status === 'overdue') {
        $where[] = 't.completed_at IS NULL AND date(t.active_at) < date("now", "localtime")';
    } elseif ($status === 'upcoming') {
        $where[] = 't.completed_at IS NULL AND date(t.active_at) > date("now", "localtime")';
    } elseif ($status === 'completed') {
        $where[] = 't.completed_at IS NOT NULL';
    } elseif ($status === 'uncategorized') {
        $where[] = 'NOT EXISTS (
            SELECT 1 FROM todo_tags tt JOIN tags project ON project.id = tt.tag_id
            WHERE tt.todo_id = t.id AND project.task_only = 0
        )';
    }

    if (($_GET['hide_completed'] ?? '0') === '1') {
        $where[] = 't.completed_at IS NULL';
    }

    if ($status === 'completed') {
        if (!empty($_GET['completed_from'])) {
            $from = DateTime::createFromFormat('Y-m-d', $_GET['completed_from']);
            if ($from) { $where[] = 't.completed_at >= :completed_from'; $params[':completed_from'] = $from->format('Y-m-d') . ' 00:00:00'; }
        }
        if (!empty($_GET['completed_to'])) {
            $to = DateTime::createFromFormat('Y-m-d', $_GET['completed_to']);
            if ($to) { $where[] = 't.completed_at <= :completed_to'; $params[':completed_to'] = $to->format('Y-m-d') . ' 23:59:59'; }
        }
    }

    if ($tag_id !== null) {
        $where[] = 'EXISTS (SELECT 1 FROM todo_tags tt WHERE tt.todo_id = t.id AND tt.tag_id = :tag_id)';
        $params[':tag_id'] = $tag_id;
    }

    if ($q !== '') {
        $where[] = 't.title LIKE :q ESCAPE \'\\\'';
        $params[':q'] = '%' . like_escape($q) . '%';
    }

    $order = todo_order_sql($sort, $dir);
    $sql = todo_select_sql() . "
        WHERE " . implode(' AND ', $where) . "
        GROUP BY t.id
        ORDER BY {$order}
    ";

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $matched = array_map('format_todo', $stmt->fetchAll());

    $todos = nest_todos($uid, $matched, $include_summary);
    if (!$include_summary) json_out($todos);

    $summary = db()->prepare("
        SELECT date('now', 'localtime') AS local_date,
               COUNT(CASE WHEN t.completed_at IS NULL AND t.active_at IS NOT NULL THEN 1 END) AS scheduled,
               COUNT(CASE WHEN t.completed_at IS NULL AND date(t.active_at) = date('now', 'localtime') THEN 1 END) AS scheduled_today,
               COUNT(CASE WHEN t.completed_at IS NULL AND date(t.active_at) < date('now', 'localtime') THEN 1 END) AS overdue,
               COUNT(t.completed_at) AS completed
        FROM todos t
        WHERE {$access}
    ");
    $summary->execute([':uid' => $uid]);
    json_out(['todos' => $todos, 'summary' => $summary->fetch()]);
}

function get_todo(int $uid): never {
    $id = (int)($_GET['id'] ?? 0);
    $todo = fetch_todo($uid, $id);
    if (!$todo) json_out(['error' => t('error.not_found')], 404);
    json_out($todo);
}

function preview_todo_schedule(array $b): never {
    $title = $b['title'] ?? '';
    if (!is_string($title)) json_out(['error' => t('error.title_required')], 422);
    $schedule = schedule_from_task_title(trim($title));
    json_out(['active_at' => $schedule['active_at']]);
}

function create_todo(int $uid, array $b): never {
    $title = trim($b['title'] ?? '');
    if ($title === '') json_out(['error' => t('error.title_required')], 422);
    $description = isset($b['description']) && is_string($b['description']) ? trim($b['description']) : null;

    $requested_date = $b['active_at'] ?? '';
    $active_at      = parse_datetime($requested_date);
    $recur_type     = in_array($b['recur_type'] ?? '', ['daily','weekly','monthly','custom']) ? $b['recur_type'] : null;
    $recur_interval = max(1, (int)($b['recur_interval'] ?? 1));
    $recur_days     = ($recur_type === 'weekly' && !empty($b['recur_days'])) ? json_encode($b['recur_days']) : null;
    $recur_ends_at  = parse_datetime($b['recur_ends_at'] ?? '');
    $recur_parent   = isset($b['recur_parent_id']) ? (int)$b['recur_parent_id'] : null;
    $priority       = clamp_priority($b['priority'] ?? 4);
    $parent_id      = isset($b['parent_id']) && $b['parent_id'] !== '' && $b['parent_id'] !== null ? (int)$b['parent_id'] : null;

    if ($parent_id) {
        $parent = fetch_todo_raw($uid, $parent_id);
        if (!$parent || !$parent['is_owner']) json_out(['error' => t('error.parent')], 403);
        $recur_type = $recur_days = $recur_ends_at = $recur_parent = null;
        $recur_interval = 1;
    } elseif ($requested_date === '' && ($b['smart_schedule'] ?? false) === true) {
        $schedule = schedule_from_task_title($title);
        $title = $schedule['title'];
        $active_at = $schedule['active_at'];
    }

    $stmt = db()->prepare('INSERT INTO todos (user_id,title,description,active_at,recur_type,recur_interval,recur_days,recur_ends_at,recur_parent_id,priority,parent_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$uid, $title, $description, $active_at, $recur_type, $recur_interval, $recur_days, $recur_ends_at, $recur_parent, $priority, $parent_id]);
    $todo_id = (int)db()->lastInsertId();

    sync_tags($todo_id, $uid, $b['tag_ids'] ?? []);
    json_out(fetch_todo($uid, $todo_id));
}

function update_todo(int $uid, array $b): never {
    $id   = (int)($b['id'] ?? 0);
    $todo = fetch_todo_raw($uid, $id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);

    $title          = trim($b['title'] ?? $todo['title']);
    $description    = isset($b['description']) && is_string($b['description']) ? trim($b['description']) : null;
    $update_schedule = array_key_exists('active_at', $b);
    $active_at      = $update_schedule ? parse_datetime($b['active_at'] ?? '') : null;
    if (!$update_schedule && ($b['smart_schedule'] ?? false) === true && $title !== trim($todo['title'])) {
        $schedule = schedule_from_task_title($title);
        $title = $schedule['title'];
        $active_at = $schedule['active_at'];
        $update_schedule = $active_at !== null;
    }
    $recur_type     = array_key_exists('recur_type', $b) ? $b['recur_type'] : $todo['recur_type'];
    $recur_type     = in_array($recur_type, ['daily','weekly','monthly','custom'], true) ? $recur_type : null;
    $recur_interval = max(1, (int)($b['recur_interval'] ?? $todo['recur_interval']));
    $recur_days     = ($recur_type === 'weekly') ? json_encode($b['recur_days'] ?? json_decode($todo['recur_days'] ?? '[]', true)) : null;
    $recur_ends_at  = array_key_exists('recur_ends_at', $b) ? parse_datetime($b['recur_ends_at']) : $todo['recur_ends_at'];
    $priority       = array_key_exists('priority', $b) ? clamp_priority($b['priority'], (int)($todo['priority'] ?? 4)) : clamp_priority($todo['priority'] ?? 4);

    if (!empty($todo['parent_id'])) {
        $recur_type = $recur_days = $recur_ends_at = null;
        $recur_interval = 1;
    }

    $db = db();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE todos SET title=:title, description=COALESCE(:description,description),
            schedule_version = schedule_version + CASE WHEN :update_schedule AND active_at IS NOT :active_at THEN 1 ELSE 0 END,
            active_at = CASE WHEN :update_schedule THEN :active_at ELSE active_at END,
            recur_type=:recur_type, recur_interval=:recur_interval, recur_days=:recur_days,
            recur_ends_at=:recur_ends_at, priority=:priority WHERE id=:id')->execute([
                'title' => $title,
                'description' => $description,
                'update_schedule' => (int) $update_schedule,
                'active_at' => $active_at,
                'recur_type' => $recur_type,
                'recur_interval' => $recur_interval,
                'recur_days' => $recur_days,
                'recur_ends_at' => $recur_ends_at,
                'priority' => $priority,
                'id' => $id,
            ]);
        sync_tags($id, $uid, $b['tag_ids'] ?? null, $b['add_tag_ids'] ?? []);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    json_out(fetch_todo($uid, $id));
}

function delete_todo(int $uid, array $b): never {
    $id   = (int)($b['id'] ?? 0);
    $todo = fetch_todo_raw($uid, $id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);
    $db = db();
    $db->beginTransaction();
    try {
        $files = delete_owned_todo_trees($db, $uid, [$id]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    delete_todo_uploads($files);
    json_out(['ok' => true]);
}

function delete_owned_todo_trees(PDO $db, int $uid, array $roots): array {
    if (!$roots) return [];
    $ids = implode(',', array_map('intval', $roots));
    $subtree = "WITH RECURSIVE subtree(id) AS (
        SELECT id FROM todos WHERE id IN ({$ids}) AND user_id = :uid
        UNION
        SELECT t.id FROM todos t JOIN subtree s ON t.parent_id = s.id WHERE t.user_id = :uid
    )";
    $params = ['uid' => $uid];
    $foreign_child = $db->prepare("$subtree
        SELECT 1 FROM todos WHERE parent_id IN (SELECT id FROM subtree) AND user_id != :uid LIMIT 1");
    $foreign_child->execute($params);
    if ($foreign_child->fetchColumn()) throw new RuntimeException('Task hierarchy crosses account boundaries');

    $uploads = $db->prepare("$subtree
        SELECT todo_id, uploaded_by, stored_as FROM files WHERE todo_id IN (SELECT id FROM subtree)");
    $uploads->execute($params);
    $files = $uploads->fetchAll();
    $db->prepare("$subtree
        UPDATE todos SET recur_parent_id = NULL
        WHERE recur_parent_id IN (SELECT id FROM subtree) AND id NOT IN (SELECT id FROM subtree)")->execute($params);
    $db->prepare("$subtree DELETE FROM todos WHERE id IN (SELECT id FROM subtree)")->execute($params);
    return $files;
}

function complete_todo(int $uid, array $b): never {
    $id   = (int)($b['id'] ?? 0);
    $todo = fetch_todo_raw($uid, $id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);

    if (!empty($todo['completed_at'])) {
        json_out(['completed' => true, 'next_todo' => null]);
    }

    db()->prepare('UPDATE todos SET completed_at=datetime("now","localtime") WHERE id=?')->execute([$id]);

    // Spawn next recurrence
    $next = null;
    if ($todo['recur_type']) {
        $next = spawn_recurrence($uid, $todo);
    }

    json_out(['completed' => true, 'next_todo' => $next]);
}

function uncomplete_todo(int $uid, array $b): never {
    $id   = (int)($b['id'] ?? 0);
    $todo = fetch_todo_raw($uid, $id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);
    db()->prepare('UPDATE todos SET completed_at=NULL WHERE id=?')->execute([$id]);
    json_out(fetch_todo($uid, $id));
}

// ─── Tags ─────────────────────────────────────────────────────
function get_tags(int $uid): never {
    $rows = db()->prepare('SELECT * FROM tags WHERE user_id=? ORDER BY name ASC');
    $rows->execute([$uid]);
    json_out($rows->fetchAll());
}

function create_tag(int $uid, array $b): never {
    $name  = trim($b['name'] ?? '');
    $color = $b['color'] ?? '#6366f1';
    if ($name === '') json_out(['error' => t('error.name_required')], 422);
    $stmt = db()->prepare('INSERT INTO tags (user_id,name,color) VALUES (?,?,?)');
    $stmt->execute([$uid, $name, $color]);
    $id = db()->lastInsertId();
    json_out(['id' => (int)$id, 'user_id' => $uid, 'name' => $name, 'color' => $color]);
}

function update_tag(int $uid, array $b): never {
    $id    = (int)($b['id'] ?? 0);
    $name  = trim($b['name'] ?? '');
    $color = $b['color'] ?? '#6366f1';
    if ($name === '') json_out(['error' => t('error.name_required')], 422);
    $stmt = db()->prepare('UPDATE tags SET name=?, color=? WHERE id=? AND user_id=?');
    $stmt->execute([$name, $color, $id, $uid]);
    json_out(['id' => $id, 'user_id' => $uid, 'name' => $name, 'color' => $color]);
}

function delete_tag(int $uid, array $b): never {
    $id = (int)($b['id'] ?? 0);
    db()->prepare('DELETE FROM tags WHERE id=? AND user_id=?')->execute([$id, $uid]);
    json_out(['ok' => true]);
}

function delete_project(int $uid, array $b): never {
    $id = $b['id'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
        json_out(['error' => t('error.not_found')], 404);
    }
    $task_action = $b['task_action'] ?? '';
    if (!in_array($task_action, ['move', 'delete'], true)) {
        json_out(['error' => t('project_delete.choose_action')], 422);
    }

    $db = db();
    $db->exec('BEGIN IMMEDIATE');
    $files = [];
    $params = ['uid' => $uid, 'project' => $id];
    try {
        $project = $db->prepare('SELECT 1 FROM tags WHERE id = :project AND user_id = :uid AND task_only = 0');
        $project->execute($params);
        if (!$project->fetchColumn()) {
            $db->exec('ROLLBACK');
            json_out(['error' => t('error.not_found')], 404);
        }

        $project_tasks = 'SELECT t.id FROM todos t JOIN todo_tags tt ON tt.todo_id = t.id
                          WHERE t.user_id = :uid AND tt.tag_id = :project';
        if ($task_action === 'move') {
            $db->prepare("DELETE FROM todo_tags
                WHERE todo_id IN ({$project_tasks})
                  AND tag_id IN (SELECT id FROM tags WHERE user_id = :uid AND task_only = 0 AND id != :project)
            ")->execute($params);
        } else {
            $tasks = $db->prepare($project_tasks);
            $tasks->execute($params);
            $files = delete_owned_todo_trees($db, $uid, $tasks->fetchAll(PDO::FETCH_COLUMN));
        }
        $db->prepare('DELETE FROM tags WHERE id = :project AND user_id = :uid')->execute($params);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    delete_todo_uploads($files);
    json_out(['ok' => true]);
}

// ─── Comments ─────────────────────────────────────────────────
function get_comments(int $uid): never {
    $todo_id = (int)($_GET['todo_id'] ?? 0);
    if (!can_access_todo($uid, $todo_id)) json_out(['error' => t('error.not_found')], 404);
    $stmt = db()->prepare('SELECT c.*, u.email FROM comments c JOIN users u ON u.id=c.user_id WHERE c.todo_id=? ORDER BY c.created_at ASC, c.id ASC');
    $stmt->execute([$todo_id]);
    json_out($stmt->fetchAll());
}

function add_comment(int $uid, array $b): never {
    $todo_id = (int)($b['todo_id'] ?? 0);
    $body    = trim($b['body'] ?? '');
    if (!can_access_todo($uid, $todo_id)) json_out(['error' => t('error.not_found')], 404);
    if ($body === '') json_out(['error' => t('error.comment_empty')], 422);
    $stmt = db()->prepare('INSERT INTO comments (todo_id,user_id,body) VALUES (?,?,?)');
    $stmt->execute([$todo_id, $uid, $body]);
    $id = db()->lastInsertId();
    $stmt2 = db()->prepare('SELECT c.*, u.email FROM comments c JOIN users u ON u.id=c.user_id WHERE c.id=?');
    $stmt2->execute([$id]);
    json_out($stmt2->fetch());
}

// ─── Shares ───────────────────────────────────────────────────
function get_shares(int $uid): never {
    $todo_id = (int)($_GET['todo_id'] ?? 0);
    $todo    = fetch_todo_raw($uid, $todo_id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_found')], 404);
    $stmt = db()->prepare('SELECT ts.user_id, u.email, u.display_name, ts.shared_at FROM todo_shares ts JOIN users u ON u.id=ts.user_id WHERE ts.todo_id=?');
    $stmt->execute([$todo_id]);
    json_out($stmt->fetchAll());
}

function add_share(int $uid, array $b): never {
    $todo_id = (int)($b['todo_id'] ?? 0);
    $email   = trim($b['email'] ?? '');
    $todo    = fetch_todo_raw($uid, $todo_id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);

    $target = find_share_user($uid, $email);
    if (!$target) json_out(['error' => t('error.no_account')], 404);
    if ((int) $target['id'] === $uid) json_out(['error' => t('error.share_self')], 422);

    try {
        db()->prepare('INSERT INTO todo_shares (todo_id, user_id) VALUES (?,?)')->execute([$todo_id, $target['id']]);
    } catch (PDOException) {
        json_out(['error' => t('error.already_shared')], 422);
    }
    json_out(['user_id' => $target['id'], 'email' => $target['email'], 'display_name' => $target['display_name'] ?? '', 'shared_at' => date('Y-m-d H:i:s')]);
}

function remove_share(int $uid, array $b): never {
    $todo_id    = (int)($b['todo_id'] ?? 0);
    $share_uid  = (int)($b['user_id'] ?? 0);
    $todo       = fetch_todo_raw($uid, $todo_id);
    if (!$todo || !$todo['is_owner']) json_out(['error' => t('error.not_owner')], 403);
    db()->prepare('DELETE FROM todo_shares WHERE todo_id=? AND user_id=?')->execute([$todo_id, $share_uid]);
    json_out(['ok' => true]);
}

function find_user(int $uid): never {
    $query = $_GET['q'] ?? $_GET['email'] ?? '';
    $u = is_string($query) ? find_share_user($uid, $query) : null;
    if (!$u) json_out(['error' => t('error.not_found')], 404);
    json_out(['id' => (int)$u['id'], 'label' => str_contains($query, '@') ? $u['email'] : $u['display_name']]);
}

// ─── Settings ─────────────────────────────────────────────────
function get_settings(int $uid): never {
    $stmt = db()->prepare('SELECT id, email, email_verified, display_name, notify_minutes, telegram_chat_id, notify_channel, locale FROM users WHERE id=?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if (!$row) json_out(['error' => t('error.not_found')], 404);
    $row['telegram_linked'] = !empty($row['telegram_chat_id']);
    $row['telegram_configured'] = telegram_configured();
    $row['email_verified'] = (bool)$row['email_verified'];
    unset($row['telegram_chat_id']);
    json_out($row);
}

function send_verification_email(int $uid): never {
    if (!request_email_verification($uid)) json_out(['error' => t('error.verification_email_failed')], 502);
    json_out(['ok' => true]);
}

function update_settings(int $uid, array $b): never {
    $minutes  = max(1, min(1440, (int)($b['notify_minutes'] ?? 5)));
    $channel  = in_array($b['notify_channel'] ?? '', ['telegram','email','both']) ? $b['notify_channel'] : 'telegram';
    $locale   = normalize_locale($b['locale'] ?? current_locale());
    $name     = normalize_display_name((string) ($b['display_name'] ?? ''));
    if ($name === false) json_out(['error' => t('error.display_name_invalid')], 422);
    try {
        db()->prepare('UPDATE users SET notify_minutes=?, notify_channel=?, locale=?, display_name=? WHERE id=?')
            ->execute([$minutes, $channel, $locale, $name, $uid]);
    } catch (PDOException) {
        json_out(['error' => t('error.display_name_taken')], 422);
    }
    $_SESSION['user']['notify_minutes'] = $minutes;
    set_locale($locale);
    json_out(['ok' => true, 'notify_minutes' => $minutes, 'locale' => $locale, 'display_name' => $name]);
}

function telegram_link(int $uid): never {
    if (!telegram_configured()) json_out(['error' => t('error.telegram_off')], 503);
    $link = telegram_create_link($uid);
    if (!$link) json_out(['error' => t('error.telegram_bot')], 502);
    json_out($link);
}

function telegram_unlink(int $uid): never {
    telegram_unlink_user($uid);
    json_out(['ok' => true, 'telegram_linked' => false]);
}

function change_password(int $uid, array $b): never {
    $current = $b['current'] ?? '';
    $new     = $b['new'] ?? '';
    if (strlen($new) < 8) json_out(['error' => t('error.password_short')], 422);

    $stmt = db()->prepare('SELECT * FROM users WHERE id=?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($current, $row['password_hash'])) {
        json_out(['error' => t('error.password_wrong')], 403);
    }
    if (!replace_password($row, $new)) {
        json_out(['error' => t('error.password_wrong')], 403);
    }
    $row['auth_version']++;
    login_user($row);
    json_out(['ok' => true, 'csrf_token' => csrf_token()]);
}

function logout(): never {
    logout_user();
    json_out(['ok' => true]);
}

// ─── Helpers ──────────────────────────────────────────────────
function clamp_priority(mixed $v, int $default = 4): int {
    $p = (int) ($v ?? $default);
    return max(1, min(4, $p ?: $default));
}

function like_escape(string $s): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

function todo_select_sql(): string {
    return "
        SELECT t.*,
               u.email AS owner_email,
               u.display_name AS owner_display_name,
               (t.user_id = :uid) AS is_owner,
               (SELECT COUNT(*) FROM comments c WHERE c.todo_id = t.id) AS comment_count,
               GROUP_CONCAT(tg.id || '|' || tg.name || '|' || tg.color, ';;') AS tags_raw
        FROM todos t
        JOIN users u ON u.id = t.user_id
        LEFT JOIN todo_tags tt ON tt.todo_id = t.id
        LEFT JOIN tags tg ON tg.id = tt.tag_id
    ";
}

function todo_order_sql(string $sort, string $dir): string {
    if ($sort === 'priority') {
        return "t.priority {$dir}, CASE WHEN t.active_at IS NULL THEN 1 ELSE 0 END, t.active_at ASC";
    }
    $null_last = '';
    if ($sort === 'active_at') $null_last = "CASE WHEN t.active_at IS NULL THEN 1 ELSE 0 END, ";
    elseif ($sort === 'completed_at') $null_last = "CASE WHEN t.completed_at IS NULL THEN 1 ELSE 0 END, ";
    return "{$null_last}t.{$sort} {$dir}";
}

function fetch_children(int $uid, int $parent_id): array {
    $sql = todo_select_sql() . "
        WHERE t.parent_id = :parent_id
          AND (t.user_id = :uid OR EXISTS (SELECT 1 FROM todo_shares ts WHERE ts.todo_id = t.id AND ts.user_id = :uid))
        GROUP BY t.id
        ORDER BY t.completed_at IS NOT NULL, t.priority ASC, t.created_at ASC
    ";
    $stmt = db()->prepare($sql);
    $stmt->execute([':uid' => $uid, ':parent_id' => $parent_id]);
    $out = [];
    foreach ($stmt as $row) {
        $child = format_todo($row);
        $child['children'] = [];
        $out[] = $child;
    }
    return $out;
}

function nest_todos(int $uid, array $matched, bool $matching_only = false): array {
    if (!$matched) return [];
    $ids = implode(',', array_map('intval', array_column($matched, 'id')));
    $access = '(t.user_id = :uid OR EXISTS (SELECT 1 FROM todo_shares ts WHERE ts.todo_id = t.id AND ts.user_id = :uid))';
    $cte = $matching_only ? '' : "
        WITH RECURSIVE descendants(id) AS (
            SELECT t.id FROM todos t WHERE t.parent_id IN ({$ids}) AND {$access}
            UNION
            SELECT t.id FROM todos t JOIN descendants d ON t.parent_id = d.id WHERE {$access}
        )
    ";
    $where = $matching_only
        ? "t.id IN ({$ids}) AND t.parent_id IN ({$ids})"
        : 't.id IN (SELECT id FROM descendants)';
    $stmt = db()->prepare($cte . todo_select_sql() . "
        WHERE {$where}
        GROUP BY t.id
        ORDER BY t.completed_at IS NOT NULL, t.priority ASC, t.created_at ASC, t.id ASC
    ");
    $stmt->execute([':uid' => $uid]);
    $children_by_parent = [];
    $nested_ids = [];
    foreach ($stmt as $row) {
        $child = format_todo($row);
        $children_by_parent[$child['parent_id']][] = $child;
        $nested_ids[$child['id']] = true;
    }

    $need_titles = [];
    foreach ($matched as $todo) {
        if ($todo['parent_id'] !== null && !isset($nested_ids[$todo['id']])) {
            $need_titles[] = $todo['parent_id'];
        }
    }
    $parent_titles = fetch_parent_titles($uid, $need_titles);

    $out = [];
    foreach ($matched as $todo) {
        if (isset($nested_ids[$todo['id']])) continue;
        if ($todo['parent_id'] !== null) {
            $todo['parent_title'] = $parent_titles[$todo['parent_id']] ?? null;
        }
        $out[] = attach_todo_children($todo, $children_by_parent);
    }
    return $out;
}

function attach_todo_children(array $todo, array $children_by_parent): array {
    foreach ($children_by_parent[$todo['id']] ?? [] as $child) {
        $todo['children'][] = attach_todo_children($child, $children_by_parent);
    }
    return $todo;
}

function parse_datetime(string $s): ?string {
    if ($s === '') return null;
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $s)
       ?: DateTime::createFromFormat('Y-m-d H:i:s', $s)
       ?: DateTime::createFromFormat('Y-m-d H:i', $s);
    return $dt ? $dt->format('Y-m-d H:i:s') : null;
}

function format_todo(array $row): array {
    $row['is_owner']      = (bool)$row['is_owner'];
    $row['comment_count'] = (int)$row['comment_count'];
    $row['priority']      = clamp_priority($row['priority'] ?? 4);
    $row['parent_id']     = isset($row['parent_id']) && $row['parent_id'] !== null && $row['parent_id'] !== '' ? (int)$row['parent_id'] : null;
    $row['children']      = $row['children'] ?? [];
    $row['tags']          = [];
    if (!empty($row['tags_raw'])) {
        foreach (explode(';;', $row['tags_raw']) as $part) {
            [$id, $name, $color] = explode('|', $part, 3);
            $row['tags'][] = ['id' => (int)$id, 'name' => $name, 'color' => $color];
        }
    }
    unset($row['tags_raw'], $row['schedule_version']);
    return $row;
}

function fetch_todo(int $uid, int $id): ?array {
    $stmt = db()->prepare("
        SELECT t.*, u.email AS owner_email, u.display_name AS owner_display_name, (t.user_id = :uid) AS is_owner,
               (SELECT COUNT(*) FROM comments c WHERE c.todo_id = t.id) AS comment_count,
               GROUP_CONCAT(tg.id || '|' || tg.name || '|' || tg.color, ';;') AS tags_raw
        FROM todos t
        JOIN users u ON u.id = t.user_id
        LEFT JOIN todo_tags tt ON tt.todo_id = t.id
        LEFT JOIN tags tg ON tg.id = tt.tag_id
        WHERE t.id = :id
          AND (t.user_id = :uid OR EXISTS (SELECT 1 FROM todo_shares ts WHERE ts.todo_id = t.id AND ts.user_id = :uid))
        GROUP BY t.id
    ");
    $stmt->execute([':uid' => $uid, ':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $todo = format_todo($row);
    if (!empty($todo['parent_id'])) {
        $titles = fetch_parent_titles($uid, [$todo['parent_id']]);
        $todo['parent_title'] = $titles[$todo['parent_id']] ?? null;
    }
    $todo['children'] = fetch_children($uid, (int)$todo['id']);
    return $todo;
}

function fetch_parent_titles(int $uid, array $parentIds): array {
    if (!$parentIds) return [];
    $ids = implode(',', array_map('intval', $parentIds));
    $stmt = db()->prepare(
        "SELECT t.id, t.title FROM todos t WHERE t.id IN ({$ids})
         AND (t.user_id=:uid OR EXISTS (SELECT 1 FROM todo_shares s WHERE s.todo_id=t.id AND s.user_id=:uid))"
    );
    $stmt->execute([':uid' => $uid]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function fetch_todo_raw(int $uid, int $id): ?array {
    $stmt = db()->prepare("
        SELECT *, (user_id = ?) AS is_owner FROM todos WHERE id = ?
        AND (user_id = ? OR EXISTS (SELECT 1 FROM todo_shares ts WHERE ts.todo_id = todos.id AND ts.user_id = ?))
    ");
    $stmt->execute([$uid, $id, $uid, $uid]);
    return $stmt->fetch() ?: null;
}

function sync_tags(int $todo_id, int $uid, ?array $tag_ids, array $add_tag_ids = []): void {
    if ($tag_ids !== null) db()->prepare('DELETE FROM todo_tags WHERE todo_id=?')->execute([$todo_id]);
    $assigned_ids = array_merge($tag_ids ?? [], $add_tag_ids);
    if (!$assigned_ids) return;
    $stmt = db()->prepare('INSERT OR IGNORE INTO todo_tags (todo_id, tag_id) SELECT ?, id FROM tags WHERE id=? AND user_id=?');
    foreach ($assigned_ids as $tid) {
        $stmt->execute([$todo_id, (int)$tid, $uid]);
    }
}

function advance_recurrence(DateTime $from, array $todo): DateTime {
    $next = clone $from;
    $recur_type = $todo['recur_type'];

    if ($recur_type === 'daily') {
        $next->modify('+1 day');
    } elseif ($recur_type === 'monthly') {
        $next->modify('+1 month');
    } elseif ($recur_type === 'custom') {
        $next->modify('+' . max(1, (int)$todo['recur_interval']) . ' days');
    } elseif ($recur_type === 'weekly') {
        $days = json_decode($todo['recur_days'] ?? '[]', true); // [0=Sun..6=Sat]
        if (empty($days)) {
            $next->modify('+7 days');
        } else {
            sort($days);
            $current_dow = (int)$next->format('w');
            $next_dow = null;
            foreach ($days as $d) {
                if ($d > $current_dow) { $next_dow = $d; break; }
            }
            if ($next_dow === null) $next_dow = $days[0];
            $diff = ($next_dow - $current_dow + 7) % 7 ?: 7;
            $next->modify("+{$diff} days");
        }
    }

    return $next;
}

function spawn_recurrence(int $uid, array $todo): ?array {
    $active_at = new DateTime($todo['active_at'] ?? 'now');
    $now = new DateTime('now');
    $guard = 0;

    // Skip missed occurrences: next instance must be in the future (keep original clock time).
    do {
        $active_at = advance_recurrence($active_at, $todo);
        if (++$guard > 1000) return null;
        $next_active = $active_at->format('Y-m-d H:i:s');
        if ($todo['recur_ends_at'] && $next_active > $todo['recur_ends_at']) return null;
    } while ($active_at <= $now);

    $recur_parent = $todo['recur_parent_id'] ?? $todo['id'];
    $priority = clamp_priority($todo['priority'] ?? 4);
    $stmt = db()->prepare('INSERT INTO todos (user_id,title,description,active_at,recur_type,recur_interval,recur_days,recur_ends_at,recur_parent_id,priority) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$uid, $todo['title'], $todo['description'], $next_active, $recur_type, $todo['recur_interval'], $todo['recur_days'], $todo['recur_ends_at'], $recur_parent, $priority]);
    $new_id = (int)db()->lastInsertId();

    // Copy tags
    $stmt2 = db()->prepare('INSERT INTO todo_tags (todo_id, tag_id) SELECT ?, tag_id FROM todo_tags WHERE todo_id=?');
    $stmt2->execute([$new_id, $todo['id']]);

    // Copy shares
    $stmt3 = db()->prepare('INSERT INTO todo_shares (todo_id, user_id) SELECT ?, user_id FROM todo_shares WHERE todo_id=?');
    $stmt3->execute([$new_id, $todo['id']]);

    return fetch_todo($uid, $new_id);
}

// ─── Files ────────────────────────────────────────────────────
function get_files(int $uid): never {
    $todo_id = (int)($_GET['todo_id'] ?? 0);
    if (!can_access_todo($uid, $todo_id)) json_out(['error' => t('error.not_found')], 404);
    $stmt = db()->prepare('SELECT f.*, u.email AS uploader_email FROM files f JOIN users u ON u.id = f.uploaded_by WHERE f.todo_id = ? ORDER BY f.created_at ASC');
    $stmt->execute([$todo_id]);
    json_out($stmt->fetchAll());
}

function upload_file(int $uid): never {
    $todo_id = (int)($_POST['todo_id'] ?? 0);
    if (!can_access_todo($uid, $todo_id)) json_out(['error' => t('error.not_found')], 404);

    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $codes = [1=>'File too large',2=>'File too large',3=>'Partial upload',4=>'No file sent',6=>'No temp dir',7=>'Cannot write',8=>'Extension blocked'];
        $msg = $codes[$_FILES['file']['error'] ?? 4] ?? 'Upload error';
        json_out(['error' => $msg], 422);
    }

    if ($_FILES['file']['size'] > MAX_UPLOAD_BYTES) {
        json_out(['error' => t('error.file_large')], 422);
    }

    $allowed = allowed_upload_mimes();
    $finfo   = new finfo(FILEINFO_MIME_TYPE);
    $mime    = $finfo->file($_FILES['file']['tmp_name']);
    if (!isset($allowed[$mime])) json_out(['error' => t('error.file_type', ['mime' => $mime])], 422);

    $original  = basename($_FILES['file']['name']);
    $ext       = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed[$mime], true)) {
        $ext = $allowed[$mime][0];
    }
    $stored_as = bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
    $dir       = UPLOADS_PATH . '/' . $uid . '/' . $todo_id;

    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) json_out(['error' => t('error.upload_dir')], 500);
    if (!move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/' . $stored_as)) json_out(['error' => t('error.upload_save')], 500);

    $stmt = db()->prepare('INSERT INTO files (todo_id, uploaded_by, filename, stored_as, mime_type, size_bytes) VALUES (?,?,?,?,?,?)');
    $stmt->execute([$todo_id, $uid, $original, $stored_as, $mime, (int)$_FILES['file']['size']]);
    $id = (int)db()->lastInsertId();

    json_out(['id' => $id, 'todo_id' => $todo_id, 'filename' => $original, 'stored_as' => $stored_as,
              'mime_type' => $mime, 'size_bytes' => (int)$_FILES['file']['size'],
              'created_at' => date('Y-m-d H:i:s'), 'uploaded_by' => $uid, 'uploader_email' => '']);
}

function delete_file(int $uid, array $b): never {
    $id   = (int)($b['id'] ?? 0);
    $stmt = db()->prepare('SELECT f.*, t.user_id AS todo_owner FROM files f JOIN todos t ON t.id = f.todo_id WHERE f.id = ?');
    $stmt->execute([$id]);
    $file = $stmt->fetch();
    if (!$file) json_out(['error' => t('error.not_found')], 404);
    if ($file['uploaded_by'] != $uid && $file['todo_owner'] != $uid) json_out(['error' => t('error.forbidden')], 403);

    $path = UPLOADS_PATH . '/' . $file['uploaded_by'] . '/' . $file['todo_id'] . '/' . $file['stored_as'];
    if (file_exists($path)) unlink($path);
    db()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
}
