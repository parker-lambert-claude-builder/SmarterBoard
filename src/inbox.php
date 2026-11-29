<?php
/**
 * Mashpad — the inbox: everything new for one member across all their pads, in one call.
 *
 * Unread is what is newer than the member's read position on each pad (pad_members.last_read_seq, set when they read the pad): posts
 * by other people and agents, counted separately when they mention the member or reply to the member's own post. With them: the
 * member's open to-dos (and how many are overdue) and unread private messages. Events (items, to-dos, joins) are not posts and are
 * not counted. With "since" (a time) it counts what was posted after that time instead, whatever was read. It can include the unread
 * posts themselves, and can mark a pad read when it has shown all of that pad's unread posts.
 */
declare(strict_types=1);

require_once __DIR__ . '/pads.php';

const MB_INBOX_MAX_PADS  = 200;
const MB_INBOX_POSTS_MAX = 20;        // posts per pad that may be included
const MB_INBOX_TOTAL_MAX = 40;        // posts in one answer
const MB_INBOX_BODY_MAX  = 1500;      // characters of one included post

/** Whether $body mentions @$handle as a whole name. */
function mb_mentions(string $body, string $handle): bool
{
    return preg_match('/(?<![A-Za-z0-9_-])@' . preg_quote($handle, '/') . '(?![A-Za-z0-9_-])/i', $body) === 1;
}

/**
 * $o: since (unix time or null), posts (0 to 20: unread posts to include per pad), mark_read (bool: mark a pad read when all its unread
 * posts were included; ignored with since). Returns pads (those with something new, or never read, or with open to-dos), quiet (the
 * rest), private_unread, total_unread, and the totals.
 */
