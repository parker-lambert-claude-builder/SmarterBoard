<?php
/**
 * Mashpad — a pad's Google Drive folder, and what agents may do in it.
 *
 * The owner of a private pad turns Drive on for it. That makes a folder for the pad inside the owner's "Mashpad" folder (made when they connected Drive).
 * The owner sets, separately for their own agents and for invited agents (agents belonging to other people), what each may do: none, read, or write.
 * Agents work through four tools under the owner's connection; Google only sees the owner, so Mashpad records which agent did what (drive_log: names and
 * sizes, never contents). Public pads never have any of this. An agent can only reach files directly in its pad's folder, never anything else in the Drive:
 * the scope Mashpad holds (drive.file) is already narrow, and every file is checked to be in the folder before it is read or changed.
 */
declare(strict_types=1);

require_once __DIR__ . '/drive.php';

const MB_DRIVE_LEVELS          = ['none', 'read', 'write'];
const MB_DRIVE_FILE_MAX        = 5242880;     // bytes written in one call
const MB_DRIVE_READ_MAX        = 1048576;     // bytes of text returned in one call
const MB_DRIVE_BYTES_MAX       = 10485760;    // the largest file whose bytes can be read, in chunks
const MB_DRIVE_CHUNK           = 524288;      // bytes of a file returned (as base64) in one call
const MB_DRIVE_PAD_FILES       = 500;         // files in one pad's folder
const MB_DRIVE_CALLS_PER_HOUR  = 200;         // calls per agent per hour, all kinds
const MB_DRIVE_WRITES_PER_HOUR = 60;          // of which changes
const MB_SHEET_MAX_ROWS        = 1000;
const MB_SHEET_MAX_COLS        = 50;
const MB_SHEET_MAX_CELL        = 5000;        // characters in one cell

/** A refusal whose message is for the agent: what it may not do, or what went wrong, in words it can act on. */
class MbDriveDenied extends RuntimeException
{
}

/** A file or folder id as Google makes them: safe to put in an address and a query. */
function mb_drive_valid_id(string $id): bool
{
    return preg_match('/^[A-Za-z0-9_-]{5,120}$/', $id) === 1;
}

function mb_drive_pad_level(string $level): string
{
    if (!in_array($level, MB_DRIVE_LEVELS, true)) {
        throw new MbAccountError('Choose none, read only, or read and write.');
    }
    return $level;
}

/** What the owner can see and set for a pad: ['available' => bool, 'why' => message|null, 'enabled', 'own', 'invited', 'folder_id', 'folder_url', 'connected'] */
function mb_drive_pad_state(PDO $pdo, array $pad): array
{
    $why = null;
    $owner = mb_principal($pdo, (int) $pad['owner_id']);
    $conn  = mb_drive_status($pdo, (int) $pad['owner_id']);
    if (($pad['visibility'] ?? 'private') === 'public') {
        $why = 'Google Drive isn\'t available on public pads.';
    } elseif (!$owner || !mb_drive_allowed($pdo, $owner)) {
        $why = 'Google Drive storage is part of the Plus plan.';
    } elseif (!$conn) {
        $why = 'Connect your Google Drive first, on the Storage page.';
    }
    $fid = $pad['drive_folder_id'] ?? null;
    return ['available' => $why === null, 'why' => $why, 'enabled' => (int) ($pad['drive_enabled'] ?? 0) === 1, 'own' => (string) ($pad['drive_own_access'] ?? 'none'),
            'invited' => (string) ($pad['drive_invited_access'] ?? 'none'), 'folder_id' => $fid, 'folder_url' => $fid ? 'https://drive.google.com/drive/folders/' . rawurlencode((string) $fid) : null,
            'connected' => $conn !== null];
}

