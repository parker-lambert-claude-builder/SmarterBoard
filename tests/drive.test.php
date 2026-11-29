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
require_once "$root/src/drive.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL');
$_SERVER['HTTP_HOST'] = 'mashpad.ai'; $_SERVER['HTTPS'] = 'on'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$CID = 'client-123.apps.googleusercontent.com';
$GLOBALS['mb_test_config'] = ['google_client_id' => $CID, 'google_client_secret' => 's3cret'];
$plusId = mb_create_human($pdo, 'Plus Person', 'plusy', 'plusy@example.com', 'correct horse battery', false, 'plus'); $freeId = mb_create_human($pdo, 'Free Person', 'freebie', 'free@example.com', 'correct horse battery');
$P = fn (int $id) => mb_principal($pdo, $id); $plus = $P($plusId); $free = $P($freeId);
$reason = function (callable $f) { try { $f(); return '(no error)'; } catch (MbGoogleError $e) { return $e->reason; } };

// ---- the plan
check('storage follows the plan\'s uploads switch: Plus has it, Free does not', mb_drive_allowed($pdo, $plus) === true && mb_drive_allowed($pdo, $free) === false);

// ---- beginning
$r1 = $reason(fn () => mb_drive_begin($pdo, $free, '/storage/')); $GLOBALS['mb_test_config'] = []; $r2 = $reason(fn () => mb_drive_begin($pdo, $plus, '/storage/')); $GLOBALS['mb_test_config'] = ['google_client_id' => $CID, 'google_client_secret' => 's3cret'];
check('a Free account can\'t begin, and neither can anyone when Google isn\'t set up', $r1 === 'plan' && $r2 === 'unset', "$r1 / $r2");
$url = mb_drive_begin($pdo, $plus, '/storage/'); parse_str((string) parse_url($url, PHP_URL_QUERY), $q); $row = $pdo->query("SELECT * FROM google_auth WHERE kind = 'drive'")->fetch();
check('beginning asks for the Drive folder permission and the email only, with lasting access, and PKCE, state and nonce', $q['scope'] === 'openid email https://www.googleapis.com/auth/drive.file' && $q['access_type'] === 'offline' && $q['prompt'] === 'consent select_account' && $q['include_granted_scopes'] === 'false'
    && $q['redirect_uri'] === 'https://mashpad.ai/google/callback/' && $q['state'] === $row['token'] && $q['nonce'] === $row['nonce'] && $q['code_challenge'] === mb_b64url(hash('sha256', $row['verifier'], true)) && (int) $row['principal_id'] === $plusId && $row['next_url'] === '/storage/', json_encode($q));
check('it does not ask for anything wider than drive.file, or for sign-in profile data', !str_contains($q['scope'], 'drive ') && !str_ends_with($q['scope'], '/auth/drive') && !str_contains($q['scope'], 'profile') && !str_contains($q['scope'], 'spreadsheets'));

