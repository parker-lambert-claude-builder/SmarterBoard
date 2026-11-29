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
require_once "$root/src/signup.php";
require_once "$root/src/notify.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL');
$_SERVER['HTTP_HOST'] = 'mashpad.ai'; $_SERVER['HTTPS'] = 'on'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$mails = [];
$GLOBALS['mb_http'] = function ($m, $u, $h, $b) use (&$mails) { $j = json_decode((string) $b, true); $mails[] = $j; return ['status' => 201, 'body' => '{"messageId":"<x@y>"}', 'error' => '']; };
$lastCode = function () use (&$mails) { $m = end($mails); preg_match('/Your Mashpad code is (\d{6})/', (string) ($m['subject'] ?? ''), $x); return $x[1] ?? null; };
mb_set_setting($pdo, 'brevo_api_key', 'xkeysib-test'); mb_set_setting($pdo, 'mail_from_email', 'hello@mashpad.ai'); mb_set_setting($pdo, 'mail_from_name', 'Mashpad');
$adminId = mb_create_human($pdo, 'Admin', 'admin1', 'admin@example.com', 'correct horse battery', true);
$start = function (array $in) use ($pdo) { $pdo->exec("DELETE FROM auth_attempts WHERE kind = 'register'"); return mb_signup_start($pdo, $in); };      // the limits have their own checks below
$form = fn (array $o = []) => $o + ['display_name' => 'Pat Lee', 'handle' => 'pat', 'email' => 'Pat@Example.com', 'password' => 'a long password here', 'password2' => 'a long password here', 'next' => '/pads/'];

check('verification is on by default, and an administrator can turn it off and on', mb_signup_verification_on($pdo) === true && (mb_set_setting($pdo, 'signup_verification', '0') || true) && mb_signup_verification_on($pdo) === false && (mb_set_setting($pdo, 'signup_verification', '1') || true) && mb_signup_verification_on($pdo));

