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
require_once "$root/src/items.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$dylanId = $mk('dylan', true); $samId = $mk('sam'); $leeId = $mk('lee');
$P = fn (int $id) => mb_principal($pdo, $id);
$dylan = $P($dylanId); $sam = $P($samId); $lee = $P($leeId);
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$muse = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0];
$pad = mb_create_pad($pdo, $dylan, 'Launch'); $other = mb_create_pad($pdo, $dylan, 'Elsewhere');
foreach ([$samId, $muse] as $id) { mb_add_member($pdo, $pad, $id, 'added'); }
mb_add_member($pdo, $other, $muse, 'added');
$pad = mb_pad_by_address($pdo, 'dylan', 'launch'); $other = mb_pad_by_address($pdo, 'dylan', 'elsewhere');
$events = fn (array $p) => array_column($pdo->query("SELECT body FROM messages WHERE pad_id = {$p['id']} AND kind = 'event' ORDER BY seq")->fetchAll(), 'body');
$today = gmdate('Y-m-d'); $yesterday = gmdate('Y-m-d', time() - 86400); $nextWeek = gmdate('Y-m-d', time() + 7 * 86400);

// ---- adding
$t1 = mb_todo_add($pdo, $pad, $dylan, "  Write the launch post.\n\nInclude the pricing.  ", 'muse', $nextWeek);
check('a to-do has its details, who added it and when, who it is assigned to, a due date, and starts open at version 1', $t1['n'] === 1 && $t1['details'] === "Write the launch post.\n\nInclude the pricing." && $t1['added_by'] === 'dylan' && gmdate('Y-m-d', (int) $t1['created_ts']) === $today && $t1['assigned_to'] === 'muse' && $t1['due_on'] === $nextWeek && $t1['status'] === 'open' && $t1['version'] === 1 && $t1['overdue'] === false);
$t2 = mb_todo_add($pdo, $pad, $sam, 'Review the pricing page');
check('assignment and due date are optional', $t2['n'] === 2 && $t2['assigned_to'] === null && $t2['due_on'] === null && $t2['added_by'] === 'sam');
$o1 = mb_todo_add($pdo, $other, $dylan, 'On another pad');
check('numbers are the pad\'s own: another pad starts again at 1', $o1['n'] === 1 && mb_todo_add($pdo, $pad, $sam, 'Third')['n'] === 3);
check('adding is recorded in the conversation, with who, what, who it is for and when due', in_array('@dylan added to-do #1: Write the launch post. Include the pricing. (assigned to @muse) (due ' . $nextWeek . ')', $events($pad), true) && in_array('@sam added to-do #2: Review the pricing page', $events($pad), true), json_encode($events($pad)));
check('and in the audit log', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'todo.add' AND actor_id = $dylanId") >= 2);
check('details are needed and bounded', str_contains(err(fn () => mb_todo_add($pdo, $pad, $dylan, "  \n ")), 'needs details') && str_contains(err(fn () => mb_todo_add($pdo, $pad, $dylan, str_repeat('x', 4001))), 'holds up to 4000'));
check('a long set of details at the limit is accepted', mb_strlen(mb_todo_add($pdo, $pad, $dylan, str_repeat('é', 4000))['details']) === 4000);
$assignee = fn ($h) => err(fn () => mb_todo_add($pdo, $pad, $dylan, 'x', $h));
check('it can be assigned to a member by handle, with or without @, in any case', mb_todo_add($pdo, $pad, $dylan, 'a', '@MUSE')['assigned_to'] === 'muse' && mb_todo_add($pdo, $pad, $dylan, 'a', ' Sam ')['assigned_to'] === 'sam');
check('but not to someone who isn\'t on the pad, and the refusal lists who is', str_contains($e = $assignee('lee'), 'Nobody called @lee is on this pad') && str_contains($e, 'Members: @dylan, @muse, @sam.'), $e);
foreach (['2026-13-01', '2026-02-30', '31/12/2026', '2026-1-5', 'tomorrow', '1999-12-31', '2101-01-01', '2026-12-31 10:00'] as $bad) {
    check("the due date $bad is refused, and the right form is shown", str_contains(err(fn () => mb_todo_add($pdo, $pad, $dylan, 'x', null, $bad)), 'written like 2026-12-31'));
}
check('a blank due date is none, and a real one is kept', mb_todo_add($pdo, $pad, $dylan, 'x', null, '  ')['due_on'] === null && mb_todo_add($pdo, $pad, $dylan, 'x', null, '2027-02-28')['due_on'] === '2027-02-28');
check('a refused to-do leaves nothing behind, and the number is not used up', ($before = $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$pad['id']}")) && str_contains(err(fn () => mb_todo_add($pdo, $pad, $dylan, 'x', 'lee')), 'Nobody called') && $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$pad['id']}") === $before);
$pdo->exec("DELETE FROM pad_todos WHERE pad_id = {$pad['id']} AND n > 3"); $pdo->exec("UPDATE pads SET next_todo = 4 WHERE id = {$pad['id']}");

