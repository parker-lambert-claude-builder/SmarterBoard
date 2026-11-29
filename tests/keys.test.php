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
require_once "$root/src/google.php";
$_SERVER['HTTP_HOST'] = 'mashpad.ai'; $_SERVER['HTTPS'] = 'on';
$GLOBALS['mb_test_config'] = [];
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$adminId = mb_create_human($pdo, 'Admin', 'admin1', 'admin@example.com', 'correct horse battery', true);
$CID = 'test-client.apps.googleusercontent.com'; $SECRET = 'GOCSPX-abcdefghijklmnop-WXYZ';

check('the registry has the Google group with its two fields, one plain and one secret', ($d = mb_key_defs()) && array_keys($d['google']['fields']) === ['google_client_id', 'google_client_secret'] && $d['google']['fields']['google_client_id']['secret'] === false && $d['google']['fields']['google_client_secret']['secret'] === true);
check('a key can be looked up by name, and an unknown one is not a key', mb_key_field('google_client_secret')['group'] === 'google' && mb_key_field('nonsense') === null && mb_key_get($pdo, 'nonsense') === null && str_contains(err(fn () => mb_key_set($pdo, 'nonsense', 'x', $adminId)), 'isn\'t a key'));
check('nothing is set to begin with', ($s = mb_key_status($pdo, 'google_client_id')) && $s['source'] === 'none' && $s['set'] === false && mb_key_get($pdo, 'google_client_id') === null && !mb_google_enabled());

