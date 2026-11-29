<?php
/**
 * Mashpad — connecting an account owner's Google Drive.
 *
 * The owner sends themselves to Google, approves the narrow drive.file scope (Mashpad can only see files and folders it made itself) and returns to the
 * same address sign-in uses. Mashpad keeps the refresh token, sealed, and makes a "Mashpad" folder in their Drive. Nothing here lets an agent touch the
 * Drive yet. Disconnecting revokes the access at Google and forgets the connection; the folder and its files stay in the owner's Drive, which is theirs.
 * Connecting never signs anyone in, and signing in with Google never connects Drive.
 */
declare(strict_types=1);

require_once __DIR__ . '/google.php';
require_once __DIR__ . '/secrets.php';

const MB_DRIVE_SCOPE      = 'https://www.googleapis.com/auth/drive.file';
const MB_DRIVE_API        = 'https://www.googleapis.com/drive/v3';
const MB_GOOGLE_REVOKE    = 'https://oauth2.googleapis.com/revoke';
const MB_DRIVE_FOLDER     = 'Mashpad';
const MB_DRIVE_UPLOAD     = 'https://www.googleapis.com/upload/drive/v3';
const MB_SHEETS_API       = 'https://sheets.googleapis.com/v4';

/** Where the Drive API and the revoke address are. A local test site may replace them (as for the sign-in addresses). */
function mb_drive_endpoints(): array
{
    $c = $GLOBALS['mb_test_config'] ?? mb_config() ?? [];
    $local = mb_google_is_local();
    return ['api' => $local && !empty($c['google_drive_api_url']) ? rtrim((string) $c['google_drive_api_url'], '/') : MB_DRIVE_API,
            'upload' => $local && !empty($c['google_drive_upload_url']) ? rtrim((string) $c['google_drive_upload_url'], '/') : MB_DRIVE_UPLOAD,
            'sheets' => $local && !empty($c['google_sheets_api_url']) ? rtrim((string) $c['google_sheets_api_url'], '/') : MB_SHEETS_API,
            'revoke' => $local && !empty($c['google_revoke_url']) ? (string) $c['google_revoke_url'] : MB_GOOGLE_REVOKE];
}

/** Storage is a Plus feature: it follows the plan's "uploads" switch. */
function mb_drive_allowed(PDO $pdo, array $person): bool
{
    $q = $pdo->prepare('SELECT uploads FROM plans WHERE code = ?');
    $q->execute([(string) ($person['plan_code'] ?? 'free')]);
    return (int) $q->fetchColumn() === 1;
}

/** What to say for each reason a connection didn't work. Fixed text. */
function mb_drive_message(string $reason): string
{
    return match ($reason) {
        'connected'  => 'Google Drive is connected.',
        'denied'     => 'You cancelled at Google, so nothing was connected.',
        'expired'    => 'That took too long or was already used. Please try connecting again.',
        'scope'      => 'Mashpad needs permission to create its own folder in your Drive, and that box was left unticked at Google. Connect again and keep it ticked.',
        'norefresh'  => 'Google didn\'t give Mashpad lasting access. Remove Mashpad at myaccount.google.com/permissions, then connect again.',
        'plan'       => 'Storage needs the Plus plan.',
        'unset'      => 'Google isn\'t set up on this site yet.',
        'api'        => 'Mashpad couldn\'t make its folder in your Drive. Is the Google Drive API turned on for this project? Try again in a moment.',
        'wrong'      => 'That sign-in was for a different Mashpad account. Sign in as that account and connect again.',
        default      => 'Connecting Google Drive didn\'t work. Please try again.',
    };
}

/** Begin: where to send the signed-in owner. Needs a person on a plan that has storage. */
function mb_drive_begin(PDO $pdo, array $person, string $next): string
{
    $cfg = mb_google_config();
    if ($cfg === null) {
        throw new MbGoogleError('unset');
    }
    if (!mb_drive_allowed($pdo, $person)) {
        throw new MbGoogleError('plan');
    }
    if (mb_wait_seconds($pdo, 'signin', 'ip', mb_client_ip(), 900, MB_GOOGLE_FAILS, true) > 0) {
        throw new MbGoogleError('toomany');
    }
    mb_google_tidy($pdo);
    $state    = mb_random_token();
    $nonce    = mb_random_token();
    $verifier = mb_random_token() . mb_random_token();
    $pdo->prepare("INSERT INTO google_auth (token, kind, principal_id, nonce, verifier, next_url) VALUES (?, 'drive', ?, ?, ?, ?)")->execute([$state, (int) $person['id'], $nonce, $verifier, mb_safe_next($next)]);
    mb_set_cookie(MB_GOOGLE_COOKIE, $state, time() + MB_GOOGLE_START_TTL);
    return $cfg['auth_url'] . '?' . http_build_query([
        'client_id' => $cfg['client_id'], 'redirect_uri' => mb_google_redirect_uri(), 'response_type' => 'code', 'scope' => 'openid email ' . MB_DRIVE_SCOPE,
        'state' => $state, 'nonce' => $nonce, 'code_challenge' => mb_b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        'access_type' => 'offline', 'prompt' => 'consent select_account', 'include_granted_scopes' => 'false',
    ], '', '&', PHP_QUERY_RFC3986);
}

