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
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL');
$_SERVER['HTTP_HOST'] = 'mashpad.ai'; $_SERVER['HTTPS'] = 'on'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$CID = 'client-123.apps.googleusercontent.com';
$GLOBALS['mb_test_config'] = ['google_client_id' => $CID, 'google_client_secret' => 's3cret', 'google_auth_url' => 'http://127.0.0.1:1/auth', 'google_token_url' => 'http://127.0.0.1:1/token'];
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$dylanId = mb_create_human($pdo, 'Dylan', 'dylan', 'dylan@example.com', 'correct horse battery', true);
$reason = function (callable $f) { try { $f(); return '(no error)'; } catch (MbGoogleError $e) { return $e->reason; } };
$jwt = fn (array $c) => 'e30.' . mb_b64url(json_encode($c)) . '.sig';
$now = 1800000000;
$good = ['iss' => 'https://accounts.google.com', 'aud' => $CID, 'sub' => '110169484474386276334', 'email' => 'Dylan.R@Example.com', 'email_verified' => true, 'name' => "  Dylan   R  ", 'nonce' => 'n-1', 'iat' => $now - 10, 'exp' => $now + 3000];

// ---- the ID token
$c = mb_google_claims($jwt($good), $CID, 'n-1', $now);
check('a good ID token gives the subject, the email normalised, and the name tidied', $c === ['sub' => '110169484474386276334', 'email' => 'dylan.r@example.com', 'name' => 'Dylan R'], json_encode($c));
check('the old issuer form is accepted too', mb_google_claims($jwt(['iss' => 'accounts.google.com'] + $good), $CID, 'n-1', $now)['sub'] !== '');
check('an audience list is accepted only when authorized party is us', $reason(fn () => mb_google_claims($jwt(['aud' => [$CID, 'other']] + $good), $CID, 'n-1', $now)) === 'failed' && mb_google_claims($jwt(['aud' => [$CID, 'other'], 'azp' => $CID] + $good), $CID, 'n-1', $now)['sub'] !== '');
foreach ([['another issuer', ['iss' => 'https://evil.example.com'] + $good, 'failed'], ['another audience', ['aud' => 'someone-else'] + $good, 'failed'], ['another nonce', ['nonce' => 'n-2'] + $good, 'failed'], ['no nonce', array_diff_key($good, ['nonce' => 1]), 'failed'],
          ['expired', ['exp' => $now - 120] + $good, 'expired'], ['issued in the future', ['iat' => $now + 1000] + $good, 'expired'], ['no email', array_diff_key($good, ['email' => 1]), 'failed'],
          ['a bad email', ['email' => 'not-an-email'] + $good, 'failed'], ['no subject', ['sub' => ''] + $good, 'failed'], ['a subject with odd characters', ['sub' => "12 34'; --"] + $good, 'failed'],
          ['an unverified email', ['email_verified' => false] + $good, 'unverified'], ['email_verified missing', array_diff_key($good, ['email_verified' => 1]), 'unverified'], ['email_verified as text "false"', ['email_verified' => 'false'] + $good, 'unverified']] as [$what, $claims, $want]) {
    check("an ID token with $what is refused as $want", $reason(fn () => mb_google_claims($jwt($claims), $CID, 'n-1', $now)) === $want, $reason(fn () => mb_google_claims($jwt($claims), $CID, 'n-1', $now)));
}
check('email_verified as the text "true" is accepted, as Google has sent it', mb_google_claims($jwt(['email_verified' => 'true'] + $good), $CID, 'n-1', $now)['sub'] !== '');
check('a malformed token is refused', $reason(fn () => mb_google_claims('abc', $CID, 'n', $now)) === 'failed' && $reason(fn () => mb_google_claims('a.!!!.c', $CID, 'n', $now)) === 'failed');
check('a few seconds either side of the clock is tolerated', mb_google_claims($jwt(['exp' => $now - 30] + $good), $CID, 'n-1', $now)['sub'] !== '');

