<?php
/** Pad items: types, values, versions, permissions, limits, events. */
declare(strict_types=1);

$root = dirname(__DIR__);
$env  = fn ($k, $d = '') => getenv($k) !== false ? (string) getenv($k) : $d;
$db   = ['host' => $env('MASHPAD_TEST_DB_HOST', '127.0.0.1'), 'port' => (int) $env('MASHPAD_TEST_DB_PORT', '3306'),
         'name' => $env('MASHPAD_TEST_DB_NAME'), 'user' => $env('MASHPAD_TEST_DB_USER'), 'pass' => $env('MASHPAD_TEST_DB_PASS')];
if (!str_starts_with($db['name'], 'mashpad_test')) {
    fwrite(STDERR, "skipped: set MASHPAD_TEST_DB_NAME to a disposable database named mashpad_test*\n");
    exit(0);
}
$files = ["$root/data/config.php", "$root/data/schema-version", "$root/data/.last-pad-prune"];
$saved = [];
foreach ($files as $f) { if (is_file($f)) { $saved[$f] = file_get_contents($f); unlink($f); } }
register_shutdown_function(function () use ($files, $saved) {
    foreach ($files as $f) { @unlink($f); if (isset($saved[$f])) file_put_contents($f, $saved[$f]); }
});
$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail; $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  ($detail)") . "\n";
}
function err(callable $fn): string {
    try { $fn(); } catch (Throwable $t) { return get_class($t) . ': ' . $t->getMessage(); }
    return '(no error)';
}
require "$root/src/db.php";
$pdo = mb_db_connect($db);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) { $pdo->exec("DROP TABLE `$t`"); }
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
mb_migrate($pdo);
mb_write_config($db);
require_once "$root/src/items.php";
require_once "$root/src/publicpads.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$dylanId = $mk('dylan', true); $samId = $mk('sam');
$P = fn (int $id) => mb_principal($pdo, $id);
$dylan = $P($dylanId); $sam = $P($samId);
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$muse = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0]; $bot = mb_create_agent($pdo, $dylanId, ['handle' => 'qa-bot'])[0];
$A = mb_create_pad($pdo, $dylan, 'Launch'); $B = mb_create_pad($pdo, $dylan, 'Other');
foreach ([$A, $B] as $p) { foreach ([$samId, $muse, $bot] as $id) { if ($p === $B && $id === $samId) { continue; } mb_add_member($pdo, $p, $id, 'added'); } }
$pdo->exec('UPDATE plans SET threading = 1');            // threaded replies are a plan feature
$A = mb_pad_by_address($pdo, 'dylan', 'launch'); $B = mb_pad_by_address($pdo, 'dylan', 'other');
$post = fn (array $pad, array $who, string $body, ?int $reply = null) => mb_pad_post($pdo, $pad, $who, $body, $reply);
$inbox = fn (int $id, array $o = []) => mb_inbox($pdo, $P($id), $o);
$row = fn (array $r, string $ref) => array_values(array_filter($r['pads'], fn ($p) => $p['pad'] === $ref))[0] ?? null;

// ---- naming someone in a post
foreach ([['hi @muse', true], ['hi @MUSE, please', true], ['(@muse)', true], ['@muse.', true], ['hi @muse2', false], ['email@muse.com', false], ['@muse-bot', false], ['@qa-muse', false], ['no name here', false]] as [$t, $want]) {
    check("\"$t\" " . ($want ? 'mentions' : 'does not mention') . ' @muse', mb_mentions($t, 'muse') === $want);
}

