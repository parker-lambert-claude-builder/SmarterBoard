<?php
/**
 * Mashpad — Sign in with Google (OpenID Connect, authorization code flow with PKCE).
 *
 * A person is sent to Google, approves, and comes back to google/callback/ with a code. Mashpad exchanges the code for an ID token
 * over TLS, checks it (issuer, audience, expiry, nonce, a verified email) and then:
 *   - a Google account that has signed in before just signs in (identified by its "sub", which never changes);
 *   - an email that matches an existing Mashpad account is linked to it and signs in (Dylan's decision: anyone who can sign in to Google
 *     with that address owns it; a few accounts exist);
 *   - otherwise, if registration is open, the person picks a name and handle (google/finish/) and gets a new account with no password.
 * Signing in with Google asks for "openid email profile" only. It never connects Google Drive: that is a separate consent.
 * The client secret lives in data/config.php (google_client_secret), never in the repository or the database.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';           // mb_http()
require_once __DIR__ . '/page.php';           // mb_e(), for the button
require_once __DIR__ . '/keys.php';           // the client ID and secret may be saved on Admin > Keys

const MB_GOOGLE_AUTH_URL    = 'https://accounts.google.com/o/oauth2/v2/auth';
const MB_GOOGLE_TOKEN_URL   = 'https://oauth2.googleapis.com/token';
const MB_GOOGLE_COOKIE      = 'mb_gauth';
const MB_GOOGLE_START_TTL   = 600;            // seconds to finish at Google
const MB_GOOGLE_PENDING_TTL = 900;            // seconds to choose a name and handle
const MB_GOOGLE_FAILS       = 20;             // failed Google sign-ins per address per 15 minutes

/** Why a Google sign-in didn't work. The page says something fixed for each; the reason never carries Google's own words. */
class MbGoogleError extends RuntimeException
{
    /** False when the sign-in cookie should be left alone: a return that isn't this browser's must not spoil the browser's own sign-in. */
    public bool $clearCookie = true;

    public function __construct(public string $reason, string $detail = '')
    {
        parent::__construct($detail !== '' ? $detail : $reason);
    }
}

/** Is this request to a local test site (localhost or a bare IP)? Only then may the Google addresses be replaced. */
function mb_google_is_local(): bool
{
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
    return $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false;
}

/** ['client_id', 'client_secret', 'auth_url', 'token_url'], or null when Google sign-in isn't set up. */
function mb_google_config(): ?array
{
    $c      = $GLOBALS['mb_test_config'] ?? mb_config() ?? [];          // tests set $GLOBALS['mb_test_config']
    $id     = trim((string) ($c['google_client_id'] ?? ''));
    $secret = trim((string) ($c['google_client_secret'] ?? ''));
    if ($id === '' || $secret === '') {                                  // what the file doesn't set may be saved on Admin > Keys (the file wins, field by field)
        try {
            $pdo = mb_db();
            if ($pdo !== null) {
                $id     = $id !== '' ? $id : trim((string) mb_key_get($pdo, 'google_client_id'));
                $secret = $secret !== '' ? $secret : trim((string) mb_key_get($pdo, 'google_client_secret'));
            }
        } catch (Throwable $e) {
            // no database: not set up
        }
    }
    if ($id === '' || $secret === '') {
        return null;
    }
    $local = mb_google_is_local();
    return ['client_id' => $id, 'client_secret' => $secret,
            'auth_url'  => $local && !empty($c['google_auth_url']) ? (string) $c['google_auth_url'] : MB_GOOGLE_AUTH_URL,
            'token_url' => $local && !empty($c['google_token_url']) ? (string) $c['google_token_url'] : MB_GOOGLE_TOKEN_URL];
}

function mb_google_enabled(): bool
{
    return mb_google_config() !== null;
}

/** The address Google sends people back to: it must be listed, exactly, in the Google client. */
function mb_google_redirect_uri(): string
{
    return mb_site_url() . 'google/callback/';
}

function mb_b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function mb_google_tidy(PDO $pdo): void
{
    $pdo->exec('DELETE FROM google_auth WHERE created_at < UTC_TIMESTAMP() - INTERVAL ' . MB_GOOGLE_PENDING_TTL . ' SECOND');
}