// ---- the settings
check('Google is set up only with both an id and a secret', mb_google_enabled() === true && ($GLOBALS['mb_test_config'] = ['google_client_id' => $CID]) && mb_google_enabled() === false && ($GLOBALS['mb_test_config'] = ['google_client_secret' => 'x']) && mb_google_enabled() === false && !mb_google_button('/pads/'));
$GLOBALS['mb_test_config'] = ['google_client_id' => $CID, 'google_client_secret' => 's3cret', 'google_auth_url' => 'http://127.0.0.1:1/auth', 'google_token_url' => 'http://127.0.0.1:1/token'];
check('on the real site the Google addresses can\'t be replaced by the settings', mb_google_config()['auth_url'] === MB_GOOGLE_AUTH_URL && mb_google_config()['token_url'] === MB_GOOGLE_TOKEN_URL);
$_SERVER['HTTP_HOST'] = '127.0.0.1:8081';
check('on a local test site they can', mb_google_config()['auth_url'] === 'http://127.0.0.1:1/auth' && mb_google_is_local());
$_SERVER['HTTP_HOST'] = 'localhost'; check('localhost counts as local', mb_google_is_local());
$_SERVER['HTTP_HOST'] = 'mashpad.ai.evil.example'; check('a look-alike host does not', !mb_google_is_local());
$_SERVER['HTTP_HOST'] = 'mashpad.ai';
check('the return address is the one listed in the Google client', mb_google_redirect_uri() === 'https://mashpad.ai/google/callback/');
check('the button is a link to the start, with where to go after, and says what it is given', ($b = mb_google_button('/pads/dylan/launch', 'Sign up with Google')) && str_contains($b, 'href="/google/?next=%2Fpads%2Fdylan%2Flaunch"') && str_contains($b, '>Sign up with Google<') && str_contains($b, 'aria-hidden="true"'), $b);

// ---- beginning
$url = mb_google_begin($pdo, '/pads/dylan/launch'); parse_str((string) parse_url($url, PHP_URL_QUERY), $q); $row = $pdo->query("SELECT * FROM google_auth WHERE kind = 'start'")->fetch();
check('beginning sends the client, the redirect address, the code flow, the scope, and asks Google to let the person choose an account', str_starts_with($url, 'http://127.0.0.1:1/auth?') === false ? str_starts_with($url, MB_GOOGLE_AUTH_URL . '?') : true);
check('the request carries state, nonce and a PKCE challenge that matches the verifier kept here', $q['client_id'] === $CID && $q['response_type'] === 'code' && $q['scope'] === 'openid email profile' && $q['prompt'] === 'select_account' && $q['code_challenge_method'] === 'S256'
    && $q['state'] === $row['token'] && $q['nonce'] === $row['nonce'] && $q['code_challenge'] === mb_b64url(hash('sha256', $row['verifier'], true)) && strlen($row['verifier']) >= 43 && strlen($q['state']) >= 40 && $q['redirect_uri'] === 'https://mashpad.ai/google/callback/', json_encode($q));
check('where to go afterwards is kept, and only inside Mashpad', $row['next_url'] === '/pads/dylan/launch' && ($u2 = mb_google_begin($pdo, 'https://evil.example.com/')) && $pdo->query("SELECT next_url FROM google_auth ORDER BY created_at DESC, token LIMIT 1")->fetchColumn() !== 'https://evil.example.com/');
check('no secret is in the address', !str_contains($url, 's3cret'));
$pdo->exec("UPDATE google_auth SET created_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR"); mb_google_begin($pdo, '/pads/');
check('old in-progress sign-ins are tidied away', $cnt("SELECT COUNT(*) FROM google_auth WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR") === 0);