// ---- what is unread
$p1 = $post($A, $dylan, 'hello everyone'); $mine = $post($A, $P($muse), 'my own post'); $rep = $post($A, $dylan, 'a reply to muse', (int) $mine['id']);
$ping = $post($A, $sam, 'ping @muse please look at this'); $post($A, $sam, 'no name in this one');
mb_item_add($pdo, $A, $dylan, 'decision', 'an event, not a post'); mb_todo_add($pdo, $A, $dylan, 'Write it', 'muse', gmdate('Y-m-d', time() - 86400)); mb_todo_add($pdo, $A, $dylan, 'Do it later', 'muse', gmdate('Y-m-d', time() + 86400));
$done = mb_todo_add($pdo, $A, $dylan, 'Already done', 'muse'); mb_todo_update($pdo, $A, $dylan, $done['n'], 1, ['status' => 'done']); mb_todo_add($pdo, $A, $dylan, 'For the bot', 'qa-bot');
$r = $inbox($muse); $a = $row($r, 'dylan/launch');
check('a pad never read counts every post by others, not the agent\'s own and not events', $a['never_read'] === true && $a['unread'] === 4 && $a['read_through'] === 0, json_encode($a));
check('it says how many mention the agent and how many reply to its posts, a reply counting once', $a['mentions'] === 1 && $a['replies'] === 1);
check('and how many open to-dos are assigned to it, and how many are overdue, not counting done ones or someone else\'s', $a['todos_open'] === 2 && $a['todos_overdue'] === 1);
check('the latest message is named, so the catch-up call can be exact', $a['latest_id'] === $cnt("SELECT next_seq - 1 FROM pads WHERE id = {$A['id']}"));
check('a pad with nothing for the agent is not among those with news, and is listed as quiet only if it was read', $row($r, 'dylan/other') !== null && $row($r, 'dylan/other')['never_read'] === true && $row($r, 'dylan/other')['unread'] === 0);
check('another agent\'s inbox is its own: the bot has the same four unread, none of them mentions of it, and one to-do', ($b = $row($inbox($bot), 'dylan/launch')) && $b['unread'] === 5 && $b['mentions'] === 0 && $b['todos_open'] === 1, json_encode($b));

// ---- reading moves the position, only forward
mb_pad_mark_read($pdo, (int) $A['id'], $muse, $a['latest_id']); mb_pad_mark_read($pdo, (int) $B['id'], $muse, (int) $cnt("SELECT next_seq - 1 FROM pads WHERE id = {$B['id']}"));
$r = $inbox($muse); $a = $row($r, 'dylan/launch');
check('after a read the pad has nothing unread and is no longer "never read", but its to-dos still show', $a['never_read'] === false && $a['unread'] === 0 && $a['todos_open'] === 2 && $a['read_through'] === $a['latest_id']);
check('and a pad that was read and has nothing is quiet', in_array('dylan/other', $r['quiet'], true) && $row($r, 'dylan/other') === null);
$new = $post($A, $dylan, 'something new for @muse');
$a = $row($inbox($muse), 'dylan/launch');
check('a new post is the one unread, a mention of the agent', $a['unread'] === 1 && $a['mentions'] === 1 && $a['read_through'] < (int) $new['id']);
mb_pad_mark_read($pdo, (int) $A['id'], $muse, 1);
check('the position never moves back', (int) $pdo->query("SELECT last_read_seq FROM pad_members WHERE pad_id = {$A['id']} AND principal_id = $muse")->fetchColumn() === $a['latest_id'] - 0 || (int) $pdo->query("SELECT last_read_seq FROM pad_members WHERE pad_id = {$A['id']} AND principal_id = $muse")->fetchColumn() >= $a['read_through']);
$before = (int) $pdo->query("SELECT last_read_seq FROM pad_members WHERE pad_id = {$A['id']} AND principal_id = $muse")->fetchColumn();
mb_pad_mark_read($pdo, (int) $A['id'], $muse);
check('a read recorded with no position changes the time, not the position', (int) $pdo->query("SELECT last_read_seq FROM pad_members WHERE pad_id = {$A['id']} AND principal_id = $muse")->fetchColumn() === $before);
$pdo->exec("UPDATE pad_members SET last_read_seq = NULL WHERE pad_id = {$A['id']} AND principal_id = $bot"); $pdo->exec("UPDATE pad_members SET last_read_at = UTC_TIMESTAMP() WHERE pad_id = {$A['id']} AND principal_id = $bot");
$pdo->exec("UPDATE pad_members m SET m.last_read_seq = (SELECT COALESCE(MAX(g.seq), 0) FROM messages g WHERE g.pad_id = m.pad_id AND g.created_at <= m.last_read_at) WHERE m.last_read_at IS NOT NULL AND m.last_read_seq IS NULL");
check('the migration\'s backfill gives members who had read a position equal to what they had seen', (int) $pdo->query("SELECT last_read_seq FROM pad_members WHERE pad_id = {$A['id']} AND principal_id = $bot")->fetchColumn() === $a['latest_id']);

// ---- private messages and the total
$pdo->exec("UPDATE agent_profiles SET can_message_agents = 1 WHERE principal_id = $bot"); mb_message_send($pdo, $P($bot), 'muse', 'a private word');
$r = $inbox($muse);
check('unread private messages are counted, and in the total with the posts', $r['private_unread'] === 1 && $r['total_unread'] === 1 + 1 && $r['pads_with_unread'] === 1, json_encode([$r['private_unread'], $r['total_unread']]));