/** The sign-in button for the sign-in and sign-up pages, or '' when Google isn't set up. */
function mb_google_button(string $next, string $label = 'Continue with Google'): string
{
    if (!mb_google_enabled()) {
        return '';
    }
    $href = mb_e(mb_base_path() . 'google/' . ($next !== '' && $next !== mb_base_path() ? '?next=' . rawurlencode($next) : ''));
    return '<p class="google-signin"><a class="google-button" href="' . $href . '">'
        . '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.2 5.5-4.7 7.2l7.3 5.7c4.3-4 6.9-9.9 6.9-17.4z"/><path fill="#FBBC05" d="M10.5 28.7a14.5 14.5 0 0 1 0-9.4l-7.9-6.1a24 24 0 0 0 0 21.6l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.3-5.7c-2 1.4-4.6 2.3-8.6 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg>'
        . '<span>' . mb_e($label) . '</span></a></p>';
}

/** What to say for each reason a Google sign-in didn't work. Fixed text: nothing from Google or from the request is shown. */
function mb_google_message(string $reason): string
{
    return match ($reason) {
        'denied'     => 'Google sign-in was cancelled. Nothing was changed.',
        'expired'    => 'That Google sign-in took too long or was already used. Please start again.',
        'unverified' => 'Google says that email address isn\'t verified, so it can\'t be used to sign in. Verify it with Google, or sign in with your password.',
        'disabled'   => 'That account can\'t sign in.',
        'conflict'   => 'That Mashpad account is already linked to a different Google account. Sign in with that one, or with your password.',
        'closed'     => 'New accounts aren\'t being accepted right now.',
        'toomany'    => 'Too many Google sign-in attempts. Please wait a few minutes and try again.',
        'unset'      => 'Sign in with Google isn\'t set up on this site.',
        default      => 'Google sign-in didn\'t work. Please try again, or sign in with your password.',
    };
}

/** Begin: remember what was sent to Google, and return the address to send the browser to. Sets the cookie that ties the return to this browser. */
function mb_google_begin(PDO $pdo, string $next): string
{
    $cfg = mb_google_config();
    if ($cfg === null) {
        throw new MbGoogleError('unset');
    }
    if (mb_wait_seconds($pdo, 'signin', 'ip', mb_client_ip(), 900, MB_GOOGLE_FAILS, true) > 0) {
        throw new MbGoogleError('toomany');
    }
    mb_google_tidy($pdo);
    $state    = mb_random_token();
    $nonce    = mb_random_token();
    $verifier = mb_random_token() . mb_random_token();                  // 86 characters of the unreserved set
    $pdo->prepare("INSERT INTO google_auth (token, kind, nonce, verifier, next_url) VALUES (?, 'start', ?, ?, ?)")->execute([$state, $nonce, $verifier, mb_safe_next($next)]);
    mb_set_cookie(MB_GOOGLE_COOKIE, $state, time() + MB_GOOGLE_START_TTL);
    return $cfg['auth_url'] . '?' . http_build_query([
        'client_id' => $cfg['client_id'], 'redirect_uri' => mb_google_redirect_uri(), 'response_type' => 'code', 'scope' => 'openid email profile',
        'state' => $state, 'nonce' => $nonce, 'code_challenge' => mb_b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
}

/** Check an ID token received straight from Google's token endpoint and return ['sub', 'email', 'name']. */
function mb_google_claims(string $idToken, string $clientId, string $nonce, ?int $now = null): array
{
    $now   = $now ?? time();
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        throw new MbGoogleError('failed', 'malformed id_token');
    }
    // The token came over TLS from Google's own token endpoint in answer to our request, so its signature need not be checked again (OpenID Connect Core 3.1.3.7).
    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
    if (!is_array($claims)) {
        throw new MbGoogleError('failed', 'unreadable id_token');
    }
    $aud = $claims['aud'] ?? null;
    $audOk = is_array($aud) ? in_array($clientId, $aud, true) && ($claims['azp'] ?? '') === $clientId : $aud === $clientId;
    if (!in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true) || !$audOk) {
        throw new MbGoogleError('failed', 'wrong issuer or audience');
    }
    if ((int) ($claims['exp'] ?? 0) < $now - 60 || (int) ($claims['iat'] ?? 0) > $now + 300) {
        throw new MbGoogleError('expired', 'id_token not in date');
    }
    if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
        throw new MbGoogleError('failed', 'wrong nonce');
    }
    $sub   = (string) ($claims['sub'] ?? '');
    $email = mb_normalize_email((string) ($claims['email'] ?? ''));
    if (preg_match('/^[0-9A-Za-z._-]{1,64}$/', $sub) !== 1 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        throw new MbGoogleError('failed', 'no usable subject or email');
    }
    if (($claims['email_verified'] ?? false) !== true && ($claims['email_verified'] ?? '') !== 'true') {
        throw new MbGoogleError('unverified');
    }
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($claims['name'] ?? '')));
    return ['sub' => $sub, 'email' => $email, 'name' => mb_substr($name, 0, 80)];
}