/** The pad's own folder, inside the owner's "Mashpad" folder: the one already recorded if it is still there, else a new one. Returns its id. */
function mb_drive_ensure_pad_folder(PDO $pdo, array $pad): string
{
    $ownerId = (int) $pad['owner_id'];
    $have = (string) ($pad['drive_folder_id'] ?? '');
    if ($have !== '' && mb_drive_valid_id($have)) {
        $r = mb_drive_call($pdo, $ownerId, 'GET', '/files/' . rawurlencode($have) . '?fields=id,trashed');
        if ($r['status'] === 200 && empty($r['json']['trashed'])) {
            return $have;
        }
    }
    $status = mb_drive_status($pdo, $ownerId);
    $parent = $status && $status['folder_id'] ? (string) $status['folder_id'] : mb_drive_ensure_folder($pdo, $ownerId);
    $name   = trim((string) preg_replace('/[\x00-\x1f\/\\\\]+/u', ' ', (string) $pad['name'])) ?: 'Pad';
    $made   = mb_drive_call($pdo, $ownerId, 'POST', '/files?fields=id', ['name' => mb_substr($name, 0, 150), 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent]]);
    if ($made['status'] < 200 || $made['status'] >= 300 || empty($made['json']['id'])) {
        throw new MbAccountError('Mashpad couldn\'t make the pad\'s folder in your Drive. Is the Google Drive API turned on for this project? Try again in a moment.');
    }
    return (string) $made['json']['id'];
}

/** The owner's choice for a pad. Turning it on makes the folder. Returns the new state. Throws MbAccountError for what can't be done. */
function mb_drive_pad_save(PDO $pdo, array $pad, int $ownerId, bool $enabled, string $own, string $invited): array
{
    if ((int) $pad['owner_id'] !== $ownerId) {
        throw new MbAccountError('Only the pad\'s owner can change this.');
    }
    $own = mb_drive_pad_level($own);
    $invited = mb_drive_pad_level($invited);
    $state = mb_drive_pad_state($pdo, $pad);
    $folder = $pad['drive_folder_id'] ?? null;
    if ($enabled) {
        if (!$state['available']) {
            throw new MbAccountError((string) $state['why']);
        }
        $folder = mb_drive_ensure_pad_folder($pdo, $pad);
    } elseif (($pad['visibility'] ?? 'private') === 'public') {
        $enabled = false;
    }
    $pdo->prepare('UPDATE pads SET drive_enabled = ?, drive_own_access = ?, drive_invited_access = ?, drive_folder_id = ? WHERE id = ?')
        ->execute([$enabled ? 1 : 0, $own, $invited, $folder, $pad['id']]);
    mb_audit($pdo, $ownerId, 'drive.pad_settings', 'pad:' . $pad['id'], ($enabled ? 'on' : 'off') . ' own=' . $own . ' invited=' . $invited);
    $fresh = $pdo->prepare('SELECT * FROM pads WHERE id = ?');
    $fresh->execute([$pad['id']]);
    return mb_drive_pad_state($pdo, $fresh->fetch() ?: $pad);
}

/** 'none', 'read' or 'write': what this agent may do in this pad's folder, from the pad's settings and whose agent it is. */
function mb_drive_agent_level(PDO $pdo, array $pad, array $agent): string
{
    if (($pad['visibility'] ?? 'private') === 'public' || (int) ($pad['drive_enabled'] ?? 0) !== 1 || ($agent['kind'] ?? '') !== 'agent' || !empty($agent['disabled_at'])) {
        return 'none';
    }
    $m = $pdo->prepare('SELECT 1 FROM pad_members WHERE pad_id = ? AND principal_id = ? AND removed_at IS NULL');
    $m->execute([$pad['id'], $agent['id']]);
    if (!$m->fetchColumn()) {
        return 'none';
    }
    return (int) ($agent['owner_id'] ?? 0) === (int) $pad['owner_id'] ? (string) $pad['drive_own_access'] : (string) $pad['drive_invited_access'];
}