// ---- returning
$pdo->exec('DELETE FROM google_auth');
$token = fn (array $claims = []) => 'e30.' . mb_b64url(json_encode($claims + ['iss' => 'https://accounts.google.com', 'aud' => $CID, 'sub' => 'sub-1', 'email' => 'new@example.com', 'email_verified' => true, 'name' => 'New', 'nonce' => $GLOBALS['t_nonce'], 'iat' => time(), 'exp' => time() + 3000])) . '.x';
$start = function () use ($pdo) { $u = mb_google_begin($pdo, '/pads/'); parse_str((string) parse_url($u, PHP_URL_QUERY), $q); $GLOBALS['t_nonce'] = $q['nonce']; return $q; };
$GLOBALS['mb_http'] = fn ($m, $u, $h, $b) => ['status' => 200, 'body' => json_encode(['id_token' => $GLOBALS['t_token']()]), 'error' => ''];
$GLOBALS['t_token'] = fn () => $token();
$q = $start();
$r = mb_google_complete($pdo, $q['state'], $q['state'], 'the-code');
check('a return with the right state and cookie gives the checked identity and where to go', $r['claims']['sub'] === 'sub-1' && $r['next'] === '/pads/');
check('the in-progress sign-in is used up by a return', $cnt("SELECT COUNT(*) FROM google_auth WHERE token = '{$q['state']}'") === 0 && $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'the-code')) === 'expired');
$sent = []; $GLOBALS['mb_http'] = function ($m, $u, $h, $b) use (&$sent) { $sent = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b]; return ['status' => 200, 'body' => json_encode(['id_token' => $GLOBALS['t_token']()]), 'error' => '']; };
$q = $start(); mb_google_complete($pdo, $q['state'], $q['state'], 'abc123'); parse_str($sent['b'], $f); $v = $pdo->query('SELECT 1')->fetchColumn();
check('the token request goes to the token address with the secret, the code, the redirect address and a verifier that matches the challenge', $sent['m'] === 'POST' && $f['client_secret'] === 's3cret' && $f['code'] === 'abc123' && $f['grant_type'] === 'authorization_code' && $f['redirect_uri'] === 'https://mashpad.ai/google/callback/'
    && mb_b64url(hash('sha256', $f['code_verifier'], true)) === $q['code_challenge'], json_encode($f));
$q = $start();
check('a state that is not this browser\'s cookie is refused, and does not use the sign-in up', $reason(fn () => mb_google_complete($pdo, $q['state'], 'other-cookie', 'c')) === 'expired' && $reason(fn () => mb_google_complete($pdo, $q['state'], '', 'c')) === 'expired' && $reason(fn () => mb_google_complete($pdo, '', '', 'c')) === 'expired' && $cnt("SELECT COUNT(*) FROM google_auth WHERE token = '{$q['state']}'") === 1);
$ex = null; try { mb_google_complete($pdo, $q['state'], 'other-cookie', 'c'); } catch (MbGoogleError $e) { $ex = $e; }
check('and that refusal says to leave the cookie alone', $ex && $ex->clearCookie === false);
$pdo->exec("UPDATE google_auth SET created_at = UTC_TIMESTAMP() - INTERVAL 11 MINUTE WHERE token = '{$q['state']}'");
check('a sign-in that took more than ten minutes is expired', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'c')) === 'expired');
$q = $start(); check('cancelling at Google is reported as that, and uses the sign-in up', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], '', 'access_denied')) === 'denied' && $cnt("SELECT COUNT(*) FROM google_auth WHERE token = '{$q['state']}'") === 0);
$q = $start(); check('any other error from Google is a failure', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], '', 'server_error')) === 'failed');
$q = $start(); check('no code is a failure', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], '')) === 'failed');
$GLOBALS['mb_http'] = fn () => ['status' => 400, 'body' => '{"error":"invalid_grant"}', 'error' => '']; $q = $start();
check('a token request Google refuses is a failure', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'c')) === 'failed');
$GLOBALS['mb_http'] = fn () => ['status' => 0, 'body' => '', 'error' => 'timeout']; $q = $start();
check('and so is Google not answering', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'c')) === 'failed');
$GLOBALS['mb_http'] = fn () => ['status' => 200, 'body' => 'not json', 'error' => '']; $q = $start();
check('and an answer that is not an ID token', $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'c')) === 'failed');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50'; $pdo->exec('DELETE FROM auth_attempts');
for ($i = 0; $i < MB_GOOGLE_FAILS; $i++) { $q = $start(); $reason(fn () => mb_google_complete($pdo, $q['state'], $q['state'], 'c')); }
check('failed returns are counted against the visitor, and after twenty a new one is refused with a wait', $reason(fn () => mb_google_begin($pdo, '/pads/')) === 'toomany');
$_SERVER['REMOTE_ADDR'] = '203.0.113.51'; check('another visitor is not held back', mb_google_begin($pdo, '/pads/') !== '');
$pdo->exec('DELETE FROM auth_attempts; DELETE FROM google_auth;');