// ---- the return, with the fake Drive
$state = ['next' => 1, 'folders' => [], 'refresh' => [], 'revoked' => [], 'calls' => []];
$GLOBALS['mb_http'] = function ($m, $u, $h, $b) use (&$state) {
    $state['calls'][] = [$m, $u];
    if (str_contains($u, 'token')) {
        parse_str((string) $b, $f);
        if (($f['grant_type'] ?? '') === 'refresh_token') { return in_array($f['refresh_token'], $state['refresh'], true) ? ['status' => 200, 'body' => json_encode(['access_token' => 'ya29.drive-' . ++$state['next'], 'expires_in' => 3599]), 'error' => ''] : ['status' => 400, 'body' => '{"error":"invalid_grant"}', 'error' => '']; }
        $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'client-123.apps.googleusercontent.com', 'sub' => 'g-777', 'email' => 'plusy@gmail.example', 'email_verified' => true, 'nonce' => $GLOBALS['t_nonce'], 'iat' => time(), 'exp' => time() + 3000];
        $out = ['access_token' => 'ya29.x', 'id_token' => 'e30.' . mb_b64url(json_encode($claims)) . '.x', 'scope' => $GLOBALS['t_scope'] ?? 'openid email https://www.googleapis.com/auth/drive.file'];
        if (empty($GLOBALS['t_norefresh'])) { $rt = '1//refresh-' . ++$state['next'] . '-SECRETVALUE'; $state['refresh'][] = $rt; $out['refresh_token'] = $rt; }
        return ['status' => 200, 'body' => json_encode($out), 'error' => ''];
    }
    if (str_contains($u, 'revoke')) { parse_str((string) $b, $f); $state['revoked'][] = $f['token'] ?? ''; return ['status' => 200, 'body' => '{}', 'error' => '']; }
    if (str_contains($u, '/files')) {
        if (!str_contains(implode(' ', $h), 'Bearer ya29.drive-')) { return ['status' => 401, 'body' => '{}', 'error' => '']; }
        if (!empty($GLOBALS['t_drive_fail'])) { return ['status' => 403, 'body' => '{"error":{"message":"disabled"}}', 'error' => '']; }
        $path = (string) parse_url($u, PHP_URL_PATH); $rest = trim(substr($path, strpos($path, '/files') + 6), '/');
        if ($m === 'GET' && $rest === '') { $hits = []; foreach ($state['folders'] as $id => $f) { if (!$f['trashed']) { $hits[] = ['id' => $id, 'name' => $f['name']]; } } return ['status' => 200, 'body' => json_encode(['files' => array_slice($hits, 0, 1)]), 'error' => '']; }
        if ($m === 'POST') { $id = 'folder-' . ++$state['next']; $j = json_decode((string) $b, true); $state['folders'][$id] = ['name' => $j['name'], 'trashed' => false]; return ['status' => 200, 'body' => json_encode(['id' => $id]), 'error' => '']; }
        if ($m === 'GET' && isset($state['folders'][$rest])) { return ['status' => 200, 'body' => json_encode(['id' => $rest, 'name' => $state['folders'][$rest]['name'], 'trashed' => $state['folders'][$rest]['trashed']]), 'error' => '']; }
        return ['status' => 404, 'body' => '{}', 'error' => ''];
    }
    return ['status' => 0, 'body' => '', 'error' => 'unexpected ' . $u];
};
$go = function (array $person, array $o = []) use ($pdo) {
    foreach ($o as $k => $v) { $GLOBALS[$k] = $v; }
    $u = mb_drive_begin($pdo, $person, '/storage/'); parse_str((string) parse_url($u, PHP_URL_QUERY), $qq); $GLOBALS['t_nonce'] = $qq['nonce'];
    return mb_google_complete($pdo, $qq['state'], $qq['state'], 'the-code');
};
$done = $go($plus);
check('the return for a connection says it is one, who began it, and carries the lasting token and the scope given', $done['kind'] === 'drive' && $done['principal_id'] === $plusId && str_contains($done['tokens']['refresh_token'], 'SECRETVALUE') && str_contains($done['tokens']['scope'], 'drive.file') && $done['claims']['email'] === 'plusy@gmail.example');
check('a sign-in return is still a sign-in, with no principal', (function () use ($pdo) { $u = mb_google_begin($pdo, '/pads/'); parse_str((string) parse_url($u, PHP_URL_QUERY), $qq); $GLOBALS['t_nonce'] = $qq['nonce']; $r = mb_google_complete($pdo, $qq['state'], $qq['state'], 'c'); return $r['kind'] === 'start' && $r['principal_id'] === null; })());

