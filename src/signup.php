<?php
/**
 * Mashpad — signing up with an email and password, once the email is proved.
 *
 * The sign-up form no longer makes an account. It keeps what was typed (the password only as a hash), emails a six-digit code to the address, and waits.
 * The account is made when the code is entered. So an account with an address exists only if someone showed they can read that address (or Google, which
 * hands over only addresses it has verified, vouched for it). That closes the hole in linking a Google sign-in to an account by email: nobody can hold
 * someone else's address with a password of their own. The same limits as the password reset code: 15 minutes, 5 wrong tries, a few emails an hour.
 * Turned off by the setting signup_verification = 0 (Admin > Email), and unavailable when Mashpad can't send email.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';

const MB_SIGNUP_SECONDS   = 900;     // a code is good for fifteen minutes
const MB_SIGNUP_TRIES     = 5;       // wrong guesses before the sign-up is cancelled
const MB_SIGNUP_SENDS     = 5;       // emails for one sign-up (the first and four resends)
const MB_SIGNUP_RESEND    = 60;      // seconds before another email can be asked for
const MB_SIGNUP_PER_EMAIL = 6;       // sign-up emails per address per hour
const MB_SIGNUP_COOKIE    = 'mb_regv';
const MB_SIGNUP_CONTACT   = 'hello@mashpad.ai';

/** Is a code required of new password sign-ups? On unless an administrator turned it off. */
function mb_signup_verification_on(PDO $pdo): bool
{
    return mb_setting($pdo, 'signup_verification', '1') !== '0';
}

function mb_signup_code_hash(int $id, string $code): string
{
    return hash('sha256', 'mashpad-signup:' . $id . ':' . $code, true);
}

function mb_signup_token_hash(string $token): string
{
    return hash('sha256', $token, true);
}

/** The text of the email, shared by the first send and a resend. */
function mb_signup_send(PDO $pdo, array $row, string $code): bool
{
    $tail = "If you didn't try to create a Mashpad account, ignore this email: no account is made without the code.";
    $r = mb_mail($pdo, (string) $row['email'], (string) $row['display_name'], 'Your Mashpad code is ' . $code,
        "Your Mashpad code is $code\n\nEnter it on the page where you signed up. It expires in 15 minutes.\n\n$tail",
        '<p>Your Mashpad code is <strong>' . $code . '</strong></p><p>Enter it on the page where you signed up. It expires in 15 minutes.</p><p>' . htmlspecialchars($tail, ENT_QUOTES) . '</p>');
    return $r['ok'];
}

function mb_signup_tidy(PDO $pdo): void
{
    $pdo->exec('DELETE FROM pending_registrations WHERE expires_at < UTC_TIMESTAMP()');
}

/**
 * Check the form like a sign-up, keep it, and email the code. Returns the token the browser holds. Throws MbAccountError with something the person can act on.
 * $in: display_name, handle, email, password, password2, next.
 */
function mb_signup_start(PDO $pdo, array $in): string
{
    if (!mb_registration_open($pdo)) {
        throw new MbAccountError('New accounts aren\'t being accepted right now.');
    }
    if (!mb_mail_config($pdo)['ready']) {
        throw new MbAccountError('Mashpad can\'t send email yet, so it can\'t send you a code. Sign up with Google, or write to ' . MB_SIGNUP_CONTACT . ' and we\'ll help.');
    }
    if ($wait = mb_wait_seconds($pdo, 'register', 'ip', mb_client_ip(), MB_REGISTER_WINDOW, MB_REGISTER_PER_IP, false)) {
        throw mb_too_many($wait, 'sign-up');
    }
    if ((string) ($in['password'] ?? '') !== (string) ($in['password2'] ?? '')) {
        throw new MbAccountError('The two passwords don\'t match.');
    }
    if (in_array(strtolower(trim((string) ($in['handle'] ?? ''))), mb_legacy_authors(), true)) {
        throw new MbAccountError('That handle is already used by someone posting on existing pads. Please pick another.');
    }
    // The same checks account creation makes, before anything is sent: a name, a handle, an address and a password that would be accepted, none already taken.
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['display_name'] ?? '')));
    if ($name === '' || mb_ulen($name) > 80) {
        throw new MbAccountError('Enter a name of up to 80 characters.');
    }
    $handle = mb_validate_handle((string) ($in['handle'] ?? ''));
    $email  = trim((string) ($in['email'] ?? ''));
    $normal = mb_normalize_email($email);
    if (!filter_var($normal, FILTER_VALIDATE_EMAIL) || strlen($normal) > 254) {
        throw new MbAccountError('Enter a valid email address.');
    }
    mb_validate_password((string) ($in['password'] ?? ''));
    $taken = $pdo->prepare("SELECT 1 FROM principals WHERE kind = 'human' AND (email_normalized = ? OR handle = ?)");
    $taken->execute([$normal, $handle]);
    if ($taken->fetchColumn()) {
        throw new MbAccountError('That email address or handle is already in use.');
    }
    mb_signup_tidy($pdo);
    $recent = $pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE kind = \'register\' AND email_normalized = ? AND at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $recent->execute([$normal]);
    if ((int) $recent->fetchColumn() >= MB_SIGNUP_PER_EMAIL) {
        throw new MbAccountError('Too many sign-up emails for that address. Please wait an hour and try again.');
    }
    mb_attempt($pdo, 'register', $normal, true);                    // counts the email, and the visitor
    $pdo->prepare('DELETE FROM pending_registrations WHERE email_normalized = ?')->execute([$normal]);     // one live sign-up per address: the newest
    $token = mb_random_token();
    $code  = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare('INSERT INTO pending_registrations (token_hash, email, email_normalized, display_name, handle, password_hash, next_url, code_hash, expires_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . MB_SIGNUP_SECONDS . ' SECOND)')
        ->execute([mb_signup_token_hash($token), $email, $normal, $name, $handle, password_hash((string) $in['password'], mb_password_algo()), mb_safe_next((string) ($in['next'] ?? '')), str_repeat("\0", 32)]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE pending_registrations SET code_hash = ? WHERE id = ?')->execute([mb_signup_code_hash($id, $code), $id]);
    if (!mb_signup_send($pdo, ['email' => $email, 'display_name' => $name], $code)) {
        $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?')->execute([$id]);
        throw new MbAccountError('Mashpad couldn\'t send the email just now. Check the address, and try again in a moment.');
    }
    return $token;
}

