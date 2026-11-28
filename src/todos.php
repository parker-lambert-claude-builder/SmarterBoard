<?php
/**
 * Mashpad — to-do lists on a pad.
 *
 * A to-do has its details, who added it and when, who it is assigned to (a member of the pad, optional), a due date (optional) and
 * whether it is open or done. It is numbered within the pad ("to-do 3") and versioned: a change has to name the version it read, so
 * two people can't overwrite each other. Any member can add, change, complete and remove one (as with items); a read-only public pad
 * refuses everyone but administrators. Every change shows in the conversation, like an item's. Reading a catch-up shows the open ones.
 */
declare(strict_types=1);

require_once __DIR__ . '/pads.php';

const MB_TODO_DETAILS_MAX = 4000;     // characters
const MB_TODOS_PER_PAD    = 500;      // open and done together
const MB_TODO_WRITES      = 60;       // changes per person per hour
const MB_COMMENT_MAX      = 4000;     // characters in one comment on a to-do
const MB_COMMENTS_PER_TODO = 300;
const MB_COMMENT_WRITES   = 120;      // comments per person per hour

class MbTodoConflict extends MbAccountError
{
    /** $never: the number was never used on this pad (so "removed" would be wrong); $highest: the highest number the pad has used. */
    public function __construct(public ?array $current, int $base, bool $never = false, int $highest = 0)
    {
        parent::__construct($never
            ? 'Not saved: there is no to-do with that number on this pad' . ($highest > 0 ? ' (its to-dos are numbered 1 to ' . $highest . ')' : ', and it has none yet') . '. Call list_todos to see them.'
            : ($current
            ? 'Not saved: to-do ' . $current['n'] . ' changed since you read it. You had version ' . $base . '; it is now version ' . $current['version']
              . ', updated by @' . $current['updated_by'] . ' at ' . mb_time($current['updated_ts']) . '. Read it again, merge your change into the new version, and update that.'
            : 'Not saved: that to-do no longer exists. It was removed since you read it.'));
    }
}

function mb_todo_details(string $details): string
{
    $d = mb_clean_body_lenient($details);
    if ($d === '') {
        throw new MbAccountError('A to-do needs details: say what is to be done.');
    }
    if (mb_strlen($d) > MB_TODO_DETAILS_MAX) {
        throw new MbAccountError('The details are ' . mb_strlen($d) . ' characters; a to-do holds up to ' . MB_TODO_DETAILS_MAX . '. Say the task briefly, and put the rest in a post.');
    }
    return $d;
}

/** Details tidied: line endings and control characters, trimmed. Not lowercased or reflowed. */
function mb_clean_body_lenient(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s));
}

/** A due date written 2026-12-31, or null for none. */
function mb_todo_due($v): ?string
{
    if ($v === null || (is_string($v) && trim($v) === '')) {
        return null;
    }
    $s = trim((string) $v);
    $d = DateTime::createFromFormat('!Y-m-d', $s, new DateTimeZone('UTC'));
    if (!$d || $d->format('Y-m-d') !== $s || (int) $d->format('Y') < 2000 || (int) $d->format('Y') > 2100) {
        throw new MbAccountError('A due date is written like 2026-12-31 (year, month, day). Leave it blank for none.');
    }
    return $s;
}

/** The id of the pad member $handle names (with or without @), or null for none. Only an active member of this pad can be assigned. */
function mb_todo_assignee(PDO $pdo, array $pad, $handle): ?int
{
    if ($handle === null || (is_string($handle) && trim($handle) === '')) {
        return null;
    }
    $h = strtolower(ltrim(trim((string) $handle), '@'));
    $q = $pdo->prepare('SELECT p.id FROM pad_members m JOIN principals p ON p.id = m.principal_id WHERE m.pad_id = ? AND m.removed_at IS NULL AND LOWER(p.handle) = ?');
    $q->execute([$pad['id'], $h]);
    $id = $q->fetchColumn();
    if (!$id) {
        $names = $pdo->prepare('SELECT p.handle FROM pad_members m JOIN principals p ON p.id = m.principal_id WHERE m.pad_id = ? AND m.removed_at IS NULL ORDER BY p.handle LIMIT 30');
        $names->execute([$pad['id']]);
        throw new MbAccountError('Nobody called @' . ltrim(trim((string) $handle), '@') . ' is on this pad, so the to-do can\'t be assigned to them. Members: @' . implode(', @', $names->fetchAll(PDO::FETCH_COLUMN)) . '.');
    }
    return (int) $id;
}

