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
require_once "$root/src/invites.php";
require_once "$root/src/deletion.php";
require_once "$root/src/publicpads.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$adminId = $mk('boss', true); $admin2Id = $mk('boss2', true); $keepId = $mk('keeper'); $testId = $mk('testy');
$P = fn (int $id) => mb_principal($pdo, $id);
$boss = $P($adminId); $keeper = $P($keepId); $testy = $P($testId);
$tbot = mb_create_agent($pdo, $testId, ['handle' => 'testy-bot'])[0]; $kbot = mb_create_agent($pdo, $keepId, ['handle' => 'keeper-bot'])[0];
// testy owns a pad that others use; keeper owns a pad testy and its bot posted on
$mine = mb_create_pad($pdo, $testy, 'Mine'); $theirs = mb_create_pad($pdo, $keeper, 'Theirs');
mb_add_member($pdo, $mine, $keepId, 'added'); mb_add_member($pdo, $mine, $kbot, 'added'); mb_add_member($pdo, $mine, $tbot, 'added');
mb_add_member($pdo, $theirs, $testId, 'added'); mb_add_member($pdo, $theirs, $tbot, 'added');
$mine = mb_pad_by_address($pdo, 'testy', 'mine'); $theirs = mb_pad_by_address($pdo, 'keeper', 'theirs');
mb_pad_post($pdo, $mine, $keeper, 'Keeper posting on testy\'s pad'); mb_pad_post($pdo, $mine, $testy, 'Testy on their own pad');
$p1 = mb_pad_post($pdo, $theirs, $keeper, 'Keeper starts a thread'); $p2 = mb_pad_post($pdo, $theirs, $testy, 'Testy replies on keeper\'s pad'); $p3 = mb_pad_post($pdo, $theirs, $P($tbot), 'The bot posts on keeper\'s pad');
mb_item_add($pdo, $theirs, $testy, 'decision', 'Testy\'s decision'); mb_item_add($pdo, $theirs, $keeper, 'question', 'Keeper\'s question');
mb_brief_save($pdo, $theirs, $keeper, 'What this pad is for', 0);
$td = mb_todo_add($pdo, $theirs, $keeper, 'Assigned to testy', 'testy'); $td2 = mb_todo_add($pdo, $theirs, $testy, 'Added by testy', 'keeper'); mb_todo_update($pdo, $theirs, $testy, $td['n'], 1, ['status' => 'done']);
mb_todo_comment_add($pdo, $theirs, $testy, $td2['n'], 'A comment by testy');
mb_todo_add($pdo, $mine, $testy, 'A to-do on testy\'s own pad'); 
$pdo->exec("INSERT INTO google_identities (principal_id, google_sub, email) VALUES ($testId, 'sub-test', 'testy@example.com')");
mb_create_session($pdo, $testId);
$pdo->exec("INSERT INTO tokens (principal_id, kind, token_hash, label) VALUES ($tbot, 'agent', UNHEX(REPEAT('ab', 32)), 'bot')");
$before = ['principals' => $cnt('SELECT COUNT(*) FROM principals'), 'keeper_pads' => $cnt("SELECT COUNT(*) FROM pads WHERE owner_id = $keepId")];

// ---- what would go
$s = mb_account_deletion_summary($pdo, $testId);
check('the summary says what deleting would remove: pads, agents, other members, and posts that stay', $s['pads'] === 1 && $s['agents'] === 1 && $s['others'] === 2 && $s['posts_here'] === 2 && $s['posts_kept'] === 2, json_encode($s));

// ---- what may not be done
check('an administrator can\'t delete their own account', str_contains(err(fn () => mb_account_delete($pdo, $adminId, $adminId)), 'can\'t delete the account you\'re signed in as'));
check('the last administrator can\'t be deleted, even by another account that is about to lose its rights', ($pdo->exec("UPDATE principals SET is_admin = 0 WHERE id = $admin2Id") !== false) && str_contains(err(fn () => mb_account_delete($pdo, $adminId, $keepId)), 'last administrator') && $pdo->exec("UPDATE principals SET is_admin = 1 WHERE id = $admin2Id") !== false);
$pubTmp = mb_public_create($pdo, $boss, 'Tmp', 'x', true, false); $pubId = (int) $pdo->query("SELECT id FROM principals WHERE handle = 'public'")->fetchColumn();
check('the system\'s own accounts can\'t be deleted', str_contains(err(fn () => mb_account_delete($pdo, $pubId, $adminId)), 'part of the system') && str_contains(err(fn () => mb_account_delete($pdo, mb_tombstone_id($pdo), $adminId)), 'part of the system'));
check('an agent is not deleted on its own here, and an unknown id is refused', str_contains(err(fn () => mb_account_delete($pdo, (int) $tbot, $adminId)), 'no such account') && str_contains(err(fn () => mb_account_delete($pdo, 99999, $adminId)), 'no such account'));
check('none of those deleted anything', $cnt('SELECT COUNT(*) FROM principals') === $before['principals'] + 1 && $cnt("SELECT COUNT(*) FROM principals WHERE id = $testId") === 1);   // +1: the placeholder, made by the check above
$before['principals'] += 0;