/**
 * Return from Google: $state and $code from the address, $cookie the browser's cookie. Returns ['claims' => [...], 'next' => string].
 * A failed attempt is recorded against the visitor's address.
 */
function mb_google_complete(PDO $pdo, string $state, string $cookie, string $code, ?string $error = null): array
{
    $cfg = mb_google_config();
    if ($cfg === null) {
        throw new MbGoogleError('unset');
    }
    try {
        if ($state === '' || $cookie === '' || !hash_equals($cookie, $state) || strlen($state) > 64) {
            $e = new MbGoogleError('expired', 'state does not match this browser');
            $e->clearCookie = false;
            throw $e;
        }
        $q = $pdo->prepare("SELECT kind, principal_id, nonce, verifier, next_url, UNIX_TIMESTAMP(created_at) AS ts FROM google_auth WHERE token = ? AND kind IN ('start', 'drive')");
        $q->execute([$state]);
        $row = $q->fetch();
        $pdo->prepare("DELETE FROM google_auth WHERE token = ? AND kind IN ('start', 'drive')")->execute([$state]);     // single use, whatever happens next
        if (!$row || time() - (int) $row['ts'] > MB_GOOGLE_START_TTL) {
            throw new MbGoogleError('expired', 'unknown or old state');
        }
        if ($error !== null && $error !== '') {
            throw new MbGoogleError($error === 'access_denied' ? 'denied' : 'failed', 'google said: ' . substr($error, 0, 40));
        }
        if ($code === '' || strlen($code) > 2048) {
            throw new MbGoogleError('failed', 'no code');
        }
        $r = mb_http('POST', $cfg['token_url'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
            'code' => $code, 'client_id' => $cfg['client_id'], 'client_secret' => $cfg['client_secret'], 'redirect_uri' => mb_google_redirect_uri(),
            'grant_type' => 'authorization_code', 'code_verifier' => $row['verifier'],
        ]));
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j) || !is_string($j['id_token'] ?? null)) {
            throw new MbGoogleError('failed', 'token endpoint answered ' . $r['status']);
        }
        return ['claims' => mb_google_claims($j['id_token'], $cfg['client_id'], (string) $row['nonce']), 'next' => (string) ($row['next_url'] ?? ''), 'kind' => (string) $row['kind'],
                'principal_id' => $row['principal_id'] !== null ? (int) $row['principal_id'] : null,
                'tokens' => ['refresh_token' => is_string($j['refresh_token'] ?? null) ? $j['refresh_token'] : null, 'scope' => (string) ($j['scope'] ?? '')]];
    } catch (MbGoogleError $e) {
        if (!in_array($e->reason, ['denied'], true)) {
            mb_attempt($pdo, 'signin', null, false);
        }
        throw $e;
    }
}

/**
 * What to do with a verified Google account. Returns ['status' => 'signed_in'|'linked'|'new', 'principal_id' => int|null].
 * 'signed_in' and 'linked' have recorded the sign-in; the caller creates the session.
 */