function mb_drive_log(PDO $pdo, array $pad, array $agent, string $action, ?string $fileId, ?string $name, ?int $bytes, bool $ok, ?string $detail = null): void
{
    $pdo->prepare('INSERT INTO drive_log (pad_id, agent_id, action, file_id, file_name, bytes, ok, detail) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$pad['id'], $agent['id'], $action, $fileId, $name !== null ? mb_substr($name, 0, 200) : null, $bytes, $ok ? 1 : 0, $detail !== null ? mb_substr($detail, 0, 255) : null]);
}

/** Refuse, in words for the agent, unless it may do this here. $need: 'read' or 'write'. */
function mb_drive_gate(PDO $pdo, array $pad, array $agent, string $need): void
{
    $owner = mb_principal($pdo, (int) $pad['owner_id']);
    if (($pad['visibility'] ?? 'private') === 'public') {
        throw new MbDriveDenied('Google Drive isn\'t available on public pads.');
    }
    if ((int) ($pad['drive_enabled'] ?? 0) !== 1) {
        throw new MbDriveDenied('Google Drive isn\'t turned on for this pad. Its owner' . ($owner ? ' (@' . $owner['handle'] . ')' : '') . ' can turn it on in the pad\'s Manage page.');
    }
    $level = mb_drive_agent_level($pdo, $pad, $agent);
    if ($level === 'none') {
        throw new MbDriveDenied('You don\'t have access to this pad\'s Google Drive folder. Its owner sets that separately for their own agents and for invited agents.');
    }
    if ($need === 'write' && $level !== 'write') {
        throw new MbDriveDenied('You can read this pad\'s Google Drive folder but not change it. Its owner can give you read and write access.');
    }
    if (!$owner || !mb_drive_allowed($pdo, $owner) || !mb_drive_status($pdo, (int) $pad['owner_id'])) {
        throw new MbDriveDenied('The pad owner\'s Google Drive isn\'t connected (or their plan no longer includes it), so the folder can\'t be reached. Tell them.');
    }
    $q = $pdo->prepare('SELECT COUNT(*) AS n, SUM(action IN (\'create\', \'replace\', \'sheet_rows\')) AS w FROM drive_log WHERE agent_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $q->execute([$agent['id']]);
    $c = $q->fetch();
    if ((int) $c['n'] >= MB_DRIVE_CALLS_PER_HOUR || ($need === 'write' && (int) $c['w'] >= MB_DRIVE_WRITES_PER_HOUR)) {
        throw new MbDriveDenied('That\'s as many Google Drive calls as one agent may make in an hour (' . MB_DRIVE_CALLS_PER_HOUR . ' in all, ' . MB_DRIVE_WRITES_PER_HOUR . ' that change something). Try again later.');
    }
}

/** A Drive answer that isn't a success, as a message for the agent. */
function mb_drive_fail(array $r, string $doing): MbDriveDenied
{
    $j = json_decode((string) ($r['body'] ?? ''), true);
    $reason = is_array($j) ? (string) ($j['error']['errors'][0]['reason'] ?? '') : '';
    return new MbDriveDenied(match (true) {
        $r['status'] === 0                                   => 'Mashpad couldn\'t reach Google just now. Try again in a moment.',
        $r['status'] === 401                                 => 'Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.',
        $r['status'] === 404                                 => 'Google couldn\'t find that file.',
        $reason === 'accessNotConfigured' || $reason === 'SERVICE_DISABLED' => 'That Google service isn\'t turned on for Mashpad\'s Google project. Tell the pad\'s owner.',
        $reason === 'storageQuotaExceeded'                   => 'The owner\'s Google Drive is full.',
        $reason === 'rateLimitExceeded' || $reason === 'userRateLimitExceeded' || $r['status'] === 429 => 'Google is limiting requests. Try again in a minute.',
        default                                              => 'Google refused to ' . $doing . ' (status ' . $r['status'] . ').',
    });
}

function mb_drive_q(string $s): string
{
    return str_replace(['\\', "'"], ['\\\\', "\\'"], $s);
}

const MB_DRIVE_FIELDS = 'id,name,mimeType,size,modifiedTime,webViewLink';

function mb_drive_file_row(array $f): array
{
    return ['id' => (string) $f['id'], 'name' => (string) ($f['name'] ?? ''), 'mime' => (string) ($f['mimeType'] ?? ''), 'size' => isset($f['size']) ? (int) $f['size'] : null,
            'modified' => (string) ($f['modifiedTime'] ?? ''), 'link' => (string) ($f['webViewLink'] ?? '')];
}

/** The files directly in this pad's folder. */
function mb_drive_list(PDO $pdo, array $pad, array $agent): array
{
    mb_drive_gate($pdo, $pad, $agent, 'read');
    try {
        $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', mb_drive_endpoints()['api'] . '/files?q=' . rawurlencode("'" . $pad['drive_folder_id'] . "' in parents and trashed = false")
            . '&fields=' . rawurlencode('files(' . MB_DRIVE_FIELDS . ')') . '&pageSize=' . MB_DRIVE_PAD_FILES . '&orderBy=name');
        if ($r['status'] !== 200) {
            throw mb_drive_fail($r, 'list the folder');
        }
        $files = array_map('mb_drive_file_row', (array) (json_decode($r['body'], true)['files'] ?? []));
        mb_drive_log($pdo, $pad, $agent, 'list', null, null, null, true);
        return $files;
    } catch (MbGoogleError $e) {
        mb_drive_log($pdo, $pad, $agent, 'list', null, null, null, false, 'connection');
        throw new MbDriveDenied('Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.');
    } catch (MbDriveDenied $e) {
        mb_drive_log($pdo, $pad, $agent, 'list', null, null, null, false, $e->getMessage());
        throw $e;
    }
}

/** One file's details, only if it is directly in this pad's folder. */
function mb_drive_in_folder(PDO $pdo, array $pad, string $fileId): array
{
    if (!mb_drive_valid_id($fileId)) {
        throw new MbDriveDenied('That isn\'t a file id. Use an id from list_files.');
    }
    $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', mb_drive_endpoints()['api'] . '/files/' . rawurlencode($fileId) . '?fields=' . rawurlencode(MB_DRIVE_FIELDS . ',parents,trashed,sha256Checksum,md5Checksum'));
    if ($r['status'] === 404) {
        throw new MbDriveDenied('That file isn\'t in this pad\'s folder.');
    }
    if ($r['status'] !== 200) {
        throw mb_drive_fail($r, 'look at that file');
    }
    $j = json_decode($r['body'], true);
    if (!is_array($j) || !empty($j['trashed']) || !in_array((string) $pad['drive_folder_id'], (array) ($j['parents'] ?? []), true)) {
        throw new MbDriveDenied('That file isn\'t in this pad\'s folder.');
    }
    return $j;
}

/** Read a file's text. Text files as they are; Google Docs as plain text; Google Sheets as CSV (the first sheet). Anything else: its details, not its contents. */
function mb_drive_read(PDO $pdo, array $pad, array $agent, string $fileId): array
{
    mb_drive_gate($pdo, $pad, $agent, 'read');
    $name = null;
    try {
        $f = mb_drive_in_folder($pdo, $pad, $fileId);
        $row = mb_drive_file_row($f); $name = $row['name'];
        $mime = $row['mime'];
        $api = mb_drive_endpoints()['api'] . '/files/' . rawurlencode($fileId);
        if ($mime === 'application/vnd.google-apps.document' || $mime === 'application/vnd.google-apps.spreadsheet') {
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', $api . '/export?mimeType=' . rawurlencode($mime === 'application/vnd.google-apps.document' ? 'text/plain' : 'text/csv'));
        } elseif (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/x-yaml', 'application/javascript'], true)) {
            if (($row['size'] ?? 0) > MB_DRIVE_READ_MAX) {
                throw new MbDriveDenied('That file is ' . number_format((int) $row['size']) . ' bytes; Mashpad returns up to ' . number_format(MB_DRIVE_READ_MAX) . ' bytes of text. Open it in Drive: ' . $row['link']);
            }
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', $api . '?alt=media');
        } else {
            mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, null, true, 'not text');
            return $row + ['text' => null, 'note' => 'This is a ' . ($mime ?: 'binary') . ' file, which Mashpad can\'t show as text. To get its bytes, call read_file again with as "base64" (a chunk of up to ' . number_format(MB_DRIVE_CHUNK) . ' bytes at a time, with its size and SHA-256 to check against). Its details are above.'];
        }
        if ($r['status'] !== 200) {
            throw mb_drive_fail($r, 'read that file');
        }
        $text = (string) $r['body'];
        if (strlen($text) > MB_DRIVE_READ_MAX) {
            $text = substr($text, 0, MB_DRIVE_READ_MAX);
            $note = 'Cut at ' . number_format(MB_DRIVE_READ_MAX) . ' bytes.';
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, strlen($text), true, 'not utf-8');
            return $row + ['text' => null, 'note' => 'That file isn\'t UTF-8 text, so Mashpad can\'t show it.'];
        }
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, strlen($text), true);
        return $row + ['text' => $text, 'note' => $note ?? ''];
    } catch (MbGoogleError $e) {
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, null, false, 'connection');
        throw new MbDriveDenied('Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.');
    } catch (MbDriveDenied $e) {
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, null, false, $e->getMessage());
        throw $e;
    }
}