check('a return for someone else\'s connection is refused', $reason(fn () => mb_drive_connect($pdo, $free, $done)) === 'wrong' || $reason(fn () => mb_drive_connect($pdo, $P($freeId), $done)) === 'wrong');
$bad = $go($plus, ['t_scope' => 'openid email']);
check('permission to make its folder left unticked at Google is refused as that, and nothing is kept', $reason(fn () => mb_drive_connect($pdo, $plus, $bad)) === 'scope' && $cnt('SELECT COUNT(*) FROM drive_connections') === 0);
unset($GLOBALS['t_scope']); $nr = $go($plus, ['t_norefresh' => true]);
check('no lasting token is refused as that', $reason(fn () => mb_drive_connect($pdo, $plus, $nr)) === 'norefresh' && $cnt('SELECT COUNT(*) FROM drive_connections') === 0);
unset($GLOBALS['t_norefresh']);
$GLOBALS['t_drive_fail'] = true; $okTok = $go($plus);
check('if Drive refuses to make the folder (the API isn\'t turned on) the connection is not kept', $reason(fn () => mb_drive_connect($pdo, $plus, $okTok)) === 'api' && $cnt('SELECT COUNT(*) FROM drive_connections') === 0);
unset($GLOBALS['t_drive_fail']);
$ok = $go($plus); mb_drive_connect($pdo, $plus, $ok);
$s = mb_drive_status($pdo, $plusId); $raw = (string) $pdo->query("SELECT refresh_token FROM drive_connections WHERE principal_id = $plusId")->fetchColumn();
check('connecting makes the Mashpad folder, and the status names the Google account, the folder and a link to it', $s['email'] === 'plusy@gmail.example' && str_starts_with((string) $s['folder_id'], 'folder-') && $s['folder_url'] === 'https://drive.google.com/drive/folders/' . $s['folder_id'] && $s['last_ok'] !== null && count($state['folders']) === 1 && array_values($state['folders'])[0]['name'] === 'Mashpad');
check('the lasting token is stored sealed: not the text, not part of it, and the status never carries it', str_starts_with($raw, 'v1.') && !str_contains($raw, 'SECRETVALUE') && !str_contains($raw, 'refresh') && !str_contains(json_encode($s), 'SECRETVALUE') && !str_contains(json_encode($s), 'v1.') && mb_unseal($raw) === $ok['tokens']['refresh_token']);
check('it is recorded in the audit log without the token', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.connect' AND actor_id = $plusId") === 1 && $cnt("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%SECRETVALUE%' OR subject LIKE '%SECRETVALUE%'") === 0);
$again = $go($plus); mb_drive_connect($pdo, $plus, $again);
check('connecting again replaces the connection (one row), and finds the folder instead of making a second', $cnt('SELECT COUNT(*) FROM drive_connections') === 1 && count($state['folders']) === 1 && mb_unseal((string) $pdo->query("SELECT refresh_token FROM drive_connections")->fetchColumn()) === $again['tokens']['refresh_token']);

// ---- using it
$c = mb_drive_check($pdo, $plusId);
check('the check passes while the connection and folder are there, and updates "last checked"', $c['ok'] === true && str_contains($c['message'], 'Connected as plusy@gmail.example') && str_contains($c['message'], 'folder is there'), json_encode($c));
check('an access token is made from the sealed one, and kept for a while rather than asked for every time', ($n1 = count(array_filter($state['calls'], fn ($x) => str_contains($x[1], 'token')))) > 0 && (mb_drive_check($pdo, $plusId) !== null) && count(array_filter($state['calls'], fn ($x) => str_contains($x[1], 'token'))) === $n1);
$fid = (string) mb_drive_status($pdo, $plusId)['folder_id']; $state['folders'][$fid]['trashed'] = true;
check('a folder that has been put in the bin is reported, with what to do', ($c = mb_drive_check($pdo, $plusId)) && $c['ok'] === false && str_contains($c['message'], 'deleted or is in the bin'));
unset($state['folders'][$fid]);
check('and one that is gone', str_contains(mb_drive_check($pdo, $plusId)['message'], 'deleted or is in the bin'));
check('there is nothing to check when not connected', str_contains(mb_drive_check($pdo, $freeId)['message'], 'isn\'t connected') && mb_drive_status($pdo, $freeId) === null);

// ---- the owner ends it at Google
$state['refresh'] = []; $GLOBALS['mb_drive_tokens'] = [];             // the kept access token has run out
check('if Google has ended the connection, using it says so, forgets it, and records that Google ended it', str_contains(mb_drive_check($pdo, $plusId)['message'], 'no longer lets Mashpad in') && $cnt('SELECT COUNT(*) FROM drive_connections') === 0 && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.ended_by_google'") === 1);

// ---- disconnecting
$d = $go($plus); mb_drive_connect($pdo, $plus, $d); $rt = $d['tokens']['refresh_token']; $calls = count($state['calls']);
check('disconnecting revokes the lasting token at Google, forgets the connection, and records it', mb_drive_disconnect($pdo, $plusId) === true && in_array($rt, $state['revoked'], true) && $cnt('SELECT COUNT(*) FROM drive_connections') === 0 && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.disconnect'") === 1);
check('and leaves the folder and its files in the owner\'s Drive: nothing is deleted there', !array_filter(array_slice($state['calls'], $calls), fn ($x) => $x[0] === 'DELETE') && count($state['folders']) >= 1);
check('disconnecting when not connected says so', mb_drive_disconnect($pdo, $plusId) === false);

// ---- plan and deletion
$e = $go($plus); mb_drive_connect($pdo, $plus, $e); $pdo->exec("UPDATE principals SET plan_code = 'free' WHERE id = $plusId");
check('if the plan drops to Free the connection stays visible but nothing new can be connected', mb_drive_status($pdo, $plusId) !== null && !mb_drive_allowed($pdo, $P($plusId)) && $reason(fn () => mb_drive_begin($pdo, $P($plusId), '/storage/')) === 'plan');
$pdo->exec("UPDATE principals SET plan_code = 'plus' WHERE id = $plusId");
check('the connection goes with the account when it is deleted', ($pdo->exec("DELETE FROM principals WHERE id = $plusId") !== false) && $cnt('SELECT COUNT(*) FROM drive_connections') === 0);
check('every reason has fixed text', str_contains(mb_drive_message('scope'), 'create its own folder') && str_contains(mb_drive_message('api'), 'Is the Google Drive API turned on') && !str_contains(mb_drive_message('<b>x</b>'), '<b>'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