/** An access token for this owner's Drive, from the sealed refresh token. Throws MbGoogleError('failed') if Google won't give one (and forgets a connection Google has ended). */
function mb_drive_access_token(PDO $pdo, int $principalId): string
{
    $cache = &$GLOBALS['mb_drive_tokens'];                         // kept for the rest of this request (tests empty it)
    $cache = $cache ?? [];
    if (isset($cache[$principalId]) && $cache[$principalId]['until'] > time() + 30) {
        return $cache[$principalId]['token'];
    }
    $cfg = mb_google_config();
    $q = $pdo->prepare('SELECT refresh_token FROM drive_connections WHERE principal_id = ?');
    $q->execute([$principalId]);
    $sealed = $q->fetchColumn();
    $refresh = $cfg !== null && $sealed !== false ? mb_unseal((string) $sealed) : null;
    if ($refresh === null) {
        throw new MbGoogleError('failed', 'no usable connection');
    }
    $r = mb_http('POST', $cfg['token_url'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['client_id' => $cfg['client_id'], 'client_secret' => $cfg['client_secret'], 'refresh_token' => $refresh, 'grant_type' => 'refresh_token']));
    $j = json_decode($r['body'], true);
    if ($r['status'] === 400 && is_array($j) && ($j['error'] ?? '') === 'invalid_grant') {          // the owner (or Google) ended the connection
        $pdo->prepare('DELETE FROM drive_connections WHERE principal_id = ?')->execute([$principalId]);
        unset($cache[$principalId]);
        mb_audit($pdo, $principalId, 'drive.ended_by_google', 'principal:' . $principalId);
        throw new MbGoogleError('failed', 'connection ended');
    }
    if ($r['status'] !== 200 || !is_array($j) || !is_string($j['access_token'] ?? null)) {
        throw new MbGoogleError('failed', 'token endpoint answered ' . $r['status']);
    }
    $cache[$principalId] = ['token' => $j['access_token'], 'until' => time() + (int) ($j['expires_in'] ?? 300)];
    return $j['access_token'];
}

