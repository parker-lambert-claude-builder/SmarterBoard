<?php
/**
 * Mashpad — keys and secrets an administrator pastes in on Admin > Keys, instead of editing data/config.php.
 *
 * Each key is declared once in mb_key_defs() (a group, its fields, how each is checked), so adding another is one entry. A field is either plain (a
 * client ID: shown back) or secret (a client secret: sealed with libsodium before it is stored, and never shown again, only its last four characters).
 * A value in data/config.php wins over one saved here, field by field, so a deployment that sets them in the file keeps working.
 * Nothing here ever writes a secret to the audit log, an address or a page.
 */
declare(strict_types=1);

require_once __DIR__ . '/secrets.php';
require_once __DIR__ . '/mail.php';           // mb_setting(), mb_set_setting()

/**
 * The groups of keys. Each: title, intro (HTML-free text), fields (name => [label, secret, hint, pattern, error]), and optionally check (the name of a
 * connection check), docs (a link).
 */
function mb_key_defs(): array
{
    return [
        'google' => [
            'title'  => 'Sign in with Google',
            'intro'  => 'The Google client that lets people sign in to Mashpad with their Google account. Made in the Google Cloud console (APIs & Services, Credentials, a Web application client). Sign-in turns on as soon as both are saved.',
            'check'  => 'google',
            'fields' => [
                'google_client_id' => ['label' => 'Client ID', 'secret' => false, 'min' => 20, 'max' => 250,
                    'pattern' => '/^[A-Za-z0-9._-]{4,200}\.apps\.googleusercontent\.com$/', 'error' => 'A Google client ID looks like 123456789-abcdefg.apps.googleusercontent.com.',
                    'hint' => 'Not secret. It ends in .apps.googleusercontent.com.'],
                'google_client_secret' => ['label' => 'Client secret', 'secret' => true, 'min' => 8, 'max' => 200,
                    'pattern' => '/^\S{8,200}$/', 'error' => 'A client secret is one run of at least 8 characters with no spaces. Copy it again from the Google console.',
                    'hint' => 'Secret. It is stored encrypted and never shown again; only its last four characters are.'],
            ],
        ],
    ];
}

/** [group, field] for a field name, or null. */
function mb_key_field(string $name): ?array
{
    foreach (mb_key_defs() as $gid => $g) {
        if (isset($g['fields'][$name])) {
            return ['group' => $gid, 'field' => $g['fields'][$name]];
        }
    }
    return null;
}

function mb_key_setting(string $name): string
{
    return 'key.' . $name;
}

/** The value set in data/config.php for this key, or ''. ($GLOBALS['mb_test_config'] lets a test stand in for the file.) */
function mb_key_file_value(string $name): string
{
    $c = $GLOBALS['mb_test_config'] ?? mb_config() ?? [];
    return trim((string) ($c[$name] ?? ''));
}

/**
 * ['source' => 'file'|'admin'|'none'|'unreadable', 'set' => bool, 'tail' => last four of a secret, 'by' => handle, 'at' => unix time]
 * 'unreadable': a secret was saved but can't be opened now (the server's key changed): it has to be pasted again.
 */
function mb_key_status(PDO $pdo, string $name): array
{
    $def = mb_key_field($name);
    if ($def === null) {
        throw new InvalidArgumentException('Unknown key.');
    }
    $file = mb_key_file_value($name);
    $meta = json_decode(mb_setting($pdo, mb_key_setting($name) . '.meta'), true);
    $meta = is_array($meta) ? $meta : [];
    if ($file !== '') {
        return ['source' => 'file', 'set' => true, 'tail' => $def['field']['secret'] ? mb_key_tail($file) : '', 'by' => '', 'at' => 0];
    }
    $stored = mb_setting($pdo, mb_key_setting($name));
    if ($stored === '') {
        return ['source' => 'none', 'set' => false, 'tail' => '', 'by' => '', 'at' => 0];
    }
    if ($def['field']['secret']) {
        try {
            $plain = mb_unseal($stored);
        } catch (Throwable $e) {
            $plain = null;
        }
        if ($plain === null) {
            return ['source' => 'unreadable', 'set' => false, 'tail' => '', 'by' => (string) ($meta['by'] ?? ''), 'at' => (int) ($meta['at'] ?? 0)];
        }
        return ['source' => 'admin', 'set' => true, 'tail' => mb_key_tail($plain), 'by' => (string) ($meta['by'] ?? ''), 'at' => (int) ($meta['at'] ?? 0)];
    }
    return ['source' => 'admin', 'set' => true, 'tail' => '', 'by' => (string) ($meta['by'] ?? ''), 'at' => (int) ($meta['at'] ?? 0)];
}

/** The last four characters, only when the secret is long enough that they give little away. */
function mb_key_tail(string $secret): string
{
    return mb_strlen($secret) >= 12 ? mb_substr($secret, -4) : '';
}

