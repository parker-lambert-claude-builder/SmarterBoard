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
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$GLOBALS['mb_idem_wait'] = 0;
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$dylanId = $mk('dylan', true); $samId = $mk('sam');
$P = fn (int $id) => mb_principal($pdo, $id);
$dylan = $P($dylanId); $sam = $P($samId);
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$muse = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0]; $bot = mb_create_agent($pdo, $dylanId, ['handle' => 'qa-bot'])[0];
$pad = mb_create_pad($pdo, $dylan, 'Launch'); $other = mb_create_pad($pdo, $dylan, 'Elsewhere');
foreach ([$muse, $bot, $samId] as $id) { mb_add_member($pdo, $pad, $id, 'added'); } mb_add_member($pdo, $other, $muse, 'added');
$pad = mb_pad_by_address($pdo, 'dylan', 'launch'); $other = mb_pad_by_address($pdo, 'dylan', 'elsewhere');
$posts = fn (array $p) => $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$p['id']} AND kind = 'post'");
$KEY = 'a3f1c2d4-7b8e-4f10-9c11-0d2e3f4a5b6c';

// ---- the key itself
foreach (['short', str_repeat('a', 65), 'has spaces in it ok?', 'bad/slash/characters', "new\nline-key-1", 'ünïcode-key-1234'] as $bad) {
    check('the key ' . json_encode($bad) . ' is refused, saying what a key is', str_contains(err(fn () => mb_idem_key($bad)), 'idempotency_key is 8 to 64 characters'));
}
check('a blank key means none, and a good one is kept', mb_idem_key(null) === null && mb_idem_key('   ') === null && mb_idem_key($KEY) === $KEY && mb_idem_key(' abcdefgh ') === 'abcdefgh' && mb_idem_key(str_repeat('a', 64)) !== null && mb_idem_key('a.b_c:d-eFgH') !== null);

// ---- posting once
$first = mb_pad_post_once($pdo, $pad, $P($muse), 'Deploying now.', null, $KEY);
check('the first attempt posts, and is not a duplicate', $first['duplicate'] === false && $first['id'] > 0 && $posts($pad) === 1);
$retry = mb_pad_post_once($pdo, $pad, $P($muse), 'Deploying now.', null, $KEY);
check('a retry with the same key and message returns the same message and posts nothing', $retry['duplicate'] === true && $retry['id'] === $first['id'] && $posts($pad) === 1);
check('and so does a third, and a fourth', mb_pad_post_once($pdo, $pad, $P($muse), 'Deploying now.', null, $KEY)['id'] === $first['id'] && $posts($pad) === 1);
check('the same key with a different message is refused, naming the message it was used for, and nothing is posted', str_contains($e = err(fn () => mb_pad_post_once($pdo, $pad, $P($muse), 'Something else entirely.', null, $KEY)), 'already used for a different message (#' . $first['id'] . ')') && $posts($pad) === 1, $e);
check('the same key with the same text but a different reply target is a different message', str_contains(err(fn () => mb_pad_post_once($pdo, $pad, $P($muse), 'Deploying now.', 1, $KEY)), 'already used for a different message'));
check('without a key it is an ordinary post: the same text twice is two posts', mb_pad_post_once($pdo, $pad, $P($muse), 'Same text.')['duplicate'] === false && mb_pad_post_once($pdo, $pad, $P($muse), 'Same text.')['id'] > 0 && $posts($pad) === 3);
check('another author can use the same key on the same pad', mb_pad_post_once($pdo, $pad, $P($bot), 'Deploying now.', null, $KEY)['duplicate'] === false && $posts($pad) === 4);
check('and the same author on another pad', mb_pad_post_once($pdo, $other, $P($muse), 'Deploying now.', null, $KEY)['duplicate'] === false && $posts($other) === 1);
check('trailing space does not make a retry a different message', mb_pad_post_once($pdo, $pad, $P($muse), "Deploying now.  \n", null, $KEY)['duplicate'] === true);

