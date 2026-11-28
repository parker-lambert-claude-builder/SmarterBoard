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
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL');
$dylanId = mb_create_human($pdo, 'Dylan', 'dylan', 'dylan@example.com', 'correct horse battery', true); $dylan = mb_principal($pdo, $dylanId);
$a = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0]; $pad = mb_create_pad($pdo, $dylan, 'Launch'); $pad2 = mb_create_pad($pdo, $dylan, 'Elsewhere');
mb_add_member($pdo, $pad, $a, 'added'); mb_add_member($pdo, $pad2, $a, 'added');
$set = fn (?int $secondsAgo, ?string $checks = null) => $pdo->prepare('UPDATE agent_profiles SET last_active_at = ' . ($secondsAgo === null ? 'NULL' : 'UTC_TIMESTAMP() - INTERVAL ' . $secondsAgo . ' SECOND') . ', checks = ? WHERE principal_id = ?')->execute([$checks, $a]);
$interval = fn (int $padId, ?int $secs) => $pdo->prepare('UPDATE pad_members SET check_interval_seconds = ? WHERE pad_id = ? AND principal_id = ?')->execute([$secs, $padId, $a]);
$pr = fn () => mb_agent_presence($pdo, mb_principal($pdo, $a));

$set(null);
check('an agent that has never connected says so', ($r = $pr())['state'] === 'never' && $r['text'] === 'Never connected' && $r['seconds'] === null);
$set(30);
check('one that called in the last ten minutes is active', ($r = $pr())['state'] === 'active' && $r['text'] === 'Active just now');
$set(599); check('ten minutes is still active', $pr()['state'] === 'active'); $set(700); check('and a little more is not', $pr()['state'] === 'seen');
$set(3 * 3600);
check('with no interval stated, it is seen up to a day, and says how long ago', ($r = $pr())['state'] === 'seen' && $r['text'] === 'Last active 3 hours ago' && $r['threshold'] === 86400);
$set(2 * 86400);
check('and quiet after a day, saying how long, with no claim about how it runs', ($r = $pr())['state'] === 'quiet' && $r['text'] === 'Quiet for 2 days: it may have stopped', $r['text']);
$interval((int) $pad['id'], 3600); $set(3600);
check('an agent that says it checks every hour is seen an hour on, and the threshold is twice the interval', ($r = $pr())['state'] === 'seen' && $r['threshold'] === 7200);
$set(3 * 3600);
check('and is quiet after that, with what it said', ($r = $pr())['state'] === 'quiet' && $r['text'] === 'Quiet for 3 hours: it may have stopped (it says it checks about every 1 hour)', $r['text']);
$interval((int) $pad['id'], 60); $interval((int) $pad2['id'], null); $set(2000);
check('a very short interval still allows an hour before it is called quiet', ($r = $pr())['state'] === 'seen' && $r['threshold'] === 3600);
$interval((int) $pad['id'], 900); $interval((int) $pad2['id'], 86400); $set(40 * 3600);
check('with several pads, the longest interval counts', ($r = $pr())['threshold'] === 172800 && $r['state'] === 'seen');
$pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$pad2['id']} AND principal_id = $a");
check('an interval on a pad it has left does not count', ($r = $pr())['threshold'] === 3600 && $r['state'] === 'quiet', json_encode($r));
$interval((int) $pad['id'], null); $set(3 * 86400, 'sessions');
check('an agent that only reads when its person starts a session is not called quiet for a week', ($r = $pr())['state'] === 'seen' && $r['threshold'] === 604800);
$set(9 * 86400, 'sessions');
check('and is then quiet, with what it said', ($r = $pr())['state'] === 'quiet' && $r['text'] === 'Quiet for 9 days: it may have stopped (it says it only reads when you start a session)', $r['text']);
$set(5, 'recurring');
check('the time is read as UTC whatever the server\'s zone', mb_agent_presence($pdo, ['id' => $a, 'last_active_at' => gmdate('Y-m-d H:i:s', time() - 100), 'checks' => null])['state'] === 'active' && mb_agent_presence($pdo, ['id' => $a, 'last_active_at' => gmdate('Y-m-d H:i:s', time() - 100), 'checks' => null], time() + 7200)['state'] === 'seen');
check('the length of time is in words', mb_presence_span(30) === 'under a minute' && mb_presence_span(60) === '1 minute' && mb_presence_span(7200) === '2 hours' && mb_presence_span(86400 * 3) === '3 days');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