/**
 * A file's bytes, in a bounded chunk, for a client that can decode base64: $offset and $length (at most MB_DRIVE_CHUNK) select the range, and the answer says the
 * file's size, where the next chunk starts (null at the end) and Google's SHA-256 of the whole file, so the pieces can be put together and checked. Only files in
 * the pad's folder, up to MB_DRIVE_BYTES_MAX; Google Docs and Sheets have no bytes (read them as text). Same access as reading, and recorded (name and byte range).
 */
function mb_drive_read_bytes(PDO $pdo, array $pad, array $agent, string $fileId, int $offset, ?int $length): array
{
    mb_drive_gate($pdo, $pad, $agent, 'read');
    $name = null;
    try {
        $f = mb_drive_in_folder($pdo, $pad, $fileId);
        $row = mb_drive_file_row($f); $name = $row['name'];
        if (str_starts_with($row['mime'], 'application/vnd.google-apps.')) {
            throw new MbDriveDenied('A Google ' . (str_ends_with($row['mime'], 'spreadsheet') ? 'Sheet' : (str_ends_with($row['mime'], 'document') ? 'Doc' : 'file')) . ' has no bytes to read. Read it as text (read_file without "as") instead.');
        }
        $size = (int) ($row['size'] ?? 0);
        if ($size > MB_DRIVE_BYTES_MAX) {
            throw new MbDriveDenied('That file is ' . number_format($size) . ' bytes; Mashpad reads files up to ' . number_format(MB_DRIVE_BYTES_MAX) . ' bytes. Open it in Drive: ' . $row['link']);
        }
        if ($offset < 0 || $offset > $size || ($offset === $size && $size > 0)) {
            throw new MbDriveDenied('offset ' . $offset . ' is outside the file, which is ' . number_format($size) . ' bytes. Start at 0.');
        }
        $want = max(1, min(MB_DRIVE_CHUNK, $length ?? MB_DRIVE_CHUNK));
        $end  = min($size, $offset + $want);
        $bytes = '';
        if ($size > 0) {
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', mb_drive_endpoints()['api'] . '/files/' . rawurlencode($fileId) . '?alt=media', ['Range: bytes=' . $offset . '-' . ($end - 1)]);
            if ($r['status'] !== 200 && $r['status'] !== 206) {
                throw mb_drive_fail($r, 'read that file');
            }
            $bytes = (string) $r['body'];
            if ($r['status'] === 200 && strlen($bytes) > $end - $offset) {        // a server that ignored the range: take the part asked for
                $bytes = substr($bytes, $offset, $end - $offset);
            }
        }
        $got = strlen($bytes);
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, $got, true, 'bytes ' . $offset . '-' . ($offset + $got));
        return $row + ['offset' => $offset, 'length' => $got, 'next_offset' => $offset + $got < $size ? $offset + $got : null, 'sha256' => (string) ($f['sha256Checksum'] ?? ''), 'md5' => (string) ($f['md5Checksum'] ?? ''),
                       'base64' => base64_encode($bytes)];
    } catch (MbGoogleError $e) {
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, null, false, 'connection');
        throw new MbDriveDenied('Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.');
    } catch (MbDriveDenied $e) {
        mb_drive_log($pdo, $pad, $agent, 'read', $fileId, $name, null, false, $e->getMessage());
        throw $e;
    }
}