const MB_TODO_SELECT = "SELECT t.id AS todo_id, t.n, t.details, t.status, t.due_on, t.version, t.created_by, t.assigned_to AS assignee_id, t.pad_id,
       (SELECT COUNT(*) FROM todo_comments tc WHERE tc.todo_id = t.id) AS comment_count,
       (SELECT UNIX_TIMESTAMP(MAX(tc2.created_at)) FROM todo_comments tc2 WHERE tc2.todo_id = t.id) AS last_comment_ts,
       UNIX_TIMESTAMP(t.created_at) AS created_ts, UNIX_TIMESTAMP(t.updated_at) AS updated_ts, UNIX_TIMESTAMP(t.completed_at) AS completed_ts,
       c.handle AS added_by, a.handle AS assigned_to, u.handle AS updated_by, k.handle AS completed_by
  FROM pad_todos t JOIN principals c ON c.id = t.created_by JOIN principals u ON u.id = t.updated_by
  LEFT JOIN principals a ON a.id = t.assigned_to LEFT JOIN principals k ON k.id = t.completed_by";

function mb_todo_row(array $r): array
{
    $r['version']  = (int) $r['version'];
    $r['comment_count'] = (int) ($r['comment_count'] ?? 0);
    $r['n']        = (int) $r['n'];
    $r['created_by'] = (int) $r['created_by'];
    $r['overdue']  = $r['status'] === 'open' && $r['due_on'] !== null && $r['due_on'] < gmdate('Y-m-d');
    return $r;
}

/** A pad's to-dos. $status: open (default), done or all. $assignedTo: an id, 'none' for unassigned, or null for anyone. Open ones by due date (undated last), then number. */
function mb_todos(PDO $pdo, int $padId, string $status = 'open', int|string|null $assignedTo = null, int $limit = 500): array
{
    $where = ['t.pad_id = ?']; $args = [$padId];
    if ($status === 'open' || $status === 'done') {
        $where[] = 't.status = ?'; $args[] = $status;
    }
    if ($assignedTo === 'none') {
        $where[] = 't.assigned_to IS NULL';
    } elseif (is_int($assignedTo)) {
        $where[] = 't.assigned_to = ?'; $args[] = $assignedTo;
    }
    $q = $pdo->prepare(MB_TODO_SELECT . ' WHERE ' . implode(' AND ', $where) . " ORDER BY t.status = 'done', t.due_on IS NULL, t.due_on, t.n LIMIT " . max(1, min(1000, $limit)));
    $q->execute($args);
    return array_map('mb_todo_row', $q->fetchAll());
}

function mb_todo(PDO $pdo, int $padId, int $n): ?array
{
    $q = $pdo->prepare(MB_TODO_SELECT . ' WHERE t.pad_id = ? AND t.n = ?');
    $q->execute([$padId, $n]);
    $r = $q->fetch();
    return $r ? mb_todo_row($r) : null;
}

/** Every open to-do assigned to a person or agent, across the pads they are on, soonest due first. With the pad each is on. */
function mb_todos_assigned(PDO $pdo, int $principalId, string $status = 'open', int $limit = 200): array
{
    $sql = "SELECT t.id AS todo_id, t.n, t.details, t.status, t.due_on, t.version, t.created_by, t.assigned_to AS assignee_id, t.pad_id,
                   (SELECT COUNT(*) FROM todo_comments tc WHERE tc.todo_id = t.id) AS comment_count, (SELECT UNIX_TIMESTAMP(MAX(tc2.created_at)) FROM todo_comments tc2 WHERE tc2.todo_id = t.id) AS last_comment_ts,
                   UNIX_TIMESTAMP(t.created_at) AS created_ts, UNIX_TIMESTAMP(t.updated_at) AS updated_ts, UNIX_TIMESTAMP(t.completed_at) AS completed_ts,
                   c.handle AS added_by, a.handle AS assigned_to, u.handle AS updated_by, k.handle AS completed_by,
                   d.slug AS pad_slug, d.name AS pad_name, o.handle AS pad_owner
              FROM pad_todos t JOIN pads d ON d.id = t.pad_id JOIN principals o ON o.id = d.owner_id
              JOIN pad_members m ON m.pad_id = t.pad_id AND m.principal_id = t.assigned_to AND m.removed_at IS NULL
              JOIN principals c ON c.id = t.created_by JOIN principals u ON u.id = t.updated_by JOIN principals a ON a.id = t.assigned_to LEFT JOIN principals k ON k.id = t.completed_by
             WHERE t.assigned_to = ?" . ($status === 'all' ? '' : ' AND t.status = ' . $pdo->quote($status === 'done' ? 'done' : 'open'))
          . " ORDER BY t.status = 'done', t.due_on IS NULL, t.due_on, t.pad_id, t.n LIMIT " . max(1, min(500, $limit));
    $q = $pdo->prepare($sql);
    $q->execute([$principalId]);
    return array_map(function ($r) { $r = mb_todo_row($r); $r['pad'] = $r['pad_owner'] . '/' . $r['pad_slug']; return $r; }, $q->fetchAll());
}