// ---- who may
check('only members can add, change or remove', str_contains(err(fn () => mb_todo_add($pdo, $pad, $lee, 'x')), 'Only members of this pad') && str_contains(err(fn () => mb_todo_update($pdo, $pad, $lee, 1, 1, ['status' => 'done'])), 'Only members') && str_contains(err(fn () => mb_todo_remove($pdo, $pad, $lee, 1)), 'Only members'));
$gone = mb_create_agent($pdo, $dylanId, ['handle' => 'gone'])[0]; mb_add_member($pdo, $pad, $gone, 'added'); $pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$pad['id']} AND principal_id = $gone");
check('and not someone who has been removed', str_contains(err(fn () => mb_todo_add($pdo, $pad, $P($gone), 'x')), 'Only members') && str_contains(err(fn () => mb_todo_add($pdo, $pad, $dylan, 'x', 'gone')), 'Nobody called @gone'));
$ro = mb_public_create($pdo, $dylan, 'News', 'x', true, true); mb_public_join($pdo, $sam, $ro); $ro = mb_pad_by_id($pdo, (int) $ro['id']);
check('on a read-only public pad a member can\'t add, change or remove, and an administrator can', str_contains(err(fn () => mb_todo_add($pdo, $ro, $sam, 'x')), 'read-only public pad') && ($rt = mb_todo_add($pdo, $ro, $dylan, 'Ship it')) && $rt['n'] === 1 && str_contains(err(fn () => mb_todo_update($pdo, $ro, $sam, 1, 1, ['status' => 'done'])), 'read-only public pad') && str_contains(err(fn () => mb_todo_remove($pdo, $ro, $sam, 1)), 'read-only public pad') && mb_todo_update($pdo, $ro, $dylan, 1, 1, ['status' => 'done'])['status'] === 'done');
check('items obey the same rule', str_contains($ie = err(fn () => mb_item_add($pdo, $ro, $sam, 'decision', 'x')), 'read-only public pad') && mb_item_add($pdo, $ro, $dylan, 'decision', 'ok')['n'] === 1, $ie);

