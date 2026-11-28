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
require_once "$root/src/invites.php";
require_once "$root/src/publicpads.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$dylanId = $mk('dylan', true); $samId = $mk('sam'); $leeId = $mk('lee');
$P = fn (int $id) => mb_principal($pdo, $id);
$dylan = $P($dylanId); $sam = $P($samId); $lee = $P($leeId);
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$muse = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0];
$pad = mb_create_pad($pdo, $dylan, 'Launch'); $other = mb_create_pad($pdo, $dylan, 'Elsewhere');
foreach ([$samId, $muse] as $id) { mb_add_member($pdo, $pad, $id, 'added'); } mb_add_member($pdo, $other, $muse, 'added');
$pad = mb_pad_by_address($pdo, 'dylan', 'launch'); $other = mb_pad_by_address($pdo, 'dylan', 'elsewhere');
$t1 = mb_todo_add($pdo, $pad, $dylan, 'Write the launch post', 'muse'); $t2 = mb_todo_add($pdo, $pad, $dylan, 'Review pricing');
$feed = fn (array $p) => $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$p['id']}");

// ---- commenting
$before = $feed($pad);
$c1 = mb_todo_comment_add($pdo, $pad, $P($muse), 1, "I started this.\n\nDraft is in the shared folder.");
check('a member comments on a to-do, and the comment has its author, kind, text and time', $c1['author'] === 'muse' && $c1['kind'] === 'agent' && $c1['body'] === "I started this.\n\nDraft is in the shared folder." && $c1['ts'] >= time() - 5 && $c1['id'] > 0);
$c2 = mb_todo_comment_add($pdo, $pad, $sam, 1, 'Looks good, add the pricing table.');
check('a comment is not a post: nothing is added to the pad\'s conversation, not even an event', $feed($pad) === $before);
check('the thread is in order, and can be read from a point', array_column(mb_todo_comments($pdo, (int) $t1['todo_id']), 'author') === ['muse', 'sam'] && array_column(mb_todo_comments($pdo, (int) $t1['todo_id'], $c1['id']), 'id') === [$c2['id']] && mb_todo_comments($pdo, (int) $t2['todo_id']) === []);
check('the list says how many comments each to-do has, and when the last was', ($r = mb_todo($pdo, (int) $pad['id'], 1)) && $r['comment_count'] === 2 && (int) $r['last_comment_ts'] >= time() - 5 && mb_todo($pdo, (int) $pad['id'], 2)['comment_count'] === 0 && mb_todo_public($r)['comments'] === 2 && mb_todo_public(mb_todo($pdo, (int) $pad['id'], 2))['last_comment_ts'] === null);
check('commenting changes the stamp, so a viewer knows to reload, without changing the to-do', ($s0 = mb_todos_counts($pdo, (int) $pad['id'])['stamp']) && mb_todo_comment_add($pdo, $pad, $dylan, 2, 'Is this still needed?') && mb_todos_counts($pdo, (int) $pad['id'])['stamp'] !== $s0 && mb_todo($pdo, (int) $pad['id'], 2)['version'] === 1);
check('it is recorded in the audit log', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'tcomment.add'") === 3);
check('a comment needs text, and is bounded', str_contains(err(fn () => mb_todo_comment_add($pdo, $pad, $sam, 1, "  \n ")), 'needs some text') && str_contains(err(fn () => mb_todo_comment_add($pdo, $pad, $sam, 1, str_repeat('x', 4001))), 'holds up to 4000') && mb_todo_comment_add($pdo, $pad, $sam, 1, str_repeat('é', 4000))['body'] !== '');
check('only members can comment', str_contains($e = err(fn () => mb_todo_comment_add($pdo, $pad, $lee, 1, 'hi')), 'Only members of this pad'), $e);
$gone = mb_create_agent($pdo, $dylanId, ['handle' => 'gone'])[0]; mb_add_member($pdo, $pad, $gone, 'added'); $pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$pad['id']} AND principal_id = $gone");
check('and not someone who has been removed', str_contains($e = err(fn () => mb_todo_comment_add($pdo, $pad, $P($gone), 1, 'hi')), 'Only members'), $e);
check('a number that does not exist says so in the same words as for a change', str_contains(err(fn () => mb_todo_comment_add($pdo, $pad, $sam, 99, 'hi')), 'there is no to-do with that number on this pad') && str_contains(err(fn () => mb_todo_comment_add($pdo, $pad, $sam, 0, 'hi')), 'there is no to-do with that number'));
check('a comment can\'t be put on another pad\'s to-do by naming its number', ($o1 = mb_todo_add($pdo, $other, $dylan, 'On another pad')) && str_contains(err(fn () => mb_todo_comment_add($pdo, $other, $sam, 1, 'sneaky')), 'Only members') && mb_todo_comments($pdo, (int) $o1['todo_id']) === [] && count(mb_todo_comments($pdo, (int) $t1['todo_id'])) === 3);