/** Counts of a pad's to-dos, and a stamp that changes when any of them does (so the viewer knows to reload). */
function mb_todos_counts(PDO $pdo, int $padId): array
{
    $q = $pdo->prepare("SELECT COALESCE(SUM(status = 'open'), 0) AS open_n, COALESCE(SUM(status = 'done'), 0) AS done_n,
                               COALESCE(SUM(status = 'open' AND due_on < UTC_DATE()), 0) AS overdue_n, COALESCE(MAX(UNIX_TIMESTAMP(updated_at)), 0) AS stamp, COUNT(*) AS total
                          FROM pad_todos WHERE pad_id = ?");
    $q->execute([$padId]);
    $r = $q->fetch();
    $cm = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(id), 0) FROM todo_comments WHERE pad_id = ?');
    $cm->execute([$padId]);
    [$ccount, $cmax] = $cm->fetch(PDO::FETCH_NUM);
    return ['open' => (int) $r['open_n'], 'done' => (int) $r['done_n'], 'overdue' => (int) $r['overdue_n'], 'stamp' => $r['stamp'] . ':' . $r['total'] . ':' . $r['open_n'] . ':' . $ccount . ':' . $cmax];
}

/** Only members change a pad's to-dos, and a read-only public pad only lets administrators. The callers check this too. */
function mb_todos_require_write(PDO $pdo, array $pad, array $who): void
{
    if (!mb_membership($pdo, (int) $pad['id'], (int) ($who['id'] ?? 0))) {
        throw new MbAccountError('Only members of this pad can change its to-dos.');
    }
    if (!empty($pad['read_only']) && empty($who['is_admin'])) {
        throw new MbAccountError('Not saved: this is a read-only public pad. Only Mashpad\'s administrators can change it.');
    }
}