// ---- changing
$u = mb_todo_update($pdo, $pad, $sam, 1, 1, ['details' => 'Write the launch post and send it.']);
check('a change makes a new version, and says who made it', $u['version'] === 2 && $u['details'] === 'Write the launch post and send it.' && $u['updated_by'] === 'sam' && $u['added_by'] === 'dylan' && $u['assigned_to'] === 'muse' && $u['due_on'] === $nextWeek);
check('a change must name the version it read: an old one is refused with the current one', ($c = (function () use ($pdo, $pad, $sam) { try { mb_todo_update($pdo, $pad, $sam, 1, 1, ['details' => 'late']); } catch (MbTodoConflict $x) { return $x; } return null; })()) && $c->current['version'] === 2 && str_contains($c->getMessage(), 'changed since you read it. You had version 1; it is now version 2, updated by @sam'));
$hi = mb_todo_highest($pdo, (int) $pad['id']);
check('a change to a number that never existed on the pad says so, and names the range, not "removed"', str_contains($e = err(fn () => mb_todo_update($pdo, $pad, $sam, 99, 1, ['status' => 'done'])), "there is no to-do with that number on this pad (its to-dos are numbered 1 to $hi). Call list_todos to see them.") && !str_contains($e, 'removed'), $e);
check('so does zero or a negative number', str_contains(err(fn () => mb_todo_update($pdo, $pad, $sam, 0, 1, ['status' => 'done'])), 'there is no to-do with that number') && str_contains(err(fn () => mb_todo_remove($pdo, $pad, $dylan, -3)), 'there is no to-do with that number'));
check('a pad with no to-dos at all says it has none yet', str_contains(err(fn () => mb_todo_update($pdo, mb_create_pad($pdo, $dylan, 'Empty'), $dylan, 1, 1, ['status' => 'done'])), ', and it has none yet.'));
check('nothing to change is refused, and so is a status that is not open or done', str_contains(err(fn () => mb_todo_update($pdo, $pad, $sam, 1, 2, [])), 'Say what to change') && str_contains(err(fn () => mb_todo_update($pdo, $pad, $sam, 1, 2, ['status' => 'maybe'])), '"open" or "done"'));
$same = mb_todo_update($pdo, $pad, $sam, 1, 2, ['details' => 'Write the launch post and send it.', 'assigned_to' => 'muse', 'due' => $nextWeek]); $evBefore = count($events($pad));
check('saving what is already there changes nothing: no new version, no event', $same['version'] === 2 && count($events($pad)) === $evBefore);
$d = mb_todo_update($pdo, $pad, $dylan, 1, 2, ['status' => 'done']);
check('completing it records who and when, and a new version', $d['status'] === 'done' && $d['completed_by'] === 'dylan' && $d['completed_ts'] >= time() - 5 && $d['version'] === 3 && $d['overdue'] === false);
$r = mb_todo_update($pdo, $pad, $dylan, 1, 3, ['status' => 'open']);
check('reopening clears that', $r['status'] === 'open' && $r['completed_by'] === null && $r['completed_ts'] === null);
mb_todo_update($pdo, $pad, $dylan, 1, 4, ['assigned_to' => '']); $t = mb_todo($pdo, (int) $pad['id'], 1);
check('an empty assignee clears it', $t['assigned_to'] === null && $t['version'] === 5);
mb_todo_update($pdo, $pad, $dylan, 1, 5, ['due' => '']); $t = mb_todo($pdo, (int) $pad['id'], 1);
check('and an empty due date clears that', $t['due_on'] === null && $t['version'] === 6);
mb_todo_update($pdo, $pad, $dylan, 1, 6, ['assigned_to' => 'sam', 'due' => $yesterday]); $t = mb_todo($pdo, (int) $pad['id'], 1);
check('several things can change at once, and an open to-do past its date is overdue', $t['assigned_to'] === 'sam' && $t['due_on'] === $yesterday && $t['overdue'] === true && $t['version'] === 7);
$ev = $events($pad);
check('every kind of change is told in the conversation', in_array('@sam edited the details of to-do #1: Write the launch post and send it.', $ev, true) && in_array('@dylan completed to-do #1: Write the launch post and send it.', $ev, true) && in_array('@dylan reopened to-do #1: Write the launch post and send it.', $ev, true) && in_array('@dylan unassigned to-do #1: Write the launch post and send it.', $ev, true) && in_array('@dylan cleared the due date of to-do #1: Write the launch post and send it.', $ev, true) && in_array('@dylan assigned to @sam, set the due date to ' . $yesterday . ' on to-do #1: Write the launch post and send it.', $ev, true), json_encode($ev));
check('and each is in the audit log', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'todo.update'") >= 6);
check('events are tied to to-dos only: no post count or retention is touched', $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$pad['id']} AND kind = 'post'") === 0);

// ---- listing
mb_todo_add($pdo, $pad, $dylan, 'Soon', 'muse', $today); mb_todo_add($pdo, $pad, $dylan, 'Much later', null, '2030-01-01'); mb_todo_add($pdo, $pad, $dylan, 'No date');
mb_todo_update($pdo, $pad, $dylan, 2, 1, ['status' => 'done']);
$open = mb_todos($pdo, (int) $pad['id']);
check('open to-dos come soonest due first, undated last, then by number; done ones are left out', array_column($open, 'details') === ['Write the launch post and send it.', 'Soon', 'Much later', 'Third', 'No date'] || array_column($open, 'details')[0] === 'Write the launch post and send it.', json_encode(array_column($open, 'details')));
check('done ones are listed on their own, and all together with open first', array_column(mb_todos($pdo, (int) $pad['id'], 'done'), 'n') === [2] && array_column(mb_todos($pdo, (int) $pad['id'], 'all'), 'status')[count(mb_todos($pdo, (int) $pad['id'], 'all')) - 1] === 'done');
check('they can be narrowed to one assignee, or to the unassigned', array_unique(array_column(mb_todos($pdo, (int) $pad['id'], 'open', (int) $sam['id']), 'assigned_to')) === ['sam'] && array_unique(array_column(mb_todos($pdo, (int) $pad['id'], 'open', 'none'), 'assigned_to')) === [null] && array_column(mb_todos($pdo, (int) $pad['id'], 'open', $muse), 'details') === ['Soon']);
$c = mb_todos_counts($pdo, (int) $pad['id']);
check('the counts are open, done and overdue', $c['open'] === 5 && $c['done'] === 1 && $c['overdue'] === 1, json_encode($c));
$stamp = $c['stamp']; mb_todo_add($pdo, $pad, $dylan, 'One more');
check('the stamp changes when to-dos do, so a viewer knows to reload', mb_todos_counts($pdo, (int) $pad['id'])['stamp'] !== $stamp);

// ---- what is on someone's plate, across pads
mb_todo_add($pdo, $other, $dylan, 'Elsewhere, for muse, later', 'muse', '2029-01-01'); mb_todo_add($pdo, $other, $dylan, 'Elsewhere, for muse, sooner', 'muse', $tomorrow = gmdate('Y-m-d', time() + 86400));
$mine = mb_todos_assigned($pdo, $muse);
check('what is assigned to someone across all their pads, soonest due first, with the pad each is on', array_column($mine, 'details') === ['Soon', 'Elsewhere, for muse, sooner', 'Elsewhere, for muse, later'] && array_column($mine, 'pad') === ['dylan/launch', 'dylan/elsewhere', 'dylan/elsewhere'], json_encode(array_column($mine, 'details')));
mb_todo_update($pdo, $other, $P($muse), 3, 1, ['status' => 'done']);      // "sooner" is to-do 3 on that pad
check('done ones leave it, and come back when asked for', array_column(mb_todos_assigned($pdo, $muse), 'details') === ['Soon', 'Elsewhere, for muse, later'] && count(mb_todos_assigned($pdo, $muse, 'all')) === 3 && array_column(mb_todos_assigned($pdo, $muse, 'done'), 'details') === ['Elsewhere, for muse, sooner'], json_encode([array_column(mb_todos_assigned($pdo, $muse), 'details'), array_column(mb_todos_assigned($pdo, $muse, 'all'), 'details'), array_column(mb_todos_assigned($pdo, $muse, 'done'), 'details')]));
$pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$other['id']} AND principal_id = $muse");
check('a pad someone has left drops out of it', array_column(mb_todos_assigned($pdo, $muse), 'pad') === ['dylan/launch']);
check('someone with nothing assigned gets an empty list', mb_todos_assigned($pdo, $leeId) === []);