// ---- removing a comment
check('its author can remove it, and the count goes down', mb_todo_comment_remove($pdo, $pad, $P($muse), 1, $c1['id']) === null && count(mb_todo_comments($pdo, (int) $t1['todo_id'])) === 2 && mb_todo($pdo, (int) $pad['id'], 1)['comment_count'] === 2);
check('the pad\'s owner can remove anyone\'s', mb_todo_comment_remove($pdo, $pad, $dylan, 1, $c2['id']) === null);
$c3 = mb_todo_comments($pdo, (int) $t1['todo_id'])[0];
check('another member can\'t, and is told who can', str_contains($e = err(fn () => mb_todo_comment_remove($pdo, $pad, $P($muse), 1, $c3['id'])), 'Only the person who wrote this comment, or the pad\'s owner, can remove it.') && mb_todo_comments($pdo, (int) $t1['todo_id']) !== [], $e);
check('a comment that is not on that to-do can\'t be removed through it', str_contains(err(fn () => mb_todo_comment_remove($pdo, $pad, $dylan, 2, $c3['id'])), 'There is no comment') && str_contains(err(fn () => mb_todo_comment_remove($pdo, $pad, $dylan, 1, 99999)), 'There is no comment'));

// ---- the public form of a comment
$pc = mb_todo_comment_public($c3, $pad, $sam); $pd = mb_todo_comment_public($c3, $pad, $dylan); $pm = mb_todo_comment_public($c3, $pad, $P($muse));
check('a comment says whether the viewer may remove it: its author and the owner, not others', $pc['can_remove'] === ($c3['author'] === 'sam') && $pd['can_remove'] === true && ($c3['author'] === 'muse' ? $pm['can_remove'] === true : $pm['can_remove'] === false) && array_keys($pc) === ['id', 'author', 'kind', 'body', 'ts', 'can_remove']);

// ---- limits
$pdo->exec("DELETE FROM audit_log WHERE action = 'tcomment.add'");
for ($i = 0; $i < MB_COMMENT_WRITES; $i++) { mb_todo_comment_add($pdo, $pad, $sam, 2, "bulk $i"); }
check('a person can comment a hundred and twenty times an hour, and then is told when to try again; others are not held back', str_contains($e = err(fn () => mb_todo_comment_add($pdo, $pad, $sam, 2, 'one too many')), 'Too many comments: 120 an hour') && preg_match('/Try again in \d+ minutes/', $e) === 1 && mb_todo_comment_add($pdo, $pad, $dylan, 2, 'fine')['id'] > 0, $e);
check('comments and to-do changes are limited separately: a person who has used up their comments can still change a to-do', mb_todo_update($pdo, $pad, $sam, 2, 1, ['status' => 'done'])['status'] === 'done');
$pdo->exec("DELETE FROM audit_log WHERE action = 'tcomment.add'");
check('one to-do holds three hundred comments', ($have = $cnt("SELECT COUNT(*) FROM todo_comments WHERE todo_id = {$t2['todo_id']}")) > 0 && (function () use ($pdo, $t2, $dylanId, $have) { for ($i = $have; $i < MB_COMMENTS_PER_TODO; $i++) { $pdo->exec("INSERT INTO todo_comments (todo_id, pad_id, author_id, body) VALUES ({$t2['todo_id']}, {$t2['pad_id']}, $dylanId, 'filler')"); } return true; })() && str_contains($e = err(fn () => mb_todo_comment_add($pdo, $pad, $dylan, 2, 'one more')), 'already has 300 comments') && str_contains($e, 'Start a new to-do'), $e);

// ---- read-only public pads
$ro = mb_public_create($pdo, $dylan, 'News', 'x', true, true); mb_public_join($pdo, $sam, $ro); $ro = mb_pad_by_id($pdo, (int) $ro['id']); mb_todo_add($pdo, $ro, $dylan, 'Ship it');
check('on a read-only public pad a member can\'t comment, and an administrator can', str_contains(err(fn () => mb_todo_comment_add($pdo, $ro, $sam, 1, 'hi')), 'read-only public pad') && mb_todo_comment_add($pdo, $ro, $dylan, 1, 'Shipped.')['author'] === 'dylan');
check('on a public pad an administrator can remove anyone\'s comment', ($rc = mb_todo_comments($pdo, (int) mb_todo($pdo, (int) $ro['id'], 1)['todo_id'])[0]) && mb_todo_comment_remove($pdo, $ro, $dylan, 1, $rc['id']) === null);

// ---- going with the to-do
check('removing a to-do removes its comments', ($tid = (int) $t1['todo_id']) && mb_todo_comment_add($pdo, $pad, $sam, 1, 'goes too') && mb_todo_remove($pdo, $pad, $dylan, 1)['n'] === 1 && $cnt("SELECT COUNT(*) FROM todo_comments WHERE todo_id = $tid") === 0);
check('and deleting a pad removes the comments on all its to-dos', ($tid2 = (int) $t2['todo_id']) && $pdo->prepare('DELETE FROM pads WHERE id = ?')->execute([$pad['id']]) && $cnt("SELECT COUNT(*) FROM todo_comments WHERE todo_id = $tid2") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