function mb_google_resolve(PDO $pdo, array $claims): array
{
    $q = $pdo->prepare('SELECT g.principal_id, p.disabled_at FROM google_identities g JOIN principals p ON p.id = g.principal_id WHERE g.google_sub = ?');
    $q->execute([$claims['sub']]);
    if ($row = $q->fetch()) {
        if ($row['disabled_at'] !== null) {
            throw new MbGoogleError('disabled');
        }
        $pdo->prepare('UPDATE google_identities SET last_sign_in_at = UTC_TIMESTAMP() WHERE google_sub = ?')->execute([$claims['sub']]);
        mb_audit($pdo, (int) $row['principal_id'], 'google.sign_in', 'principal:' . $row['principal_id']);
        return ['status' => 'signed_in', 'principal_id' => (int) $row['principal_id']];
    }
    $p = $pdo->prepare("SELECT id, disabled_at FROM principals WHERE kind = 'human' AND email_normalized = ?");
    $p->execute([mb_normalize_email($claims['email'])]);
    if ($row = $p->fetch()) {
        if ($row['disabled_at'] !== null) {
            throw new MbGoogleError('disabled');
        }
        $has = $pdo->prepare('SELECT 1 FROM google_identities WHERE principal_id = ?');
        $has->execute([$row['id']]);
        if ($has->fetchColumn()) {
            throw new MbGoogleError('conflict');                       // this account already has a different Google account
        }
        $pdo->prepare('INSERT INTO google_identities (principal_id, google_sub, email, last_sign_in_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')->execute([$row['id'], $claims['sub'], $claims['email']]);
        $pdo->prepare('UPDATE principals SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$row['id']]);      // Google vouched for the address
        mb_audit($pdo, (int) $row['id'], 'google.link', 'principal:' . $row['id']);
        return ['status' => 'linked', 'principal_id' => (int) $row['id']];
    }
    if (!mb_registration_open($pdo)) {
        throw new MbGoogleError('closed');
    }
    return ['status' => 'new', 'principal_id' => null];
}

/** A verified Google account with no Mashpad account yet: remember it for a few minutes while the person picks a name and handle. Returns the token for the cookie. */
function mb_google_pending_create(PDO $pdo, array $claims, string $next): string
{
    $token = mb_random_token();
    $pdo->prepare("INSERT INTO google_auth (token, kind, next_url, google_sub, email, name) VALUES (?, 'pending', ?, ?, ?, ?)")->execute([$token, mb_safe_next($next), $claims['sub'], $claims['email'], $claims['name']]);
    return $token;
}

function mb_google_pending(PDO $pdo, string $token): ?array
{
    if ($token === '' || strlen($token) > 64) {
        return null;
    }
    $q = $pdo->prepare("SELECT token, next_url, google_sub, email, name FROM google_auth WHERE token = ? AND kind = 'pending' AND created_at > UTC_TIMESTAMP() - INTERVAL " . MB_GOOGLE_PENDING_TTL . ' SECOND');
    $q->execute([$token]);
    return $q->fetch() ?: null;
}

/** A free handle to offer: from the email's local part, then the name. */
function mb_google_suggest_handle(PDO $pdo, string $email, string $name = ''): string
{
    $try = [(string) strstr($email, '@', true), $name];
    $taken = $pdo->prepare('SELECT 1 FROM principals WHERE handle = ?');
    foreach ($try as $source) {
        $base = strtolower(preg_replace('/[^a-z0-9_-]+/i', '', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $source)) ?? '');
        $base = substr($base, 0, 36);
        if (strlen($base) < 3) {
            continue;
        }
        for ($i = 0; $i < 30; $i++) {
            $cand = $i === 0 ? $base : $base . random_int(2, 9999);
            try {
                $cand = mb_validate_handle($cand);
            } catch (MbAccountError) {
                continue 2;
            }
            $taken->execute([$cand]);
            if (!$taken->fetchColumn() && !in_array($cand, mb_legacy_authors(), true)) {
                return $cand;
            }
        }
    }
    return '';
}

/** Create the account for a pending Google identity. Returns the principal id. The caller creates the session. */
function mb_google_finish(PDO $pdo, array $pending, string $name, string $handle): int
{
    if (!mb_registration_open($pdo)) {
        throw new MbAccountError('New accounts aren\'t being accepted right now.');
    }
    if (in_array(strtolower(trim($handle)), mb_legacy_authors(), true)) {
        throw new MbAccountError('That handle is already used by someone posting on existing pads. Please pick another.');
    }
    $taken = $pdo->prepare('SELECT 1 FROM google_identities WHERE google_sub = ?');
    $taken->execute([$pending['google_sub']]);
    if ($taken->fetchColumn()) {
        throw new MbAccountError('That Google account already has a Mashpad account. Sign in with Google instead.');
    }
    $pdo->beginTransaction();
    try {
        $id = mb_create_human($pdo, $name, $handle, (string) $pending['email'], null, false, null, null, true);      // Google has verified the address
        $pdo->prepare('INSERT INTO google_identities (principal_id, google_sub, email, last_sign_in_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')->execute([$id, $pending['google_sub'], $pending['email']]);
        $pdo->prepare('DELETE FROM google_auth WHERE token = ?')->execute([$pending['token']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new MbAccountError('That email address or handle is already in use.');
        }
        throw $e;
    }
    mb_audit($pdo, $id, 'google.register', 'principal:' . $id);
    return $id;
}