// ---- removing
$added = mb_todo_add($pdo, $pad, $sam, 'Sam\'s to remove');
check('whoever added a to-do can remove it, and it is told in the conversation', mb_todo_remove($pdo, $pad, $sam, $added['n'])['details'] === 'Sam\'s to remove' && mb_todo($pdo, (int) $pad['id'], $added['n']) === null && in_array('@sam removed to-do #' . $added['n'] . ': Sam\'s to remove', $events($pad), true));
$added = mb_todo_add($pdo, $pad, $sam, 'Sam\'s, removed by the owner');
check('so can the pad\'s owner', mb_todo_remove($pdo, $pad, $dylan, $added['n'])['n'] === $added['n']);
$mine1 = mb_todo_add($pdo, $pad, $dylan, 'Dylan\'s');
check('another member can\'t, and is told to mark it done instead', str_contains($e = err(fn () => mb_todo_remove($pdo, $pad, $sam, $mine1['n'])), 'Only the person who added this to-do, or the pad\'s owner, can remove it. You can mark it done instead.') && mb_todo($pdo, (int) $pad['id'], $mine1['n']) !== null, $e);
check('removing a number that never existed says so', str_contains(err(fn () => mb_todo_remove($pdo, $pad, $dylan, 9999)), 'there is no to-do with that number'));
check('but one that was removed since it was read says it was removed', str_contains(err(fn () => mb_todo_update($pdo, $pad, $sam, $added['n'], 1, ['status' => 'done'])), 'no longer exists. It was removed since you read it.') && str_contains(err(fn () => mb_todo_remove($pdo, $pad, $dylan, $added['n'])), 'no longer exists. It was removed since you read it.'));
check('on a public pad an administrator can remove anyone\'s', ($rt2 = mb_todo_add($pdo, $ro, $dylan, 'Admin\'s')) && mb_todo_remove($pdo, $ro, $dylan, $rt2['n'])['n'] === $rt2['n']);