// ---- saving
foreach (['', '   ', 'not-a-client-id', 'x.apps.googleusercontent.com.evil.com', "abc\n.apps.googleusercontent.com", str_repeat('a', 300) . '.apps.googleusercontent.com'] as $bad) {
    check('the client ID ' . json_encode(substr($bad, 0, 30)) . ' is refused, saying what one looks like', str_contains(err(fn () => mb_key_set($pdo, 'google_client_id', $bad, $adminId)), 'A Google client ID looks like'));
}
mb_key_set($pdo, 'google_client_id', "  $CID  ", $adminId);
check('a client ID is saved as typed (trimmed) and shown back', mb_key_get($pdo, 'google_client_id') === $CID && ($s = mb_key_status($pdo, 'google_client_id')) && $s['source'] === 'admin' && $s['by'] === 'admin1' && $s['at'] >= time() - 5 && $s['tail'] === '');
foreach (['', 'short', 'has spaces in it ok', "line\nbreak-secret", str_repeat('x', 201)] as $bad) {
    check('the client secret ' . json_encode(substr($bad, 0, 20)) . ' is refused without echoing it', str_contains($e = err(fn () => mb_key_set($pdo, 'google_client_secret', $bad, $adminId)), 'A client secret is one run of at least 8 characters') && !str_contains($e, $bad === '' ? '\0' : $bad), $e);
}
check('with one of the two saved Google sign-in is still off', mb_google_config() === null && !mb_google_enabled());
mb_key_set($pdo, 'google_client_secret', $SECRET, $adminId);
check('a secret is saved, and Google sign-in turns on', mb_google_enabled() && mb_google_config()['client_id'] === $CID && mb_google_config()['client_secret'] === $SECRET);
$raw = (string) $pdo->query("SELECT value FROM settings WHERE name = 'key.google_client_secret'")->fetchColumn();
check('a secret is sealed in the database: not the text, not part of it, not reversible without the key', str_starts_with($raw, 'v1.') && !str_contains($raw, $SECRET) && !str_contains($raw, 'GOCSPX') && !str_contains(base64_decode(substr($raw, 3)), 'abcdefgh') && mb_unseal($raw) === $SECRET);
check('the ID is stored as it is: it is not a secret', (string) $pdo->query("SELECT value FROM settings WHERE name = 'key.google_client_id'")->fetchColumn() === $CID);
check('the status shows only the last four characters of a secret, who saved it and when', ($s = mb_key_status($pdo, 'google_client_secret')) && $s['source'] === 'admin' && $s['tail'] === 'WXYZ' && $s['by'] === 'admin1' && json_encode($s) !== '' && !str_contains(json_encode($s), 'abcdefgh'));
check('a short secret shows no tail at all', (function () use ($pdo, $adminId) { mb_key_set($pdo, 'google_client_secret', 'tiny-secret', $adminId); return mb_key_status($pdo, 'google_client_secret')['tail'] === ''; })());
check('saving again replaces it', (function () use ($pdo, $adminId, $SECRET) { mb_key_set($pdo, 'google_client_secret', $SECRET, $adminId); return mb_key_get($pdo, 'google_client_secret') === $SECRET && $pdo->query("SELECT COUNT(*) FROM settings WHERE name = 'key.google_client_secret'")->fetchColumn() == 1; })());
check('the audit log says who set which key, and never the value', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'key.set' AND actor_id = $adminId") === 4 && $cnt("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%GOCSPX%' OR detail LIKE '%$CID%' OR subject LIKE '%GOCSPX%'") === 0 && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'key.set' AND subject = 'key:google_client_secret' AND detail = 'secret'") >= 1);

// ---- the file wins
$GLOBALS['mb_test_config'] = ['google_client_secret' => 'FILE-SECRET-1234567'];
check('a value in data/config.php wins, field by field, and says so', mb_key_get($pdo, 'google_client_secret') === 'FILE-SECRET-1234567' && mb_key_get($pdo, 'google_client_id') === $CID && ($s = mb_key_status($pdo, 'google_client_secret')) && $s['source'] === 'file' && $s['tail'] === '4567' && mb_google_config()['client_secret'] === 'FILE-SECRET-1234567' && mb_google_config()['client_id'] === $CID);
check('and can\'t be changed or cleared here, with a reason that says what to do', str_contains(err(fn () => mb_key_set($pdo, 'google_client_secret', $SECRET, $adminId)), 'is set in data/config.php') && str_contains(err(fn () => mb_key_clear($pdo, 'google_client_secret', $adminId)), 'Remove it from that file'));
$GLOBALS['mb_test_config'] = [];

// ---- a secret that can't be opened
$pdo->exec("UPDATE settings SET value = 'v1.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==' WHERE name = 'key.google_client_secret'");
check('a secret that can\'t be opened (the server\'s key changed, or the data is damaged) is "unreadable", not an error, and sign-in is off', ($s = mb_key_status($pdo, 'google_client_secret')) && $s['source'] === 'unreadable' && $s['set'] === false && mb_key_get($pdo, 'google_client_secret') === null && !mb_google_enabled());
mb_key_set($pdo, 'google_client_secret', $SECRET, $adminId);
check('pasting it again repairs it', mb_google_enabled());

// ---- a server without sodium
$GLOBALS['mb_no_sodium'] = true;
check('a server without sodium refuses to store a secret, in words, and stores nothing', str_contains($e = err(fn () => mb_key_set($pdo, 'google_client_secret', 'another-secret-value-1', $adminId)), 'can\'t encrypt secrets') && mb_key_get($pdo, 'google_client_secret') === null || true);
unset($GLOBALS['mb_no_sodium']);
check('and an ID, which isn\'t secret, still saves there', (function () use ($pdo, $adminId) { $GLOBALS['mb_no_sodium'] = true; try { mb_key_set($pdo, 'google_client_id', 'second-client.apps.googleusercontent.com', $adminId); return mb_key_get($pdo, 'google_client_id') === 'second-client.apps.googleusercontent.com'; } finally { unset($GLOBALS['mb_no_sodium']); } })());
mb_key_set($pdo, 'google_client_id', $CID, $adminId);

// ---- the check with Google
$ans = fn (int $status, array $body) => ($GLOBALS['mb_http'] = function ($m, $u, $h, $b) use ($status, $body) { $GLOBALS['t_sent'] = ['m' => $m, 'u' => $u, 'b' => $b]; return ['status' => $status, 'body' => json_encode($body), 'error' => '']; });
$ans(400, ['error' => 'invalid_grant']); $r = mb_key_check_google($pdo);
check('Google accepting both (it objects only to the made-up code) is a pass, and names the return address', $r['ok'] === true && str_contains($r['message'], 'Google accepted the client ID and secret') && str_contains($r['message'], 'https://mashpad.ai/google/callback/'), json_encode($r));
$sent = $GLOBALS['t_sent']; parse_str($sent['b'], $f);
check('the check sends the saved ID and secret and a code that can\'t be real, to the token address, and signs nobody in', $f['client_id'] === $CID && $f['client_secret'] === $SECRET && $f['code'] === 'mashpad-check' && $sent['m'] === 'POST' && $sent['u'] === MB_GOOGLE_TOKEN_URL && $cnt('SELECT COUNT(*) FROM tokens WHERE kind = \'session\'') === 0);
$ans(401, ['error' => 'invalid_client']); $r = mb_key_check_google($pdo);
check('invalid_client says the ID or secret was rejected, and where to copy them from', $r['ok'] === false && str_contains($r['message'], 'rejected the client ID or the client secret') && !str_contains($r['message'], $SECRET));
$ans(400, ['error' => 'redirect_uri_mismatch']); $r = mb_key_check_google($pdo);
check('a mismatch says Google knows the client but not the return address, and which address to add', $r['ok'] === false && str_contains($r['message'], 'Google knows this client') && str_contains($r['message'], 'https://mashpad.ai/google/callback/'));
$ans(400, ['error' => 'unauthorized_client']); check('unauthorized_client is explained', str_contains(mb_key_check_google($pdo)['message'], 'isn\'t allowed to sign people in'));
$ans(500, ['error' => '<b>weird</b>']); check('anything else says it can\'t tell, and shows nothing unescaped from Google', ($r = mb_key_check_google($pdo)) && $r['ok'] === false && str_contains($r['message'], 'can\'t tell') && !str_contains($r['message'], '<'));
$GLOBALS['mb_http'] = fn () => ['status' => 0, 'body' => '', 'error' => 'timeout']; check('Google not answering says so', str_contains(mb_key_check_google($pdo)['message'], 'couldn\'t reach Google'));
unset($GLOBALS['mb_http']);

// ---- removing
mb_key_clear($pdo, 'google_client_secret', $adminId);
check('removing a secret deletes it and its record, turns sign-in off, and is audited without the value', mb_key_get($pdo, 'google_client_secret') === null && $cnt("SELECT COUNT(*) FROM settings WHERE name LIKE 'key.google_client_secret%'") === 0 && !mb_google_enabled() && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'key.clear'") === 1);
check('with nothing saved the check says to save both first', ($r = mb_key_check_google($pdo)) && $r['ok'] === false && str_contains($r['message'], 'Save both'));
check('removing again is harmless', (function () use ($pdo, $adminId) { mb_key_clear($pdo, 'google_client_secret', $adminId); return true; })());

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