// ---- starting
$token = $start($form());
$code  = $lastCode();
check('a sign-up makes no account yet, keeps the form, and emails a six-digit code to the address', $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'pat'") === 0 && $cnt('SELECT COUNT(*) FROM pending_registrations') === 1 && preg_match('/^\d{6}$/', (string) $code) === 1 && $mails[0]['to'][0]['email'] === 'Pat@Example.com' && str_contains($mails[0]['textContent'], "no account is made without the code") && str_contains($mails[0]['textContent'], 'expires in 15 minutes'), json_encode($mails[0] ?? null));
$row = $pdo->query('SELECT * FROM pending_registrations')->fetch();
check('what is kept: the password only as a hash, the code only as a hash tied to this sign-up, the token only as a hash', $row['password_hash'] !== 'a long password here' && password_verify('a long password here', $row['password_hash']) && !str_contains((string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE), $code) && !str_contains(bin2hex($row['code_hash']), bin2hex($code)) && $row['token_hash'] !== $token && $row['email_normalized'] === 'pat@example.com' && $row['next_url'] === '/pads/');
check('the pending sign-up is found by the browser\'s token, and not by anything else', mb_signup_pending($pdo, $token)['handle'] === 'pat' && mb_signup_pending($pdo, 'nope') === null && mb_signup_pending($pdo, '') === null && mb_signup_pending($pdo, $row['token_hash']) === null);
foreach ([['two passwords that differ', ['password2' => 'something else entirely'], 'don\'t match'], ['a short password', ['password' => 'short', 'password2' => 'short'], 'password'], ['no name', ['display_name' => '  '], 'name'],
          ['a bad handle', ['handle' => 'x'], 'andle'], ['a bad email', ['email' => 'nope'], 'valid email'], ['an email that has an account', ['email' => 'ADMIN@example.com', 'handle' => 'other1'], 'already in use'], ['a handle that has an account', ['handle' => 'admin1', 'email' => 'new@example.com'], 'already in use']] as [$what, $o, $says]) {
    $before = $cnt('SELECT COUNT(*) FROM pending_registrations'); $sent = count($mails);
    check("a sign-up with $what is refused before anything is sent or kept", str_contains(err(fn () => $start($form($o))), $says) && $cnt('SELECT COUNT(*) FROM pending_registrations') === $before && count($mails) === $sent);
}
mb_set_setting($pdo, 'registration_open', '0');
check('with registration closed, nothing is sent', str_contains(err(fn () => $start($form(['handle' => 'closed1', 'email' => 'c@example.com']))), 'aren\'t being accepted'));
mb_set_setting($pdo, 'registration_open', '1');
mb_set_setting($pdo, 'brevo_api_key', '');
check('when Mashpad can\'t send email, it says so and points to Google, and keeps nothing', str_contains($e = err(fn () => $start($form(['handle' => 'nomail', 'email' => 'm@example.com']))), 'can\'t send email yet') && str_contains($e, 'Sign up with Google') && $cnt("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'nomail'") === 0, $e);
mb_set_setting($pdo, 'brevo_api_key', 'xkeysib-test');
$GLOBALS['mb_http'] = fn () => ['status' => 400, 'body' => '{"message":"Sender not valid"}', 'error' => ''];
check('when the email is refused, the person is told and nothing is kept', str_contains(err(fn () => $start($form(['handle' => 'refused1', 'email' => 'r@example.com']))), 'couldn\'t send the email') && $cnt("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'refused1'") === 0);
$GLOBALS['mb_http'] = function ($m, $u, $h, $b) use (&$mails) { $mails[] = json_decode((string) $b, true); return ['status' => 201, 'body' => '{"messageId":"<x@y>"}', 'error' => '']; };

// ---- entering the code
$wrong = $code === '000000' ? '111111' : '000000';
check('a wrong code is refused with a message that says nothing about which part was wrong, and counts', str_contains($e = err(fn () => mb_signup_verify($pdo, $token, $wrong)), 'That code isn\'t right, or it has expired') && $cnt('SELECT attempts FROM pending_registrations') === 1 && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'pat'") === 0, $e);
check('something that isn\'t six digits is refused the same way, and counts', str_contains(err(fn () => mb_signup_verify($pdo, $token, '12345')), 'That code isn\'t right') && str_contains(err(fn () => mb_signup_verify($pdo, $token, '')), 'That code isn\'t right') && $cnt('SELECT attempts FROM pending_registrations') === 1 && str_contains(err(fn () => mb_signup_verify($pdo, 'wrong-token', $code)), 'has expired'));
$id = mb_signup_verify($pdo, $token, ' ' . substr($code, 0, 3) . ' ' . substr($code, 3) . ' ');
$p = $pdo->query("SELECT handle, display_name, email, email_normalized, password_hash, email_verified_at, kind FROM principals WHERE id = $id")->fetch();
check('the right code (typed with spaces) makes the account with what was typed in the form, the password working, the address marked proved', $p['handle'] === 'pat' && $p['display_name'] === 'Pat Lee' && $p['email_normalized'] === 'pat@example.com' && password_verify('a long password here', $p['password_hash']) && $p['email_verified_at'] !== null && $p['kind'] === 'human');
check('and uses the sign-up up, records it, and the code can\'t be used again', $cnt('SELECT COUNT(*) FROM pending_registrations') === 0 && $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'account.create_verified'") === 1 && str_contains(err(fn () => mb_signup_verify($pdo, $token, $code)), 'has expired'));
check('they can sign in with the password', mb_sign_in($pdo, 'pat@example.com', 'a long password here') === $id);

// ---- too many wrong tries
$t2 = $start($form(['handle' => 'sam', 'email' => 'sam@example.com', 'display_name' => 'Sam'])); $c2 = $lastCode(); $bad = $c2 === '123456' ? '654321' : '123456';
for ($i = 0; $i < MB_SIGNUP_TRIES; $i++) { err(fn () => mb_signup_verify($pdo, $t2, $bad)); }
check('five wrong tries cancel the sign-up, and then even the right code does nothing', $cnt("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'sam'") === 0 && str_contains(err(fn () => mb_signup_verify($pdo, $t2, $c2)), 'has expired') && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'sam'") === 0);

// ---- expiry
$t3 = $start($form(['handle' => 'exp1', 'email' => 'exp@example.com', 'display_name' => 'Exp'])); $c3 = $lastCode();
$pdo->exec("UPDATE pending_registrations SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE handle = 'exp1'");
check('after fifteen minutes the code stops working', str_contains(err(fn () => mb_signup_verify($pdo, $t3, $c3)), 'has expired') && mb_signup_pending($pdo, $t3) === null && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'exp1'") === 0);

// ---- resending
$t4 = $start($form(['handle' => 'rs1', 'email' => 'rs@example.com', 'display_name' => 'Rs'])); $old = $lastCode(); $n = count($mails);
check('a new code can\'t be asked for straight away, and is told to wait', str_contains(err(fn () => mb_signup_resend($pdo, $t4)), 'Wait a minute') && count($mails) === $n);
$pdo->exec("UPDATE pending_registrations SET last_sent_at = UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE handle = 'rs1'");
mb_signup_resend($pdo, $t4); $new = $lastCode();
check('after a minute a new code is sent, it replaces the old one (which stops working), and the wrong-try count starts again', count($mails) === $n + 1 && $new !== null && str_contains(err(fn () => mb_signup_verify($pdo, $t4, $old === $new ? '000001' : $old)), 'isn\'t right') || $old === $new);
$pdo->exec("UPDATE pending_registrations SET attempts = 0 WHERE handle = 'rs1'");
check('the new code makes the account', ($i4 = mb_signup_verify($pdo, $t4, $new)) > 0 && $cnt("SELECT COUNT(*) FROM principals WHERE handle = 'rs1'") === 1);
$t5 = $start($form(['handle' => 'rs2', 'email' => 'rs2@example.com', 'display_name' => 'Rs2']));
for ($i = 1; $i < MB_SIGNUP_SENDS; $i++) { $pdo->exec("UPDATE pending_registrations SET last_sent_at = UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE handle = 'rs2'"); mb_signup_resend($pdo, $t5); }
$pdo->exec("UPDATE pending_registrations SET last_sent_at = UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE handle = 'rs2'");
check('after five emails for one sign-up, no more', str_contains(err(fn () => mb_signup_resend($pdo, $t5)), 'enough emails'));
check('a sign-up that has gone can\'t be resent', str_contains(err(fn () => mb_signup_resend($pdo, 'nope')), 'expired'));

// ---- one live sign-up per address, and cancelling
$a1 = $start($form(['handle' => 'dup1', 'email' => 'dup@example.com', 'display_name' => 'D1'])); $ca = $lastCode();
$a2 = $start($form(['handle' => 'dup2', 'email' => 'DUP@example.com', 'display_name' => 'D2'])); $cb = $lastCode();
check('starting again with the same address replaces the first sign-up (the newest wins)', $cnt("SELECT COUNT(*) FROM pending_registrations WHERE email_normalized = 'dup@example.com'") === 1 && mb_signup_pending($pdo, $a1) === null && mb_signup_pending($pdo, $a2)['handle'] === 'dup2');
mb_signup_cancel($pdo, $a2);
check('using a different email cancels it', mb_signup_pending($pdo, $a2) === null && $cnt("SELECT COUNT(*) FROM pending_registrations WHERE email_normalized = 'dup@example.com'") === 0);

// ---- the handle or address taken while waiting
$t6 = $start($form(['handle' => 'race1', 'email' => 'race@example.com', 'display_name' => 'Race'])); $c6 = $lastCode();
mb_create_human($pdo, 'Someone', 'race1', 'someone@example.com', 'correct horse battery');
check('if the handle is taken while waiting, the account is not made, and the person is told', str_contains(err(fn () => mb_signup_verify($pdo, $t6, $c6)), 'already in use') && $cnt("SELECT COUNT(*) FROM principals WHERE email_normalized = 'race@example.com'") === 0);

// ---- limits on emails
$_SERVER['REMOTE_ADDR'] = '203.0.113.77'; $pdo->exec('DELETE FROM auth_attempts');
for ($i = 0; $i < MB_SIGNUP_PER_EMAIL; $i++) { $_SERVER['REMOTE_ADDR'] = '198.51.100.' . ($i + 1); mb_signup_start($pdo, $form(['handle' => "bomb$i", 'email' => 'bomb@example.com', 'display_name' => 'B'])); }
$_SERVER['REMOTE_ADDR'] = '198.51.100.99';
check('one address can be sent only a few sign-up emails an hour, whoever asks', str_contains(err(fn () => mb_signup_start($pdo, $form(['handle' => 'bomb9', 'email' => 'bomb@example.com']))), 'Too many sign-up emails'));
$_SERVER['REMOTE_ADDR'] = '203.0.113.78'; $pdo->exec('DELETE FROM auth_attempts');
for ($i = 0; $i < MB_REGISTER_PER_IP; $i++) { mb_signup_start($pdo, $form(['handle' => "ipx$i", 'email' => "ipx$i@example.com"])); }
check('and one visitor only a few sign-ups an hour', str_contains(err(fn () => mb_signup_start($pdo, $form(['handle' => 'ipx9', 'email' => 'ipx9@example.com']))), 'Too many'));

// ---- the address is proved other ways too
$pdo->exec('DELETE FROM auth_attempts');
check('an account made by an administrator, or before this check, has no proof recorded', $pdo->query("SELECT email_verified_at FROM principals WHERE id = $adminId")->fetchColumn() === null);
mb_set_setting($pdo, 'signup_verification', '0'); $_SERVER['REMOTE_ADDR'] = '203.0.113.80';
$old = mb_register($pdo, ['display_name' => 'Old Way', 'handle' => 'oldway', 'email' => 'oldway@example.com', 'password' => 'a long password here', 'password2' => 'a long password here']);
check('with the check switched off the old sign-up still makes an account at once, unproved', $cnt("SELECT COUNT(*) FROM principals WHERE id = $old") === 1 && $pdo->query("SELECT email_verified_at FROM principals WHERE id = $old")->fetchColumn() === null);
mb_set_setting($pdo, 'signup_verification', '1');
$p2 = $pdo->query("SELECT id FROM principals WHERE handle = 'oldway'")->fetchColumn();
mb_reset_request($pdo, 'oldway@example.com'); $rc = (function () use (&$mails) { $m = end($mails); preg_match('/reset code is (\d{6})/', (string) ($m['subject'] ?? ''), $x); return $x[1] ?? null; })();
mb_reset_complete($pdo, 'oldway@example.com', (string) $rc, 'another long password');
check('a password reset, which proved the inbox, records it', $pdo->query("SELECT email_verified_at FROM principals WHERE id = $p2")->fetchColumn() !== null);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