/** One call to the Drive API as this owner. Returns ['status', 'json']. */
function mb_drive_call(PDO $pdo, int $principalId, string $method, string $path, ?array $body = null): array
{
    $token = mb_drive_access_token($pdo, $principalId);
    $r = mb_http($method, mb_drive_endpoints()['api'] . $path, ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Content-Type: application/json'], $body === null ? null : json_encode($body));
    return ['status' => $r['status'], 'json' => json_decode($r['body'], true), 'error' => $r['error']];
}

/** A raw request to any Google API as this owner (an access token from the sealed refresh token). Returns ['status', 'body', 'error']. */
function mb_drive_raw(PDO $pdo, int $principalId, string $method, string $url, array $headers = [], ?string $body = null): array
{
    $token = mb_drive_access_token($pdo, $principalId);
    return mb_http($method, $url, array_merge(['Authorization: Bearer ' . $token, 'Accept: application/json'], $headers), $body);
}

/** The "Mashpad" folder Mashpad made in this owner's Drive: found if it is there (and not in the bin), made if not. Returns its id. */
function mb_drive_ensure_folder(PDO $pdo, int $principalId): string
{
    $q = rawurlencode("name = '" . MB_DRIVE_FOLDER . "' and mimeType = 'application/vnd.google-apps.folder' and trashed = false");
    $found = mb_drive_call($pdo, $principalId, 'GET', '/files?q=' . $q . '&fields=files(id,name)&spaces=drive&pageSize=1');
    if ($found['status'] === 200 && !empty($found['json']['files'][0]['id'])) {
        return (string) $found['json']['files'][0]['id'];
    }
    $made = mb_drive_call($pdo, $principalId, 'POST', '/files?fields=id', ['name' => MB_DRIVE_FOLDER, 'mimeType' => 'application/vnd.google-apps.folder']);
    if ($made['status'] < 200 || $made['status'] >= 300 || empty($made['json']['id'])) {
        throw new MbGoogleError('api', 'folder not made: ' . $made['status']);
    }
    return (string) $made['json']['id'];
}

/** Return from Google for a connection: $done is mb_google_complete()'s answer. Stores the sealed refresh token and makes the folder. */
function mb_drive_connect(PDO $pdo, array $person, array $done): void
{
    if ((int) ($done['principal_id'] ?? 0) !== (int) $person['id']) {
        throw new MbGoogleError('wrong');
    }
    if (!mb_drive_allowed($pdo, $person)) {
        throw new MbGoogleError('plan');
    }
    $t = $done['tokens'] ?? [];
    if (!in_array(MB_DRIVE_SCOPE, preg_split('/\s+/', (string) ($t['scope'] ?? '')) ?: [], true)) {
        throw new MbGoogleError('scope');
    }
    if (!is_string($t['refresh_token'] ?? null) || $t['refresh_token'] === '') {
        throw new MbGoogleError('norefresh');
    }
    if (!mb_sodium_ready()) {
        throw new MbGoogleError('failed', 'no sodium');
    }
    $pdo->prepare('REPLACE INTO drive_connections (principal_id, google_sub, email, refresh_token, scope) VALUES (?, ?, ?, ?, ?)')
        ->execute([$person['id'], $done['claims']['sub'], $done['claims']['email'], mb_seal($t['refresh_token']), MB_DRIVE_SCOPE]);
    try {
        $folder = mb_drive_ensure_folder($pdo, (int) $person['id']);
    } catch (MbGoogleError $e) {
        $pdo->prepare('DELETE FROM drive_connections WHERE principal_id = ?')->execute([$person['id']]);
        throw $e;
    }
    $pdo->prepare('UPDATE drive_connections SET folder_id = ?, last_ok_at = UTC_TIMESTAMP() WHERE principal_id = ?')->execute([$folder, $person['id']]);
    mb_audit($pdo, (int) $person['id'], 'drive.connect', 'principal:' . $person['id']);
}

/** ['email', 'folder_id', 'folder_url', 'created', 'last_ok'] or null. Never the token. */
function mb_drive_status(PDO $pdo, int $principalId): ?array
{
    $q = $pdo->prepare('SELECT email, folder_id, UNIX_TIMESTAMP(created_at) AS created, UNIX_TIMESTAMP(last_ok_at) AS last_ok FROM drive_connections WHERE principal_id = ?');
    $q->execute([$principalId]);
    $r = $q->fetch();
    return $r ? ['email' => $r['email'], 'folder_id' => $r['folder_id'], 'folder_url' => $r['folder_id'] ? 'https://drive.google.com/drive/folders/' . rawurlencode((string) $r['folder_id']) : null,
                 'created' => (int) $r['created'], 'last_ok' => $r['last_ok'] !== null ? (int) $r['last_ok'] : null] : null;
}

/** Ask Drive whether the connection and the folder still work. Returns ['ok' => bool, 'message' => string]. */
function mb_drive_check(PDO $pdo, int $principalId): array
{
    $s = mb_drive_status($pdo, $principalId);
    if (!$s) {
        return ['ok' => false, 'message' => 'Google Drive isn\'t connected.'];
    }
    try {
        $f = mb_drive_call($pdo, $principalId, 'GET', '/files/' . rawurlencode((string) $s['folder_id']) . '?fields=id,name,trashed');
    } catch (MbGoogleError $e) {
        return ['ok' => false, 'message' => 'Google no longer lets Mashpad in. Disconnect and connect again.'];
    }
    if ($f['status'] === 404 || (!empty($f['json']['trashed']))) {
        return ['ok' => false, 'message' => 'The Mashpad folder has been deleted or is in the bin in your Drive. Disconnect and connect again to make a new one.'];
    }
    if ($f['status'] !== 200) {
        return ['ok' => false, 'message' => 'Google Drive answered something unexpected (status ' . $f['status'] . '). Try again in a moment.'];
    }
    $pdo->prepare('UPDATE drive_connections SET last_ok_at = UTC_TIMESTAMP() WHERE principal_id = ?')->execute([$principalId]);
    return ['ok' => true, 'message' => 'Connected as ' . $s['email'] . '. The Mashpad folder is there.'];
}

/** Revoke the access at Google (best effort: it may already be gone) and forget the connection. The folder and its files stay in the owner's Drive. */
function mb_drive_disconnect(PDO $pdo, int $principalId): bool
{
    $q = $pdo->prepare('SELECT refresh_token FROM drive_connections WHERE principal_id = ?');
    $q->execute([$principalId]);
    $sealed = $q->fetchColumn();
    if ($sealed === false) {
        return false;
    }
    try {
        $plain = mb_unseal((string) $sealed);
    } catch (Throwable $e) {
        $plain = null;
    }
    if ($plain !== null) {
        mb_http('POST', mb_drive_endpoints()['revoke'], ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => $plain]));
    }
    $pdo->prepare('DELETE FROM drive_connections WHERE principal_id = ?')->execute([$principalId]);
    unset($GLOBALS['mb_drive_tokens'][$principalId]);
    mb_audit($pdo, $principalId, 'drive.disconnect', 'principal:' . $principalId);
    return true;
}