/** The value in use: the file's, else the one saved here, else null. Never throws for a secret that can't be opened: that is "not set". */
function mb_key_get(PDO $pdo, string $name): ?string
{
    $def = mb_key_field($name);
    if ($def === null) {
        return null;
    }
    $file = mb_key_file_value($name);
    if ($file !== '') {
        return $file;
    }
    $stored = mb_setting($pdo, mb_key_setting($name));
    if ($stored === '') {
        return null;
    }
    if (!$def['field']['secret']) {
        return $stored;
    }
    try {
        return mb_unseal($stored);
    } catch (Throwable $e) {
        return null;
    }
}

/** Check and save one value. A secret is sealed first. Throws MbAccountError with something the administrator can act on. */
function mb_key_set(PDO $pdo, string $name, string $value, int $actorId): void
{
    $def = mb_key_field($name);
    if ($def === null) {
        throw new MbAccountError('That isn\'t a key Mashpad knows.');
    }
    $f = $def['field'];
    if (mb_key_file_value($name) !== '') {
        throw new MbAccountError($f['label'] . ' is set in data/config.php, which wins over anything saved here. Remove it from that file to manage it here.');
    }
    $value = trim($value);
    if ($value === '' || mb_strlen($value) > $f['max'] || preg_match($f['pattern'], $value) !== 1) {
        throw new MbAccountError($f['error']);
    }
    $stored = $value;
    if ($f['secret']) {
        if (!mb_sodium_ready()) {
            throw new MbAccountError('This server can\'t encrypt secrets (it has no sodium extension), so Mashpad won\'t store one. Ask the host to enable sodium, or put it in data/config.php.');
        }
        $stored = mb_seal($value);
    }
    $by = (string) ($pdo->query('SELECT handle FROM principals WHERE id = ' . (int) $actorId)->fetchColumn() ?: '');
    mb_set_setting($pdo, mb_key_setting($name), $stored);
    mb_set_setting($pdo, mb_key_setting($name) . '.meta', json_encode(['by' => $by, 'at' => time()]));
    mb_audit($pdo, $actorId, 'key.set', 'key:' . $name, $f['secret'] ? 'secret' : 'plain');          // never the value
}

function mb_key_clear(PDO $pdo, string $name, int $actorId): void
{
    $def = mb_key_field($name);
    if ($def === null) {
        throw new MbAccountError('That isn\'t a key Mashpad knows.');
    }
    if (mb_key_file_value($name) !== '') {
        throw new MbAccountError($def['field']['label'] . ' is set in data/config.php. Remove it from that file to clear it.');
    }
    $pdo->prepare('DELETE FROM settings WHERE name IN (?, ?)')->execute([mb_key_setting($name), mb_key_setting($name) . '.meta']);
    mb_audit($pdo, $actorId, 'key.clear', 'key:' . $name, '');
}

/**
 * Ask Google whether the saved client ID and secret are accepted, without signing anyone in: a token request with a code that can't be real. Google
 * answers invalid_client for a wrong ID or secret, redirect_uri_mismatch if Mashpad's return address isn't listed in the client, and invalid_grant
 * once it has accepted both (the bad code is then all it objects to). Returns ['ok' => bool, 'message' => string].
 */
function mb_key_check_google(PDO $pdo): array
{
    $cfg = mb_google_config();
    if ($cfg === null) {
        return ['ok' => false, 'message' => 'Save both the client ID and the client secret first.'];
    }
    $r = mb_http('POST', $cfg['token_url'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
        'code' => 'mashpad-check', 'client_id' => $cfg['client_id'], 'client_secret' => $cfg['client_secret'], 'redirect_uri' => mb_google_redirect_uri(), 'grant_type' => 'authorization_code', 'code_verifier' => str_repeat('a', 43),
    ]));
    if ($r['status'] === 0) {
        return ['ok' => false, 'message' => 'Mashpad couldn\'t reach Google to check' . ($r['error'] !== '' ? ' (' . $r['error'] . ')' : '') . '. Try again in a moment.'];
    }
    $j = json_decode($r['body'], true);
    $err = is_array($j) ? (string) ($j['error'] ?? '') : '';
    return match (true) {
        $err === 'invalid_grant'         => ['ok' => true, 'message' => 'Google accepted the client ID and secret, and this return address: ' . mb_google_redirect_uri()],
        $err === 'invalid_client'        => ['ok' => false, 'message' => 'Google rejected the client ID or the client secret. Copy them again from the Google console (Credentials, your Web application client).'],
        $err === 'redirect_uri_mismatch' => ['ok' => false, 'message' => 'Google knows this client, but ' . mb_google_redirect_uri() . ' isn\'t listed as an authorized redirect URI in it. Add that exact address (with the slash at the end) in the Google console.'],
        $err === 'unauthorized_client'   => ['ok' => false, 'message' => 'Google says this client isn\'t allowed to sign people in. Check that it is a Web application client.'],
        default                          => ['ok' => false, 'message' => 'Google answered something unexpected (status ' . $r['status'] . ($err !== '' ? ', ' . substr(preg_replace('/[^a-z_ ]/i', '', $err) ?? '', 0, 40) : '') . '), so Mashpad can\'t tell whether the keys work.'],
    };
}