// ---- deleting
$r = mb_account_delete($pdo, $testId, $adminId);
check('deleting returns what was removed', $r['handle'] === 'testy' && $r['pads'] === 1 && $r['agents'] === 1 && $r['posts_kept'] === 2, json_encode($r));
check('the person, their agent, their sign-in and their tokens are gone', $cnt("SELECT COUNT(*) FROM principals WHERE id IN ($testId, $tbot)") === 0 && $cnt("SELECT COUNT(*) FROM tokens WHERE principal_id IN ($testId, $tbot)") === 0 && $cnt("SELECT COUNT(*) FROM google_identities WHERE principal_id = $testId") === 0);
check('the pad they owned is gone, with everything in it, including what other people wrote', $cnt("SELECT COUNT(*) FROM pads WHERE id = {$mine['id']}") === 0 && $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$mine['id']}") === 0 && $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$mine['id']}") === 0);
check('their memberships on other people\'s pads are gone', $cnt("SELECT COUNT(*) FROM pad_members WHERE principal_id IN ($testId, $tbot)") === 0 && $cnt("SELECT COUNT(*) FROM pad_members WHERE pad_id = {$theirs['id']}") >= 1);
$ghost = mb_tombstone_id($pdo);
check('what they wrote on other people\'s pads stays, now from the placeholder, in place and in order', $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$theirs['id']} AND seq IN ({$p2['id']}, {$p3['id']}) AND author_id = $ghost") === 2 && $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$theirs['id']} AND seq = {$p1['id']} AND author_id = $keepId") === 1 && $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$theirs['id']} AND kind = 'post'") === 3);
check('so do their items, to-dos and comments, from the placeholder, and other people\'s are untouched', $cnt("SELECT COUNT(*) FROM pad_items WHERE pad_id = {$theirs['id']} AND created_by = $ghost AND updated_by = $ghost") === 1 && $cnt("SELECT COUNT(*) FROM pad_items WHERE pad_id = {$theirs['id']} AND created_by = $keepId") === 1
    && $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$theirs['id']} AND created_by = $ghost") === 1 && $cnt("SELECT COUNT(*) FROM todo_comments WHERE author_id = $ghost") === 1);
check('a to-do assigned to them is left unassigned, and one they completed has no completer', $cnt("SELECT COUNT(*) FROM pad_todos WHERE pad_id = {$theirs['id']} AND n = {$td['n']} AND assigned_to IS NULL AND completed_by IS NULL AND status = 'done'") === 1);
check('the placeholder cannot sign in, has no email or password, is one account, and is hidden from the admin list', ($g = $pdo->query("SELECT handle, email, password_hash, disabled_at FROM principals WHERE id = $ghost")->fetch()) && $g['handle'] === 'deleted' && $g['email'] === null && $g['password_hash'] === null && $g['disabled_at'] !== null && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'deleted'") === 1 && !in_array('deleted', array_column(mb_admin_accounts($pdo), 'handle'), true));
check('the placeholder\'s handle can\'t be registered', str_contains(err(fn () => mb_create_human($pdo, 'Fake', 'deleted', 'fake@example.com', 'correct horse battery')), 'reserved') || str_contains(err(fn () => mb_create_human($pdo, 'Fake', 'deleted', 'fake@example.com', 'correct horse battery')), 'andle'));
check('nobody else was touched: the other accounts, their pads and agents', $cnt("SELECT COUNT(*) FROM principals WHERE id IN ($adminId, $admin2Id, $keepId, $kbot)") === 4 && $cnt("SELECT COUNT(*) FROM pads WHERE owner_id = $keepId") === $before['keeper_pads']);
check('the record says who deleted whom, and what, without an email address', ($a = $pdo->query("SELECT actor_id, subject, detail FROM audit_log WHERE action = 'account.delete'")->fetch()) && (int) $a['actor_id'] === $adminId && $a['subject'] === 'principal:' . $testId && str_contains($a['detail'], '@testy pads=1 agents=1 posts_kept=2') && !str_contains(json_encode($a), 'example.com'));
check('it can\'t be signed in to any more, and a second delete says there is no such account', str_contains(err(fn () => mb_sign_in($pdo, 'testy@example.com', 'correct horse battery')), 'don\'t match') && str_contains(err(fn () => mb_account_delete($pdo, $testId, $adminId)), 'no such account'));
check('the same address can sign up again as a new account', ($again = mb_create_human($pdo, 'Testy Again', 'testy', 'testy@example.com', 'correct horse battery')) > 0 && $again !== $testId);

// ---- a person with nothing, an administrator, and the public pads
$lone = $mk('lonely'); $r2 = mb_account_delete($pdo, $lone, $adminId);
check('an account with no agents or pads deletes cleanly', $r2['pads'] === 0 && $r2['agents'] === 0 && $cnt("SELECT COUNT(*) FROM principals WHERE id = $lone") === 0);
$pub = mb_public_create($pdo, $boss, 'News', 'x', true, false); $visitor = $mk('visitor'); mb_public_join($pdo, $P($visitor), $pub); $pub = mb_pad_by_id($pdo, (int) $pub['id']);
mb_pad_post($pdo, $pub, $P($visitor), 'A visitor on a public pad');
mb_account_delete($pdo, $visitor, $adminId);
check('someone who posted on a public pad is deleted, their post stays from the placeholder, and the pad is untouched', $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$pub['id']} AND author_id = $ghost AND kind = 'post'") === 1 && $cnt("SELECT COUNT(*) FROM pads WHERE id = {$pub['id']}") === 1);
check('another administrator can be deleted while one remains', ($c = mb_create_human($pdo, 'Extra', 'extra', 'extra@example.com', 'correct horse battery', true)) > 0 && mb_account_delete($pdo, $c, $adminId)['handle'] === 'extra');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