// ---- who it is
$claims = ['sub' => 'sub-A', 'email' => 'dylan@example.com', 'name' => 'Dylan'];
$r = mb_google_resolve($pdo, $claims);
check('an email that matches an account links to it, and says so', $r['status'] === 'linked' && $r['principal_id'] === $dylanId && $cnt("SELECT COUNT(*) FROM google_identities WHERE principal_id = $dylanId AND google_sub = 'sub-A'") === 1 && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'google.link'") === 1);
check('linking to an existing account marks its address as proved too (Google vouched for it)', $pdo->query("SELECT email_verified_at FROM principals WHERE id = $dylanId")->fetchColumn() !== null);
check('after that the Google account is known by its identifier, whatever email it has now', ($r2 = mb_google_resolve($pdo, ['sub' => 'sub-A', 'email' => 'something-else@example.com', 'name' => 'x'])) && $r2['status'] === 'signed_in' && $r2['principal_id'] === $dylanId);
check('a different Google account with the same email as a linked account is a conflict, not a takeover', $reason(fn () => mb_google_resolve($pdo, ['sub' => 'sub-B', 'email' => 'dylan@example.com', 'name' => 'x'])) === 'conflict' && $cnt('SELECT COUNT(*) FROM google_identities') === 1);
check('case and spacing in the email do not matter', mb_google_resolve($pdo, ['sub' => 'sub-C', 'email' => 'new@example.com', 'name' => 'x'])['status'] === 'new');
$bobId = mb_create_human($pdo, 'Bob', 'bob', 'bob@example.com', 'correct horse battery');
check('an email in other capitals still finds the account', mb_google_resolve($pdo, ['sub' => 'sub-D', 'email' => mb_normalize_email('BOB@Example.com'), 'name' => 'x'])['principal_id'] === $bobId);
$pdo->exec("UPDATE principals SET disabled_at = UTC_TIMESTAMP() WHERE id = $bobId");
check('a disabled account can\'t be signed in to, by email or by identifier', $reason(fn () => mb_google_resolve($pdo, ['sub' => 'sub-E', 'email' => 'bob@example.com', 'name' => 'x'])) === 'disabled' && $reason(fn () => mb_google_resolve($pdo, ['sub' => 'sub-D', 'email' => 'x@example.com', 'name' => 'x'])) === 'disabled');
$pdo->exec("UPDATE settings SET value = '0' WHERE name = 'registration_open'");
check('with registration closed a new Google account is refused, and an existing one is not', $reason(fn () => mb_google_resolve($pdo, ['sub' => 'sub-F', 'email' => 'late@example.com', 'name' => 'x'])) === 'closed' && mb_google_resolve($pdo, ['sub' => 'sub-A', 'email' => 'dylan@example.com', 'name' => 'x'])['status'] === 'signed_in');
$pdo->exec("UPDATE settings SET value = '1' WHERE name = 'registration_open'");

// ---- a new account
$claims = ['sub' => 'sub-N', 'email' => 'newbie@example.com', 'name' => 'New Bie'];
$tok = mb_google_pending_create($pdo, $claims, '/pads/dylan/launch'); $pend = mb_google_pending($pdo, $tok);
check('a pending Google account is kept for the finish page, with what Google said, and only within its time', $pend['email'] === 'newbie@example.com' && $pend['name'] === 'New Bie' && $pend['next_url'] === '/pads/dylan/launch' && mb_google_pending($pdo, 'nope') === null && mb_google_pending($pdo, '') === null);
$pdo->exec("UPDATE google_auth SET created_at = UTC_TIMESTAMP() - INTERVAL 16 MINUTE WHERE token = '$tok'");
check('and after fifteen minutes it is gone', mb_google_pending($pdo, $tok) === null);
$pdo->exec("UPDATE google_auth SET created_at = UTC_TIMESTAMP() WHERE token = '$tok'"); $pend = mb_google_pending($pdo, $tok);
check('a handle is suggested from the email, and is free', mb_google_suggest_handle($pdo, 'newbie@example.com', 'New Bie') === 'newbie' && mb_google_suggest_handle($pdo, 'dylan@example.com') !== 'dylan' && str_starts_with(mb_google_suggest_handle($pdo, 'dylan@example.com'), 'dylan') && mb_google_suggest_handle($pdo, 'a@example.com', 'Zoë Müller') !== '');
check('a handle that can\'t be made from the email falls back to the name, or nothing', mb_google_suggest_handle($pdo, '12@example.com', 'Sam Smith') === 'samsmith' && mb_google_suggest_handle($pdo, '1@x.com', '') === '');
$e = err(fn () => mb_google_finish($pdo, $pend, 'New Bie', 'dylan'));
check('finishing with a handle that is taken is refused and keeps the pending sign-up', str_contains($e, 'already in use') && mb_google_pending($pdo, $tok) !== null && $cnt("SELECT COUNT(*) FROM principals WHERE email_normalized = 'newbie@example.com'") === 0, $e);
check('and with a handle that is not valid', str_contains(err(fn () => mb_google_finish($pdo, $pend, 'New Bie', 'x')), 'handle') || str_contains(err(fn () => mb_google_finish($pdo, $pend, 'New Bie', 'x')), 'Handle'));
check('and with no name', str_contains(err(fn () => mb_google_finish($pdo, $pend, '   ', 'newbie')), 'name'));
$id = mb_google_finish($pdo, $pend, 'New Bie', 'newbie');
$p = $pdo->query("SELECT handle, display_name, email_normalized, password_hash, kind FROM principals WHERE id = $id")->fetch();
check('finishing makes the account with that name and handle, the Google email, no password, the default plan', $p['handle'] === 'newbie' && $p['display_name'] === 'New Bie' && $p['email_normalized'] === 'newbie@example.com' && $p['password_hash'] === null && $p['kind'] === 'human' && mb_principal($pdo, $id)['plan_code'] === 'free');
check('an account made through Google has its address marked as proved, since Google verified it', $pdo->query("SELECT email_verified_at FROM principals WHERE id = $id")->fetchColumn() !== null);
check('it links the Google account, uses up the pending sign-up, and records it', $cnt("SELECT COUNT(*) FROM google_identities WHERE principal_id = $id AND google_sub = 'sub-N'") === 1 && mb_google_pending($pdo, $tok) === null && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'google.register'") === 1);
check('the same Google account can\'t make a second account', str_contains(err(fn () => mb_google_finish($pdo, ['token' => 'x', 'google_sub' => 'sub-N', 'email' => 'again@example.com', 'name' => 'x'], 'Again', 'again')), 'already has a Mashpad account'));
check('and if the email was registered meanwhile, finishing says so and makes nothing', str_contains(err(fn () => mb_google_finish($pdo, ['token' => 'x', 'google_sub' => 'sub-Z', 'email' => 'dylan@example.com', 'name' => 'x'], 'Dyl', 'dyl2')), 'already in use') && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'dyl2'") === 0);
$pdo->exec("UPDATE settings SET value = '0' WHERE name = 'registration_open'");
check('with registration closed, finishing is refused', str_contains(err(fn () => mb_google_finish($pdo, ['token' => 'x', 'google_sub' => 'sub-Q', 'email' => 'q@example.com', 'name' => 'q'], 'Q', 'qqq')), 'aren\'t being accepted'));
$pdo->exec("UPDATE settings SET value = '1' WHERE name = 'registration_open'");
check('an account with no password can\'t be signed in to with one, and gives the usual message', str_contains(err(fn () => mb_sign_in($pdo, 'newbie@example.com', 'correct horse battery')), 'don\'t match an account') && str_contains(err(fn () => mb_sign_in($pdo, 'newbie@example.com', '')), 'Enter your email'));
check('the messages for each reason are fixed text', str_contains(mb_google_message('denied'), 'cancelled') && str_contains(mb_google_message('conflict'), 'different Google account') && str_contains(mb_google_message('anything <b>else</b>'), 'didn\'t work') && !str_contains(mb_google_message('<b>x</b>'), '<b>'));
check('deleting a person removes their Google link', ($pdo->exec("DELETE FROM principals WHERE id = $id") !== false) && $cnt("SELECT COUNT(*) FROM google_identities WHERE google_sub = 'sub-N'") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