/** The waiting sign-up for this browser's token, or null. */
function mb_signup_pending(PDO $pdo, string $token): ?array
{
    if ($token === '' || strlen($token) > 100) {
        return null;
    }
    $q = $pdo->prepare('SELECT id, email, display_name, handle, next_url, attempts, sends, UNIX_TIMESTAMP(last_sent_at) AS last_sent, UNIX_TIMESTAMP(expires_at) AS expires
                          FROM pending_registrations WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()');
    $q->execute([mb_signup_token_hash($token)]);
    return $q->fetch() ?: null;
}

/** Email a new code for the same sign-up. Throws MbAccountError for "wait a moment" and "that's enough emails". */
function mb_signup_resend(PDO $pdo, string $token): void
{
    $row = mb_signup_pending($pdo, $token);
    if (!$row) {
        throw new MbAccountError('That sign-up has expired. Please start again.');
    }
    if (time() - (int) $row['last_sent'] < MB_SIGNUP_RESEND) {
        throw new MbAccountError('Wait a minute before asking for another email. The first one may take a moment to arrive; check your spam folder too.');
    }
    if ((int) $row['sends'] >= MB_SIGNUP_SENDS) {
        throw new MbAccountError('That\'s enough emails for this sign-up. Check your spam folder, or start again with a different address.');
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE pending_registrations SET code_hash = ?, attempts = 0, sends = sends + 1, last_sent_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL ' . MB_SIGNUP_SECONDS . ' SECOND WHERE id = ?')
        ->execute([mb_signup_code_hash((int) $row['id'], $code), $row['id']]);
    if (!mb_signup_send($pdo, $row, $code)) {
        throw new MbAccountError('Mashpad couldn\'t send the email just now. Try again in a moment.');
    }
}

/** Abandon a waiting sign-up (the person is using a different address). */
function mb_signup_cancel(PDO $pdo, string $token): void
{
    $pdo->prepare('DELETE FROM pending_registrations WHERE token_hash = ?')->execute([mb_signup_token_hash($token)]);
}

/**
 * Check the code and, if it is right, make the account and use the sign-up up. Every way of being wrong gives the same message. Returns the new account's id.
 * Five wrong tries cancel the sign-up outright.
 */
function mb_signup_verify(PDO $pdo, string $token, string $code): int
{
    $wrong = new MbAccountError('That code isn\'t right, or it has expired. Codes last 15 minutes and stop working after ' . MB_SIGNUP_TRIES . ' wrong tries. Check the newest email, or ask for a new one.');
    $code  = (string) preg_replace('/\D+/', '', $code);
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM pending_registrations WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
        $q->execute([mb_signup_token_hash($token)]);
        $r = $q->fetch();
        if (!$r) {
            $pdo->commit();
            throw new MbAccountError('That sign-up has expired. Please start again.');
        }
        if ((int) $r['attempts'] >= MB_SIGNUP_TRIES || strlen($code) !== 6) {
            $pdo->commit();
            throw $wrong;
        }
        if (!hash_equals((string) $r['code_hash'], mb_signup_code_hash((int) $r['id'], $code))) {
            $pdo->prepare('UPDATE pending_registrations SET attempts = attempts + 1 WHERE id = ?')->execute([$r['id']]);
            if ((int) $r['attempts'] + 1 >= MB_SIGNUP_TRIES) {
                $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?')->execute([$r['id']]);
            }
            $pdo->commit();
            throw $wrong;
        }
        $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?')->execute([$r['id']]);
        try {
            $id = mb_create_human($pdo, (string) $r['display_name'], (string) $r['handle'], (string) $r['email'], null, false, null, (string) $r['password_hash'], true);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new MbAccountError('That email address or handle was taken while you were verifying it. Please start again.');
            }
            throw $e;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->commit();                 // a refusal that already changed something (the used-up sign-up) is kept
        }
        throw $e;
    }
    mb_audit($pdo, $id, 'account.create_verified', 'principal:' . $id);
    return $id;
}