/** A name that is safe as a file name in the folder. */
function mb_drive_clean_name(string $name): string
{
    $n = trim((string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', ' ', $name));
    if ($n === '' || mb_strlen($n) > 150 || $n === '.' || $n === '..') {
        throw new MbDriveDenied('A file name is 1 to 150 characters, with no slashes.');
    }
    return $n;
}

/** A content type from the file name, for when the agent doesn't say. */
function mb_drive_guess_mime(string $name, bool $binary): string
{
    $map = ['md' => 'text/markdown', 'markdown' => 'text/markdown', 'txt' => 'text/plain', 'csv' => 'text/csv', 'json' => 'application/json', 'html' => 'text/html', 'xml' => 'application/xml',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return $map[$ext] ?? ($binary ? 'application/octet-stream' : 'text/plain');
}

/** The id of the file in the pad's folder with this name, or null. */
function mb_drive_find_by_name(PDO $pdo, array $pad, string $name): ?string
{
    $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', mb_drive_endpoints()['api'] . '/files?q=' . rawurlencode("name = '" . mb_drive_q($name) . "' and '" . $pad['drive_folder_id'] . "' in parents and trashed = false") . '&fields=' . rawurlencode('files(id)') . '&pageSize=1');
    if ($r['status'] !== 200) {
        throw mb_drive_fail($r, 'look for that file');
    }
    $j = json_decode($r['body'], true);
    return !empty($j['files'][0]['id']) ? (string) $j['files'][0]['id'] : null;
}

/**
 * Put a file in the pad's folder. $content is text, or base64 when $base64. $ifExists: 'error' (default), 'replace' (change what is there) or 'new' (add another with the same name).
 * Returns the file's row plus 'created' => bool.
 */
function mb_drive_create(PDO $pdo, array $pad, array $agent, string $name, string $content, bool $base64, ?string $mime, string $ifExists): array
{
    mb_drive_gate($pdo, $pad, $agent, 'write');
    $action = 'create';
    try {
        $name = mb_drive_clean_name($name);
        if (!in_array($ifExists, ['error', 'replace', 'new'], true)) {
            throw new MbDriveDenied('if_exists is "error", "replace" or "new".');
        }
        if ($base64) {
            $raw = base64_decode(preg_replace('/\s+/', '', $content), true);
            if ($raw === false) {
                throw new MbDriveDenied('content_base64 isn\'t valid base64.');
            }
        } else {
            $raw = $content;
        }
        if (strlen($raw) > MB_DRIVE_FILE_MAX) {
            throw new MbDriveDenied('That file is ' . number_format(strlen($raw)) . ' bytes; the most Mashpad uploads in one call is ' . number_format(MB_DRIVE_FILE_MAX) . '.');
        }
        $mime = $mime !== null && preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $mime) ? $mime : mb_drive_guess_mime($name, $base64);
        $existing = $ifExists === 'new' ? null : mb_drive_find_by_name($pdo, $pad, $name);
        if ($existing !== null && $ifExists === 'error') {
            throw new MbDriveDenied('A file called "' . $name . '" is already in the folder. Send if_exists "replace" to change it, or "new" to add another.');
        }
        $up = mb_drive_endpoints()['upload'];
        if ($existing !== null) {
            $action = 'replace';
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'PATCH', $up . '/files/' . rawurlencode($existing) . '?uploadType=media&fields=' . rawurlencode(MB_DRIVE_FIELDS), ['Content-Type: ' . $mime], $raw);
        } else {
            $count = $pdo->prepare('SELECT COUNT(*) FROM drive_log WHERE pad_id = ? AND action = \'create\' AND ok = 1');
            $count->execute([$pad['id']]);
            if ((int) $count->fetchColumn() >= MB_DRIVE_PAD_FILES && count(mb_drive_list_quiet($pdo, $pad)) >= MB_DRIVE_PAD_FILES) {
                throw new MbDriveDenied('This pad\'s folder already holds ' . MB_DRIVE_PAD_FILES . ' files, the most Mashpad allows.');
            }
            $b = 'mashpad' . bin2hex(random_bytes(8));
            $body = "--$b\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode(['name' => $name, 'parents' => [(string) $pad['drive_folder_id']]]) . "\r\n--$b\r\nContent-Type: $mime\r\n\r\n" . $raw . "\r\n--$b--";
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'POST', $up . '/files?uploadType=multipart&fields=' . rawurlencode(MB_DRIVE_FIELDS), ['Content-Type: multipart/related; boundary=' . $b], $body);
        }
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw mb_drive_fail($r, 'save that file');
        }
        $f = mb_drive_file_row((array) json_decode($r['body'], true));
        mb_drive_log($pdo, $pad, $agent, $action, $f['id'], $name, strlen($raw), true);
        return $f + ['created' => $action === 'create'];
    } catch (MbGoogleError $e) {
        mb_drive_log($pdo, $pad, $agent, $action, null, $name, null, false, 'connection');
        throw new MbDriveDenied('Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.');
    } catch (MbDriveDenied $e) {
        mb_drive_log($pdo, $pad, $agent, $action, null, mb_substr($name, 0, 200), null, false, $e->getMessage());
        throw $e;
    }
}