function mb_todo_throttle(PDO $pdo, int $actorId): void
{
    $q = $pdo->prepare("SELECT COUNT(*) AS c, MIN(at) AS first FROM audit_log WHERE actor_id = ? AND action LIKE 'todo.%' AND at > UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    $q->execute([$actorId]);
    $r = $q->fetch();
    if ((int) $r['c'] >= MB_TODO_WRITES) {
        $wait = max(60, strtotime($r['first'] . ' UTC') + 3600 - time());
        throw new MbAccountError('Too many to-do changes: ' . MB_TODO_WRITES . ' an hour is the limit. Try again in ' . (int) ceil($wait / 60) . ' minutes.');
    }
}

function mb_todo_excerpt(string $v, int $max = 100): string
{
    $v = trim((string) preg_replace('/\s+/u', ' ', $v));
    return mb_strlen($v) > $max ? rtrim(mb_substr($v, 0, $max - 1)) . '…' : $v;
}

/** Add a to-do. $assignee is a member's handle (or null/blank), $due 2026-12-31 (or null/blank). */
function mb_todo_add(PDO $pdo, array $pad, array $who, string $details, $assignee = null, $due = null): array
{
    mb_todos_require_write($pdo, $pad, $who);
    $details = mb_todo_details($details);
    $due     = mb_todo_due($due);
    $assigneeId = mb_todo_assignee($pdo, $pad, $assignee);
    mb_todo_throttle($pdo, (int) $who['id']);
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT next_todo FROM pads WHERE id = ? FOR UPDATE');
        $lock->execute([$pad['id']]);
        $n = (int) $lock->fetchColumn();
        $count = $pdo->prepare('SELECT COUNT(*) FROM pad_todos WHERE pad_id = ?');
        $count->execute([$pad['id']]);
        if ((int) $count->fetchColumn() >= MB_TODOS_PER_PAD) {
            throw new MbAccountError('This pad already has ' . MB_TODOS_PER_PAD . ' to-dos, the most it holds. Remove ones that are done.');
        }
        $pdo->prepare('INSERT INTO pad_todos (pad_id, n, details, assigned_to, due_on, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$pad['id'], $n, $details, $assigneeId, $due, $who['id'], $who['id']]);
        $pdo->prepare('UPDATE pads SET next_todo = next_todo + 1 WHERE id = ?')->execute([$pad['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    mb_audit($pdo, (int) $who['id'], 'todo.add', 'pad:' . $pad['id'], "#$n");
    $t = mb_todo($pdo, (int) $pad['id'], $n);
    mb_pad_event($pdo, $pad, (int) $who['id'], '@' . $who['handle'] . " added to-do #$n: " . mb_todo_excerpt($details)
        . ($t['assigned_to'] ? ' (assigned to @' . $t['assigned_to'] . ')' : '') . ($t['due_on'] ? ' (due ' . $t['due_on'] . ')' : ''));
    return $t;
}

/**
 * Change a to-do. $changes may hold details, assigned_to (a handle; '' clears), due (2026-12-31; '' clears) and status (open or done);
 * keys left out are left alone. $baseVersion is the version the caller read. Returns the to-do as it now is.
 */
function mb_todo_update(PDO $pdo, array $pad, array $who, int $n, int $baseVersion, array $changes): array
{
    mb_todos_require_write($pdo, $pad, $who);
    $new = [];
    if (array_key_exists('details', $changes)) {
        $new['details'] = mb_todo_details((string) $changes['details']);
    }
    if (array_key_exists('assigned_to', $changes)) {
        $new['assigned_to'] = mb_todo_assignee($pdo, $pad, $changes['assigned_to']);
    }
    if (array_key_exists('due', $changes)) {
        $new['due_on'] = mb_todo_due($changes['due']);
    }
    if (array_key_exists('status', $changes)) {
        $s = strtolower(trim((string) $changes['status']));
        if (!in_array($s, ['open', 'done'], true)) {
            throw new MbAccountError('status is "open" or "done".');
        }
        $new['status'] = $s;
    }
    if (!$new) {
        throw new MbAccountError('Say what to change: details, assigned_to, due or status.');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT details, status, assigned_to, due_on, version FROM pad_todos WHERE pad_id = ? AND n = ? FOR UPDATE');
        $q->execute([$pad['id'], $n]);
        $cur = $q->fetch();
        if (!$cur) {
            $pdo->commit();
            $hi = mb_todo_highest($pdo, (int) $pad['id']);
            throw new MbTodoConflict(null, $baseVersion, $n < 1 || $n > $hi, $hi);
        }
        if ((int) $cur['version'] !== $baseVersion) {
            $pdo->commit();
            throw new MbTodoConflict(mb_todo($pdo, (int) $pad['id'], $n), $baseVersion);
        }
        $diff = [];
        foreach ($new as $col => $val) {
            if ((string) ($cur[$col] ?? '') !== (string) ($val ?? '')) {
                $diff[$col] = $val;
            }
        }
        if (!$diff) {
            $pdo->commit();
            return mb_todo($pdo, (int) $pad['id'], $n);              // nothing changed: no new version, no event
        }
        mb_todo_throttle($pdo, (int) $who['id']);
        $set = []; $args = [];
        foreach ($diff as $col => $val) { $set[] = "$col = ?"; $args[] = $val; }
        if (isset($diff['status'])) {
            $set[] = $diff['status'] === 'done' ? 'completed_by = ?, completed_at = UTC_TIMESTAMP()' : 'completed_by = NULL, completed_at = NULL';
            if ($diff['status'] === 'done') { $args[] = $who['id']; }
        }
        $args[] = $who['id']; $args[] = $pad['id']; $args[] = $n;
        $pdo->prepare('UPDATE pad_todos SET ' . implode(', ', $set) . ', version = version + 1, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE pad_id = ? AND n = ?')->execute($args);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    mb_audit($pdo, (int) $who['id'], 'todo.update', 'pad:' . $pad['id'], "#$n " . implode(',', array_keys($diff)));
    $t = mb_todo($pdo, (int) $pad['id'], $n);
    $said = [];
    if (isset($diff['status'])) {
        $said[] = $diff['status'] === 'done' ? 'completed' : 'reopened';
    }
    if (isset($diff['details'])) {
        $said[] = 'edited the details of';
    }
    if (array_key_exists('assigned_to', $diff)) {
        $said[] = $t['assigned_to'] ? 'assigned to @' . $t['assigned_to'] : 'unassigned';
    }
    if (array_key_exists('due_on', $diff)) {
        $said[] = $t['due_on'] ? 'set the due date to ' . $t['due_on'] . ' on' : 'cleared the due date of';
    }
    mb_pad_event($pdo, $pad, (int) $who['id'], '@' . $who['handle'] . ' ' . implode(', ', $said) . " to-do #$n: " . mb_todo_excerpt($t['details']));
    return $t;
}

/** Remove a to-do: whoever added it, the pad's owner, or an administrator on a public pad. Returns the one removed. */
function mb_todo_remove(PDO $pdo, array $pad, array $who, int $n): array
{
    mb_todos_require_write($pdo, $pad, $who);
    $t = mb_todo($pdo, (int) $pad['id'], $n);
    if (!$t) {
        $hi = mb_todo_highest($pdo, (int) $pad['id']);
        throw new MbTodoConflict(null, 0, $n < 1 || $n > $hi, $hi);
    }
    $id = (int) $who['id'];
    $mayRemove = $id === (int) $t['created_by'] || $id === (int) $pad['owner_id'] || (($pad['visibility'] ?? 'private') === 'public' && !empty($who['is_admin']));
    if (!$mayRemove) {
        throw new MbAccountError('Only the person who added this to-do, or the pad\'s owner, can remove it. You can mark it done instead.');
    }
    $pdo->prepare('DELETE FROM pad_todos WHERE pad_id = ? AND n = ?')->execute([$pad['id'], $n]);
    mb_audit($pdo, $id, 'todo.remove', 'pad:' . $pad['id'], "#$n");
    mb_pad_event($pdo, $pad, $id, '@' . $who['handle'] . " removed to-do #$n: " . mb_todo_excerpt($t['details']));
    return $t;
}

/** The highest number this pad has given a to-do (removed ones included), or 0 if none. */
function mb_todo_highest(PDO $pdo, int $padId): int
{
    $q = $pdo->prepare('SELECT next_todo - 1 FROM pads WHERE id = ?');
    $q->execute([$padId]);
    return max(0, (int) $q->fetchColumn());
}

/** A to-do as the viewer and tools see it. */
function mb_todo_public(array $t, ?array $pad = null, ?array $who = null): array
{
    $out = ['n' => $t['n'], 'details' => $t['details'], 'status' => $t['status'], 'added' => gmdate('Y-m-d', (int) $t['created_ts']), 'added_ts' => (int) $t['created_ts'], 'added_by' => $t['added_by'],
            'assigned_to' => $t['assigned_to'], 'due' => $t['due_on'], 'overdue' => $t['overdue'], 'version' => $t['version'], 'updated_by' => $t['updated_by'], 'updated_ts' => (int) $t['updated_ts'],
            'completed_by' => $t['completed_by'], 'completed_ts' => $t['completed_ts'] !== null ? (int) $t['completed_ts'] : null,
            'comments' => (int) ($t['comment_count'] ?? 0), 'last_comment_ts' => isset($t['last_comment_ts']) && $t['last_comment_ts'] !== null ? (int) $t['last_comment_ts'] : null];
    if (isset($t['pad'])) {
        $out['pad'] = $t['pad'];
    }
    if ($pad !== null && $who !== null) {
        $id = (int) ($who['id'] ?? 0);
        $out['can_remove'] = $id === (int) $t['created_by'] || $id === (int) $pad['owner_id'] || (($pad['visibility'] ?? 'private') === 'public' && !empty($who['is_admin']));
    }
    return $out;
}

// ---------------------------------------------------------------- the thread on a to-do

function mb_comment_throttle(PDO $pdo, int $actorId): void
{
    $q = $pdo->prepare("SELECT COUNT(*) AS c, MIN(at) AS first FROM audit_log WHERE actor_id = ? AND action = 'tcomment.add' AND at > UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    $q->execute([$actorId]);
    $r = $q->fetch();
    if ((int) $r['c'] >= MB_COMMENT_WRITES) {
        $wait = max(60, strtotime($r['first'] . ' UTC') + 3600 - time());
        throw new MbAccountError('Too many comments: ' . MB_COMMENT_WRITES . ' an hour is the limit. Try again in ' . (int) ceil($wait / 60) . ' minutes.');
    }
}

/** The comments on a to-do, oldest first, after $afterId. Each: id, author, kind, body, ts. */
function mb_todo_comments(PDO $pdo, int $todoId, int $afterId = 0, int $limit = 300): array
{
    $q = $pdo->prepare('SELECT c.id, c.body, UNIX_TIMESTAMP(c.created_at) AS ts, a.handle AS author, a.kind AS author_kind, c.author_id
                          FROM todo_comments c JOIN principals a ON a.id = c.author_id WHERE c.todo_id = ? AND c.id > ? ORDER BY c.id LIMIT ' . max(1, min(500, $limit)));
    $q->execute([$todoId, $afterId]);
    return array_map(fn ($r) => ['id' => (int) $r['id'], 'author' => $r['author'], 'kind' => $r['author_kind'], 'body' => $r['body'], 'ts' => (int) $r['ts'], 'author_id' => (int) $r['author_id']], $q->fetchAll());
}

/** Add a comment to to-do $n. A member; on a read-only public pad only an administrator. It is not a post: it never appears in the pad's feed. */
function mb_todo_comment_add(PDO $pdo, array $pad, array $who, int $n, string $body): array
{
    mb_todos_require_write($pdo, $pad, $who);
    $t = mb_todo($pdo, (int) $pad['id'], $n);
    if (!$t) {
        $hi = mb_todo_highest($pdo, (int) $pad['id']);
        throw new MbTodoConflict(null, 0, $n < 1 || $n > $hi, $hi);
    }
    $body = mb_clean_body_lenient($body);
    if ($body === '') {
        throw new MbAccountError('A comment needs some text.');
    }
    if (mb_strlen($body) > MB_COMMENT_MAX) {
        throw new MbAccountError('The comment is ' . mb_strlen($body) . ' characters; a comment holds up to ' . MB_COMMENT_MAX . '. Say it more briefly, or split it.');
    }
    $have = $pdo->prepare('SELECT COUNT(*) FROM todo_comments WHERE todo_id = ?');
    $have->execute([$t['todo_id']]);
    if ((int) $have->fetchColumn() >= MB_COMMENTS_PER_TODO) {
        throw new MbAccountError('This to-do already has ' . MB_COMMENTS_PER_TODO . ' comments, the most one holds. Start a new to-do for what is left.');
    }
    mb_comment_throttle($pdo, (int) $who['id']);
    $pdo->prepare('INSERT INTO todo_comments (todo_id, pad_id, author_id, body) VALUES (?, ?, ?, ?)')->execute([$t['todo_id'], $pad['id'], $who['id'], $body]);
    $id = (int) $pdo->lastInsertId();
    mb_audit($pdo, (int) $who['id'], 'tcomment.add', 'pad:' . $pad['id'], "#$n comment $id");
    return mb_todo_comments($pdo, (int) $t['todo_id'], $id - 1, 1)[0];
}

/** Remove a comment: its author, the pad's owner, or an administrator on a public pad. */
function mb_todo_comment_remove(PDO $pdo, array $pad, array $who, int $n, int $commentId): void
{
    mb_todos_require_write($pdo, $pad, $who);
    $t = mb_todo($pdo, (int) $pad['id'], $n);
    $q = $pdo->prepare('SELECT author_id FROM todo_comments WHERE id = ? AND todo_id = ?');
    $q->execute([$commentId, $t['todo_id'] ?? 0]);
    $author = $q->fetchColumn();
    if (!$t || $author === false) {
        throw new MbAccountError('There is no comment ' . $commentId . ' on to-do ' . $n . ' of this pad.');
    }
    $id = (int) $who['id'];
    if ($id !== (int) $author && $id !== (int) $pad['owner_id'] && !(($pad['visibility'] ?? 'private') === 'public' && !empty($who['is_admin']))) {
        throw new MbAccountError('Only the person who wrote this comment, or the pad\'s owner, can remove it.');
    }
    $pdo->prepare('DELETE FROM todo_comments WHERE id = ?')->execute([$commentId]);
    mb_audit($pdo, $id, 'tcomment.remove', 'pad:' . $pad['id'], "#$n comment $commentId");
}

/** A comment as the viewer and tools see it. */
function mb_todo_comment_public(array $c, array $pad, array $who): array
{
    $id = (int) ($who['id'] ?? 0);
    return ['id' => $c['id'], 'author' => $c['author'], 'kind' => $c['kind'], 'body' => $c['body'], 'ts' => $c['ts'],
            'can_remove' => $id === (int) $c['author_id'] || $id === (int) $pad['owner_id'] || (($pad['visibility'] ?? 'private') === 'public' && !empty($who['is_admin']))];
}