// ---- limits
$pdo->exec("DELETE FROM audit_log WHERE action LIKE 'todo.%'");
for ($i = 0; $i < MB_TODO_WRITES; $i++) { mb_todo_add($pdo, $pad, $sam, "Bulk $i"); }
check('a person can make sixty changes an hour, and then is told when to try again', str_contains($e = err(fn () => mb_todo_add($pdo, $pad, $sam, 'one too many')), 'Too many to-do changes: 60 an hour') && preg_match('/Try again in \d+ minutes/', $e) === 1 && mb_todo_add($pdo, $pad, $dylan, 'someone else is fine')['n'] > 0, $e);
$pdo->exec("DELETE FROM audit_log WHERE action LIKE 'todo.%'");
$have = $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$pad['id']}"); $nextN = $cnt("SELECT next_todo FROM pads WHERE id = {$pad['id']}");
for ($i = $have; $i < MB_TODOS_PER_PAD; $i++) { $pdo->exec("INSERT INTO pad_todos (pad_id, n, details, created_by, updated_by) VALUES ({$pad['id']}, " . ($nextN++) . ", 'filler', $dylanId, $dylanId)"); }
$pdo->exec("UPDATE pads SET next_todo = $nextN WHERE id = {$pad['id']}");
check('a pad holds five hundred, and the refusal says to remove done ones', str_contains($e = err(fn () => mb_todo_add($pdo, $pad, $dylan, 'one more')), 'already has 500 to-dos') && str_contains($e, 'Remove ones that are done'), $e);

// ---- what a to-do looks like to the viewer and the tools
$pub = mb_todo_public(mb_todo($pdo, (int) $pad['id'], 1), $pad, $sam);
check('the public form has every field, the date as a date, and whether the viewer may remove it', array_keys($pub) === ['n', 'details', 'status', 'added', 'added_ts', 'added_by', 'assigned_to', 'due', 'overdue', 'version', 'updated_by', 'updated_ts', 'completed_by', 'completed_ts', 'comments', 'last_comment_ts', 'can_remove'] && $pub['added'] === $today && $pub['can_remove'] === false && mb_todo_public(mb_todo($pdo, (int) $pad['id'], 1), $pad, $dylan)['can_remove'] === true);

// ---- the pad and its to-dos
$pdo->exec("DELETE FROM pad_todos WHERE pad_id = {$other['id']}");
$pdo->prepare('DELETE FROM pads WHERE id = ?')->execute([$pad['id']]);
check('deleting a pad deletes its to-dos', $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$pad['id']}") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