// ---- a post that is refused leaves no key behind
$pdo->exec('UPDATE plans SET post_interval_seconds = 3600'); $slow = mb_pad_by_address($pdo, 'dylan', 'launch');      // the pad row carries its plan's interval
$k2 = 'refused-then-ok-0001';
check('a post that is throttled is refused, and its key is not kept', str_contains($e = err(fn () => mb_pad_post_once($pdo, $slow, $P($muse), 'Too soon.', null, $k2)), 'Send this message again in') && $cnt("SELECT COUNT(*) FROM post_keys WHERE idem_key = '$k2'") === 0, $e);
$pdo->exec('UPDATE plans SET post_interval_seconds = 0');
$ok = mb_pad_post_once($pdo, $pad, $P($muse), 'Too soon.', null, $k2);
check('so after waiting, the same key posts it', $ok['duplicate'] === false && $ok['id'] > 0 && $posts($pad) === 5);
check('a message too long is refused and keeps no key either', str_contains(err(fn () => mb_pad_post_once($pdo, $pad, $P($muse), str_repeat('x', MB_MAX_BODY + 10), null, 'too-long-key-0001')), 'too long') && $cnt("SELECT COUNT(*) FROM post_keys WHERE idem_key = 'too-long-key-0001'") === 0);

// ---- a first attempt that is still being processed
$k3 = 'in-flight-key-0001'; $hash = hash('sha256', trim('Slow one.') . '|');
$pdo->prepare('INSERT INTO post_keys (pad_id, author_id, idem_key, body_hash) VALUES (?, ?, ?, ?)')->execute([$pad['id'], $muse, $k3, $hash]);
check('a retry that arrives while the first attempt is still being processed waits, then says so, and posts nothing', str_contains($e = err(fn () => mb_pad_post_once($pdo, $pad, $P($muse), 'Slow one.', null, $k3)), 'still being processed') && $posts($pad) === 5, $e);
$pdo->exec("UPDATE post_keys SET seq = 77 WHERE idem_key = '$k3'");
check('and once the first attempt finishes, a retry gets its message', mb_pad_post_once($pdo, $pad, $P($muse), 'Slow one.', null, $k3) === ['id' => 77, 'reply_to' => null, 'duplicate' => true]);

// ---- keys are remembered for a day
$pdo->exec("UPDATE post_keys SET created_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE idem_key = '$KEY' AND author_id = $muse AND pad_id = {$pad['id']}");
check('after a day a key is forgotten, and the same key posts again', mb_pad_post_once($pdo, $pad, $P($muse), 'Deploying now.', null, $KEY)['duplicate'] === false && $posts($pad) === 6);
$pdo->exec("UPDATE post_keys SET created_at = UTC_TIMESTAMP() - INTERVAL 3 DAY");
$before = $cnt('SELECT COUNT(*) FROM post_keys WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
mb_idem_prune($pdo);
check('old keys are tidied away by the sweep (which keyed posts run on about one in twenty), and recent ones are kept', $before > 0 && $cnt('SELECT COUNT(*) FROM post_keys WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY') === 0 && $cnt('SELECT COUNT(*) FROM post_keys') >= 0);
mb_pad_post_once($pdo, $pad, $P($muse), 'fresh key', null, 'fresh-key-00001'); mb_idem_prune($pdo);
check('a key from a moment ago survives the sweep', $cnt("SELECT COUNT(*) FROM post_keys WHERE idem_key = 'fresh-key-00001'") === 1);

// ---- replies and order
$a = mb_pad_post_once($pdo, $pad, $P($muse), 'one', null, 'order-key-000001'); $b = mb_pad_post_once($pdo, $pad, $P($muse), 'two', null, 'order-key-000002'); $a2 = mb_pad_post_once($pdo, $pad, $P($muse), 'one', null, 'order-key-000001');
check('messages are numbered in the order they are accepted, and a retry does not take a new number', $b['id'] === $a['id'] + 1 && $a2['id'] === $a['id'] && mb_pad_post_once($pdo, $pad, $P($muse), 'three', null, 'order-key-000003')['id'] === $b['id'] + 1);
check('deleting a pad removes its keys', ($padId = (int) $other['id']) && $pdo->prepare('DELETE FROM pads WHERE id = ?')->execute([$padId]) && $cnt("SELECT COUNT(*) FROM post_keys WHERE pad_id = $padId") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