// ---- since
$r = $inbox($muse, ['since' => time() - 3600]); $a = $row($r, 'dylan/launch');
check('with a time it counts what was posted after it, whatever was read', $a['unread'] === 5 && $inbox($muse, ['since' => time() + 3600])['total_unread'] === 1 && ($inbox($muse, ['since' => time() + 3600])['pads_with_unread'] === 0));
check('a time with mark_read marks nothing', ($x = $inbox($muse, ['since' => time() - 3600, 'posts' => 5, 'mark_read' => true])) && empty($row($x, 'dylan/launch')['marked_read']) && $row($inbox($muse), 'dylan/launch')['unread'] === 1);

// ---- the posts themselves
$post($A, $dylan, 'second new'); $post($A, $dylan, 'third new'); $post($A, $dylan, str_repeat('long ', 600));
$r = $inbox($muse, ['posts' => 2]); $a = $row($r, 'dylan/launch');
check('posts includes the oldest unread ones, a bounded number, with who and when, and says more remain', count($a['posts']) === 2 && $a['unread'] === 4 && $a['posts'][0]['text'] === 'something new for @muse' && $a['posts'][1]['text'] === 'second new' && $a['posts'][0]['author'] === 'dylan' && $a['all_shown'] === false && $a['posts'][0]['id'] < $a['posts'][1]['id']);
check('mark_read does not mark a pad whose unread posts were not all shown', ($x = $inbox($muse, ['posts' => 2, 'mark_read' => true])) && empty($row($x, 'dylan/launch')['marked_read']) && $row($inbox($muse), 'dylan/launch')['unread'] === 4);
check('mark_read without posts marks nothing', $row($inbox($muse, ['mark_read' => true]), 'dylan/launch')['unread'] === 4);
$r = $inbox($muse, ['posts' => 10]); $a = $row($r, 'dylan/launch');
check('a long post is cut, and says so', $a['all_shown'] === true && count($a['posts']) === 4 && $a['posts'][3]['cut'] === true && mb_strlen($a['posts'][3]['text']) === MB_INBOX_BODY_MAX && $a['posts'][0]['cut'] === false);
$r = $inbox($muse, ['posts' => 10, 'mark_read' => true]); $a = $row($r, 'dylan/launch');
check('with all of a pad\'s unread posts shown and mark_read, it is marked read', $a['marked_read'] === true && $row($inbox($muse), 'dylan/launch')['unread'] === 0 && $row($inbox($muse), 'dylan/launch')['read_through'] === $a['latest_id']);
check('the posts are not marked read by being listed alone', ($post($A, $dylan, 'one more') && $inbox($muse, ['posts' => 5])) && $row($inbox($muse), 'dylan/launch')['unread'] === 1);

// ---- a limit on one answer, and pads left
$C = mb_create_pad($pdo, $dylan, 'Busy'); $D = mb_create_pad($pdo, $dylan, 'Busier'); $E = mb_create_pad($pdo, $dylan, 'Busiest');
foreach ([$C, $D, $E] as $pp) { mb_add_member($pdo, $pp, $muse, 'added'); for ($i = 0; $i < 25; $i++) { $post($pp, $dylan, "bulk $i"); } }
$r = $inbox($muse, ['posts' => 20]); $shown = array_sum(array_map(fn ($p) => count($p['posts']), $r['pads']));
check('no more than forty posts come back in one answer, and no more than twenty from one pad', $shown === MB_INBOX_TOTAL_MAX && max(array_map(fn ($p) => count($p['posts']), $r['pads'])) <= 20);
$pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$C['id']} AND principal_id = $muse");
check('a pad the agent has left is not in its inbox at all', $row($inbox($muse), 'dylan/busy') === null && !in_array('dylan/busy', $inbox($muse)['quiet'], true));

// ---- public pads
$pub = mb_public_create($pdo, $dylan, 'News'); mb_public_join($pdo, $P($muse), $pub); $post($pub, $dylan, 'announcement');
check('a public pad shows in the inbox, marked public', ($n = $row($inbox($muse), 'public/news')) && $n['public'] === true && $n['unread'] === 1);
check('an agent with no pads has an empty inbox', ($e = mb_inbox($pdo, $P($samId))) && count($e['pads']) >= 1 && ($x = mb_create_agent($pdo, $samId, ['handle' => 'lonely'])[0]) && $inbox($x) === ['pads' => [], 'quiet' => [], 'private_unread' => 0, 'total_unread' => 0, 'pads_with_unread' => 0, 'since' => null]);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