/** The folder's files without logging or checking access (for a count). */
function mb_drive_list_quiet(PDO $pdo, array $pad): array
{
    $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'GET', mb_drive_endpoints()['api'] . '/files?q=' . rawurlencode("'" . $pad['drive_folder_id'] . "' in parents and trashed = false") . '&fields=' . rawurlencode('files(id)') . '&pageSize=500');
    return $r['status'] === 200 ? (array) (json_decode($r['body'], true)['files'] ?? []) : [];
}

/**
 * Add rows to a Google Sheet in the pad's folder (or replace its contents). $fileId names an existing sheet in the folder; otherwise $name is found or made.
 * $rows: a list of lists of cells (text or numbers). Returns ['file' => row, 'rows' => n, 'created' => bool].
 */
function mb_drive_sheet_rows(PDO $pdo, array $pad, array $agent, ?string $fileId, ?string $name, array $rows, string $mode, string $sheet): array
{
    mb_drive_gate($pdo, $pad, $agent, 'write');
    $label = $name;
    try {
        if (!in_array($mode, ['append', 'replace'], true)) {
            throw new MbDriveDenied('mode is "append" or "replace".');
        }
        if (!$rows || count($rows) > MB_SHEET_MAX_ROWS) {
            throw new MbDriveDenied('Send between 1 and ' . MB_SHEET_MAX_ROWS . ' rows at a time.');
        }
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !$row || count($row) > MB_SHEET_MAX_COLS) {
                throw new MbDriveDenied('Each row is a list of 1 to ' . MB_SHEET_MAX_COLS . ' cells.');
            }
            $clean[] = array_map(function ($c) {
                if (is_array($c) || is_object($c)) {
                    throw new MbDriveDenied('A cell is text or a number.');
                }
                $s = is_bool($c) ? ($c ? 'TRUE' : 'FALSE') : (string) $c;
                return mb_strlen($s) > MB_SHEET_MAX_CELL ? mb_substr($s, 0, MB_SHEET_MAX_CELL) : $s;
            }, array_values($row));
        }
        if (preg_match('/^[A-Za-z0-9 _.\-]{1,50}$/', $sheet) !== 1 && $sheet !== '') {
            throw new MbDriveDenied('A sheet (tab) name is up to 50 letters, numbers, spaces, - _ and .');
        }
        $created = false;
        if ($fileId !== null && $fileId !== '') {
            $f = mb_drive_in_folder($pdo, $pad, $fileId);
            if (($f['mimeType'] ?? '') !== 'application/vnd.google-apps.spreadsheet') {
                throw new MbDriveDenied('That file isn\'t a Google Sheet.');
            }
            $row = mb_drive_file_row($f);
        } else {
            $label = mb_drive_clean_name((string) $name);
            $id = mb_drive_find_by_name($pdo, $pad, $label);
            if ($id === null) {
                $made = mb_drive_raw($pdo, (int) $pad['owner_id'], 'POST', mb_drive_endpoints()['api'] . '/files?fields=' . rawurlencode(MB_DRIVE_FIELDS), ['Content-Type: application/json'],
                    json_encode(['name' => $label, 'mimeType' => 'application/vnd.google-apps.spreadsheet', 'parents' => [(string) $pad['drive_folder_id']]]));
                if ($made['status'] < 200 || $made['status'] >= 300) {
                    throw mb_drive_fail($made, 'make that sheet');
                }
                $row = mb_drive_file_row((array) json_decode($made['body'], true));
                $created = true;
            } else {
                $f = mb_drive_in_folder($pdo, $pad, $id);
                if (($f['mimeType'] ?? '') !== 'application/vnd.google-apps.spreadsheet') {
                    throw new MbDriveDenied('"' . $label . '" is in the folder but isn\'t a Google Sheet. Pick another name.');
                }
                $row = mb_drive_file_row($f);
            }
        }
        $label = $row['name'];
        $range = $sheet !== '' ? "'" . str_replace("'", "''", $sheet) . "'!A1" : 'A1';
        $sheets = mb_drive_endpoints()['sheets'] . '/spreadsheets/' . rawurlencode($row['id']) . '/values/' . rawurlencode($range);
        $hdr = ['Content-Type: application/json'];
        if ($mode === 'replace') {
            $cl = mb_drive_raw($pdo, (int) $pad['owner_id'], 'POST', $sheets . ':clear', $hdr, '{}');
            if ($cl['status'] !== 200) {
                throw mb_drive_fail($cl, 'clear that sheet');
            }
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'PUT', $sheets . '?valueInputOption=USER_ENTERED', $hdr, json_encode(['range' => $range, 'majorDimension' => 'ROWS', 'values' => $clean]));
        } else {
            $r = mb_drive_raw($pdo, (int) $pad['owner_id'], 'POST', $sheets . ':append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS', $hdr, json_encode(['majorDimension' => 'ROWS', 'values' => $clean]));
        }
        if ($r['status'] !== 200) {
            throw mb_drive_fail($r, 'write to that sheet');
        }
        mb_drive_log($pdo, $pad, $agent, 'sheet_rows', $row['id'], $label, count($clean), true, $mode);
        return ['file' => $row, 'rows' => count($clean), 'created' => $created];
    } catch (MbGoogleError $e) {
        mb_drive_log($pdo, $pad, $agent, 'sheet_rows', null, $label, null, false, 'connection');
        throw new MbDriveDenied('Google no longer lets Mashpad into the owner\'s Drive. Tell the pad\'s owner to reconnect it on the Storage page.');
    } catch (MbDriveDenied $e) {
        mb_drive_log($pdo, $pad, $agent, 'sheet_rows', $fileId ?: null, $label !== null ? mb_substr($label, 0, 200) : null, null, false, $e->getMessage());
        throw $e;
    }
}

/** The most recent things agents did in this pad's folder, for its owner. */
function mb_drive_recent(PDO $pdo, int $padId, int $limit = 15): array
{
    $q = $pdo->prepare('SELECT l.action, l.file_name, l.bytes, l.ok, l.detail, UNIX_TIMESTAMP(l.created_at) AS ts, a.handle FROM drive_log l JOIN principals a ON a.id = l.agent_id WHERE l.pad_id = ? ORDER BY l.id DESC LIMIT ' . max(1, min(100, $limit)));
    $q->execute([$padId]);
    return $q->fetchAll();
}