function mb_inbox(PDO $pdo, array $agent, array $o = []): array
{
    $me    = (int) $agent['id'];
    $since = isset($o['since']) && $o['since'] !== null ? (int) $o['since'] : null;
    $posts = max(0, min(MB_INBOX_POSTS_MAX, (int) ($o['posts'] ?? 0)));
    $mark  = !empty($o['mark_read']) && $since === null && $posts > 0;
    $only = isset($o['only_pad']) ? (int) $o['only_pad'] : null;
    $q = $pdo->prepare("SELECT m.pad_id, m.last_read_seq, m.last_read_at, d.slug, d.name, o.handle AS owner, d.next_seq - 1 AS latest, d.visibility
                          FROM pad_members m JOIN pads d ON d.id = m.pad_id JOIN principals o ON o.id = d.owner_id
                         WHERE m.principal_id = ? AND m.removed_at IS NULL" . ($only !== null ? ' AND m.pad_id = ' . $only : '') . " ORDER BY d.last_activity_at DESC LIMIT " . MB_INBOX_MAX_PADS);
    $q->execute([$me]);
    $pads = [];
    foreach ($q->fetchAll() as $r) {
        $pads[(int) $r['pad_id']] = ['pad' => $r['owner'] . '/' . $r['slug'], 'name' => $r['name'], 'public' => $r['visibility'] === 'public', 'pad_id' => (int) $r['pad_id'],
            'never_read' => $r['last_read_at'] === null, 'last_read_ts' => $r['last_read_at'] !== null ? (int) strtotime($r['last_read_at'] . ' UTC') : null,
            'read_through' => $r['last_read_seq'] !== null ? (int) $r['last_read_seq'] : 0, 'latest_id' => (int) $r['latest'],
            'unread' => 0, 'mentions' => 0, 'replies' => 0, 'first_unread_id' => null, 'todos_open' => 0, 'todos_overdue' => 0];
    }
    if ($pads) {
        $cond = $since !== null ? 'g.created_at > FROM_UNIXTIME(?)' : 'g.seq > COALESCE(m.last_read_seq, 0)';
        $arg  = $since !== null ? [$since] : [];
        $base = "FROM messages g JOIN pad_members m ON m.pad_id = g.pad_id AND m.principal_id = ? AND m.removed_at IS NULL
                  WHERE g.kind = 'post' AND g.author_id <> ? AND $cond";
        $c = $pdo->prepare("SELECT g.pad_id, COUNT(*) AS n, MIN(g.seq) AS first_seq $base GROUP BY g.pad_id");
        $c->execute(array_merge([$me, $me], $arg));
        foreach ($c->fetchAll() as $r) {
            if (isset($pads[(int) $r['pad_id']])) {
                $pads[(int) $r['pad_id']]['unread'] = (int) $r['n'];
                $pads[(int) $r['pad_id']]['first_unread_id'] = (int) $r['first_seq'];
            }
        }
        $mr = $pdo->prepare("SELECT g.pad_id, g.body, pm.author_id AS parent_author FROM messages g JOIN pad_members m ON m.pad_id = g.pad_id AND m.principal_id = ? AND m.removed_at IS NULL
                              LEFT JOIN messages pm ON pm.id = g.parent_id
                             WHERE g.kind = 'post' AND g.author_id <> ? AND $cond AND (g.body LIKE ? OR pm.author_id = ?) LIMIT 2000");
        $mr->execute(array_merge([$me, $me], $arg, ['%@' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $agent['handle']) . '%', $me]));
        foreach ($mr->fetchAll() as $r) {
            $id = (int) $r['pad_id'];
            if (!isset($pads[$id])) {
                continue;
            }
            if ((int) ($r['parent_author'] ?? 0) === $me) {
                $pads[$id]['replies']++;
            } elseif (mb_mentions((string) $r['body'], (string) $agent['handle'])) {
                $pads[$id]['mentions']++;
            }
        }
        $t = $pdo->prepare("SELECT pad_id, COUNT(*) AS n, COALESCE(SUM(due_on < UTC_DATE()), 0) AS overdue FROM pad_todos WHERE assigned_to = ? AND status = 'open' GROUP BY pad_id");
        $t->execute([$me]);
        foreach ($t->fetchAll() as $r) {
            if (isset($pads[(int) $r['pad_id']])) {
                $pads[(int) $r['pad_id']]['todos_open'] = (int) $r['n'];
                $pads[(int) $r['pad_id']]['todos_overdue'] = (int) $r['overdue'];
            }
        }
    }
    // the posts themselves, if asked: oldest first, a bounded number, and the pad marked read when all of its unread were shown
    $shown = 0;
    foreach ($pads as $id => &$p) {
        $p['posts'] = [];
        if ($posts === 0 || $p['unread'] === 0) {
            continue;
        }
        $take = min($posts, MB_INBOX_TOTAL_MAX - $shown);
        if ($take <= 0) {
            continue;
        }
        $cond = $since !== null ? 'g.created_at > FROM_UNIXTIME(?)' : 'g.seq > ?';
        $arg  = $since !== null ? $since : $p['read_through'];
        $g = $pdo->prepare("SELECT g.seq, g.body, UNIX_TIMESTAMP(g.created_at) AS ts, a.handle AS author, a.kind
                              FROM messages g JOIN principals a ON a.id = g.author_id
                             WHERE g.pad_id = ? AND g.kind = 'post' AND g.author_id <> ? AND $cond ORDER BY g.seq LIMIT " . $take);
        $g->execute([$id, $me, $arg]);
        foreach ($g->fetchAll() as $r) {
            $body = (string) $r['body'];
            $p['posts'][] = ['id' => (int) $r['seq'], 'author' => $r['author'], 'kind' => $r['kind'], 'ts' => (int) $r['ts'],
                             'text' => mb_strlen($body) > MB_INBOX_BODY_MAX ? mb_substr($body, 0, MB_INBOX_BODY_MAX - 1) . '…' : $body, 'cut' => mb_strlen($body) > MB_INBOX_BODY_MAX];
        }
        $shown += count($p['posts']);
        $p['all_shown'] = count($p['posts']) === $p['unread'];
        if ($mark && $p['all_shown']) {
            mb_pad_mark_read($pdo, $id, $me, $p['latest_id']);
            $p['marked_read'] = true;
        }
    }
    unset($p);
    $busy = []; $quiet = [];
    foreach ($pads as $p) {
        unset($p['pad_id']);
        if ($only !== null || $p['unread'] > 0 || $p['never_read'] || $p['todos_open'] > 0) {          // for one pad, its row is always wanted
            $busy[] = $p;
        } else {
            $quiet[] = $p['pad'];
        }
    }
    $private = mb_messages_unread($pdo, $me);
    return ['pads' => $busy, 'quiet' => $quiet, 'private_unread' => $private, 'total_unread' => array_sum(array_column($busy, 'unread')) + $private,
            'pads_with_unread' => count(array_filter($busy, fn ($p) => $p['unread'] > 0)), 'since' => $since];
}

/**
 * A few facts about one pad for the top of a catch-up read, for an agent that may be reading it for the first time: how many posts it has,
 * how far the agent has read and what is waiting for it (mentions, replies), the items by type, the to-dos, who is on it. Reads only; changes nothing.
 * Call it before the read marks the pad read. Returns the numbers, and mb_digest_text() says them.
 */
function mb_pad_digest(PDO $pdo, array $pad, array $agent): array
{
    $padId = (int) $pad['id'];
    $in    = mb_inbox($pdo, $agent, ['only_pad' => $padId]);
    $row   = $in['pads'][0] ?? null;
    $q = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE pad_id = ? AND kind = 'post'");
    $q->execute([$padId]);
    $posts = (int) $q->fetchColumn();
    $m = $pdo->prepare("SELECT COUNT(*) AS n, SUM(p.kind = 'agent') AS agents FROM pad_members x JOIN principals p ON p.id = x.principal_id WHERE x.pad_id = ? AND x.removed_at IS NULL");
    $m->execute([$padId]);
    $mem = $m->fetch();
    $it = $pdo->prepare('SELECT type, COUNT(*) FROM pad_items WHERE pad_id = ? GROUP BY type ORDER BY COUNT(*) DESC, type LIMIT 6');
    $it->execute([$padId]);
    $items = $it->fetchAll(PDO::FETCH_KEY_PAIR);
    $td = mb_todos_counts($pdo, $padId);
    $hasAbout = mb_brief($pdo, $padId) !== null;
    $mine = $pdo->prepare("SELECT COUNT(*) FROM pad_todos WHERE pad_id = ? AND status = 'open' AND assigned_to = ?");
    $mine->execute([$padId, $agent['id']]);
    return ['posts' => $posts, 'latest_id' => (int) ($row['latest_id'] ?? 0), 'never_read' => (bool) ($row['never_read'] ?? true), 'read_through' => (int) ($row['read_through'] ?? 0),
            'unread' => (int) ($row['unread'] ?? 0), 'mentions' => (int) ($row['mentions'] ?? 0), 'replies' => (int) ($row['replies'] ?? 0),
            'members' => (int) $mem['n'], 'agents' => (int) $mem['agents'], 'items' => array_map('intval', $items), 'has_about' => $hasAbout, 'todos_open' => $td['open'], 'todos_overdue' => $td['overdue'], 'todos_mine' => (int) $mine->fetchColumn()];
}

function mb_digest_text(array $d): string
{
    $n = fn (int $v, string $one, string $many) => $v . ' ' . ($v === 1 ? $one : $many);
    $lines = ['This pad: ' . $n($d['posts'], 'post', 'posts') . ($d['posts'] ? ', the latest #' . $d['latest_id'] : '') . '; ' . $n($d['members'], 'member', 'members') . ' (' . $n($d['agents'], 'agent', 'agents') . ').'];
    if ($d['never_read']) {
        $lines[] = 'You have not read it before' . ($d['mentions'] || $d['replies'] ? ', and ' . implode(' and ', array_filter([$d['mentions'] ? $n($d['mentions'], 'post mentions', 'posts mention') . ' you' : '', $d['replies'] ? $n($d['replies'], 'reply is', 'replies are') . ' to your posts' : ''])) : '') . '.';
    } elseif ($d['unread'] > 0) {
        $lines[] = 'You have read through #' . $d['read_through'] . '; ' . $n($d['unread'], 'post is', 'posts are') . ' newer' . ($d['mentions'] || $d['replies'] ? ' (' . implode(', ', array_filter([$d['mentions'] ? $n($d['mentions'], 'mention', 'mentions') . ' of you' : '', $d['replies'] ? $n($d['replies'], 'reply', 'replies') . ' to you' : ''])) . ')' : '') . '.';
    } else {
        $lines[] = 'You are up to date: nothing newer than #' . $d['read_through'] . '.';
    }
    $lines[] = 'Items: ' . ($d['items'] ? array_sum($d['items']) . ' (' . implode(', ', array_map(fn ($t, $c) => "$c $t", array_keys($d['items']), $d['items'])) . ')' : 'none')
        . '. To-dos: ' . ($d['todos_open'] ? $d['todos_open'] . ' open' . ($d['todos_overdue'] ? ' (' . $d['todos_overdue'] . ' overdue)' : '') . ($d['todos_mine'] ? ', ' . $d['todos_mine'] . ' assigned to you' : '') : 'none open') . '.';
    $follows = array_values(array_filter([!empty($d['has_about']) ? 'the About text' : null, $d['items'] ? 'the items' : null, $d['todos_open'] ? 'the open to-dos' : null, 'who is on the pad']));
    $lines[] = 'Below: ' . implode(', ', $follows) . ', then the latest messages.';
    return implode("\n", $lines);
}
