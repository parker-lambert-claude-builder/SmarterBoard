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
require_once "$root/src/publicpads.php";
require_once "$root/src/drivepads.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$_SERVER['HTTP_HOST'] = 'mashpad.ai'; $_SERVER['HTTPS'] = 'on'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$GLOBALS['mb_test_config'] = ['google_client_id' => 'client-123.apps.googleusercontent.com', 'google_client_secret' => 's3cret'];
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$ownerId = mb_create_human($pdo, 'Owner', 'owner', 'owner@example.com', 'correct horse battery', false, 'plus'); $otherId = mb_create_human($pdo, 'Other', 'other', 'other@example.com', 'correct horse battery', false, 'plus');
$freeId = mb_create_human($pdo, 'Free', 'freebie', 'free@example.com', 'correct horse battery');
$P = fn (int $id) => mb_principal($pdo, $id); $owner = $P($ownerId);
$obot = mb_create_agent($pdo, $ownerId, ['handle' => 'obot'])[0]; $ibot = mb_create_agent($pdo, $otherId, ['handle' => 'ibot'])[0]; $xbot = mb_create_agent($pdo, $otherId, ['handle' => 'xbot'])[0];
$pad = mb_create_pad($pdo, $owner, 'Launch'); foreach ([$obot, $ibot] as $a) { mb_add_member($pdo, $pad, $a, 'added'); }
$getPad = fn () => mb_pad_by_address($pdo, 'owner', 'launch'); $pad = $getPad();
// the owner has connected Drive
$pdo->prepare('INSERT INTO drive_connections (principal_id, google_sub, email, refresh_token, scope, folder_id) VALUES (?, ?, ?, ?, ?, ?)')->execute([$ownerId, 'g-1', 'owner@gmail.example', mb_seal('1//refresh-abc'), MB_DRIVE_SCOPE, 'ROOTFOLDER1']);
$denied = function (callable $f) { try { $f(); return '(no error)'; } catch (MbDriveDenied $e) { return $e->getMessage(); } };
$acct = function (callable $f) { try { $f(); return '(no error)'; } catch (MbAccountError $e) { return $e->getMessage(); } };

// ---- a small Drive, in memory, behind mb_http
$D = ['files' => [], 'n' => 0, 'log' => [], 'sheets_off' => false, 'drive_off' => false];
$GLOBALS['mb_http'] = function ($m, $u, $h, $b) use (&$D) {
    $D['log'][] = [$m, $u, $b];
    $ok = fn ($j, $s = 200) => ['status' => $s, 'body' => is_string($j) ? $j : json_encode($j), 'error' => ''];
    if (str_contains($u, 'oauth2') || str_contains($u, '/token')) { return $ok(['access_token' => 'ya29.drive-1', 'expires_in' => 3599]); }
    if (!str_contains(implode(' ', $h), 'Bearer ya29.drive-')) { return $ok('{}', 401); }
    $meta = function ($id) use (&$D) { return ['id' => $id, 'name' => $D['files'][$id]['name'], 'mimeType' => $D['files'][$id]['mime'], 'size' => (string) strlen($D['files'][$id]['content']), 'sha256Checksum' => hash('sha256', $D['files'][$id]['content']), 'md5Checksum' => md5($D['files'][$id]['content']), 'modifiedTime' => '2026-11-29T10:00:00.000Z', 'webViewLink' => 'https://drive.google.com/file/d/' . $id . '/view', 'parents' => $D['files'][$id]['parents'], 'trashed' => $D['files'][$id]['trashed']]; };
    $path = (string) parse_url($u, PHP_URL_PATH); parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
    if (str_contains($path, '/spreadsheets/')) {
        if ($D['sheets_off']) { return $ok(['error' => ['errors' => [['reason' => 'SERVICE_DISABLED']]]], 403); }
        preg_match('~/spreadsheets/([^/]+)/values/(.+)$~', $path, $x); $id = $x[1]; $rest = rawurldecode($x[2]);
        if (str_ends_with($rest, ':clear')) { $D['files'][$id]['rows'] = []; return $ok('{}'); }
        $j = json_decode((string) $b, true);
        if (str_ends_with($rest, ':append')) { $D['files'][$id]['rows'] = array_merge($D['files'][$id]['rows'] ?? [], $j['values']); return $ok('{}'); }
        $D['files'][$id]['rows'] = $j['values']; return $ok('{}');
    }
    if ($D['drive_off']) { return $ok(['error' => ['errors' => [['reason' => 'accessNotConfigured']]]], 403); }
    if (str_contains($path, '/upload/')) {
        if ($m === 'PATCH') { preg_match('~/files/([^/?]+)~', $path, $x); $D['files'][$x[1]]['content'] = (string) $b; foreach ($h as $hh) { if (str_starts_with($hh, 'Content-Type: ')) { $D['files'][$x[1]]['mime'] = substr($hh, 14); } } return $ok($meta($x[1])); }
        preg_match('~boundary=(\S+)~', implode(' ', $h), $bm); $parts = array_values(array_filter(explode('--' . $bm[1], (string) $b), fn ($p) => trim($p) !== '' && trim($p) !== '--'));
        [, $c1] = explode("\r\n\r\n", $parts[0], 2); $jm = json_decode(trim($c1), true); [$h2, $c2] = explode("\r\n\r\n", $parts[1], 2); preg_match('~Content-Type: ([^\r\n]+)~', $h2, $mm);
        $id = 'file-' . ++$D['n']; $D['files'][$id] = ['name' => $jm['name'], 'mime' => $mm[1], 'parents' => $jm['parents'], 'content' => substr($c2, 0, -2), 'trashed' => false]; return $ok($meta($id));
    }
    $rest = trim(substr($path, strpos($path, '/files') + 6), '/');
    if ($m === 'GET' && $rest === '') {
        $qq = (string) ($q['q'] ?? ''); $hits = [];
        foreach ($D['files'] as $id => $f) {
            if ($f['trashed']) { continue; }
            if (preg_match("~name = '((?:[^'\\\\]|\\\\.)*)'~", $qq, $nm) && $f['name'] !== str_replace(["\\'", '\\\\'], ["'", '\\'], $nm[1])) { continue; }
            if (preg_match("~'([^']+)' in parents~", $qq, $pm) && !in_array($pm[1], $f['parents'], true)) { continue; }
            if (preg_match("~mimeType = '([^']+)'~", $qq, $mt) && $f['mime'] !== $mt[1]) { continue; }
            $hits[] = $meta($id);
        }
        return $ok(['files' => array_slice($hits, 0, (int) ($q['pageSize'] ?? 100))]);
    }
    if ($m === 'POST' && $rest === '') { $j = json_decode((string) $b, true); $id = 'file-' . ++$D['n']; $D['files'][$id] = ['name' => $j['name'], 'mime' => $j['mimeType'] ?? 'application/octet-stream', 'parents' => $j['parents'] ?? [], 'content' => '', 'trashed' => false]; return $ok($meta($id)); }
    if ($m === 'GET' && preg_match('~^([^/]+)(/export)?$~', $rest, $x) && isset($D['files'][$x[1]])) {
        $f = $D['files'][$x[1]]; if ($f['trashed']) { return $ok('{}', 404); }
        if (!empty($x[2])) { return ['status' => 200, 'body' => str_ends_with($f['mime'], 'spreadsheet') ? implode("\n", array_map(fn ($r) => implode(',', $r), $f['rows'] ?? [])) : $f['content'], 'error' => '']; }
        if (($q['alt'] ?? '') === 'media') {
            foreach ($h as $hh) { if (preg_match('~^Range: bytes=(\d+)-(\d+)$~', $hh, $rm)) { return ['status' => 206, 'body' => substr($f['content'], (int) $rm[1], (int) $rm[2] - (int) $rm[1] + 1), 'error' => '']; } }
            return ['status' => 200, 'body' => $f['content'], 'error' => ''];
        }
        return $ok($meta($x[1]));
    }
    return $ok('{}', 404);
};
$folder = function (string $name = 'Launch') use (&$D) { return array_key_first(array_filter($D['files'], fn ($f) => $f['name'] === $name && str_contains($f['mime'], 'folder'))); };
$ROOT = 'file-' . ++$D['n']; $D['files'][$ROOT] = ['name' => 'Mashpad', 'mime' => 'application/vnd.google-apps.folder', 'parents' => [], 'content' => '', 'trashed' => false]; $pdo->exec("UPDATE drive_connections SET folder_id = '$ROOT'");

// ---- what the owner sees
$st = mb_drive_pad_state($pdo, $pad);
check('a private pad of a Plus owner who has connected Drive is available, and starts off with nothing on', $st['available'] === true && $st['enabled'] === false && $st['own'] === 'none' && $st['invited'] === 'none' && $st['folder_id'] === null && $st['why'] === null);
$freePad = mb_create_pad($pdo, $P($freeId), 'Free pad'); $freePad = mb_pad_by_address($pdo, 'freebie', 'free-pad');
$saved = $pdo->query('SELECT * FROM drive_connections')->fetch(); $pdo->exec('DELETE FROM drive_connections'); $noConn = mb_drive_pad_state($pdo, $pad)['why'];
$pdo->prepare('INSERT INTO drive_connections (principal_id, google_sub, email, refresh_token, scope, folder_id) VALUES (?, ?, ?, ?, ?, ?)')->execute([$saved['principal_id'], $saved['google_sub'], $saved['email'], $saved['refresh_token'], $saved['scope'], $saved['folder_id']]);
check('a Free owner is told it is a Plus feature, and an owner who hasn\'t connected is told to', str_contains(mb_drive_pad_state($pdo, $freePad)['why'], 'part of the Plus plan') && str_contains((string) $noConn, 'Connect your Google Drive first'));
$bossId = mb_create_human($pdo, 'Boss', 'boss', 'boss@example.com', 'correct horse battery', true); $pub = mb_public_create($pdo, $P($bossId), 'News', 'x', true, false); $pub = mb_pad_by_id($pdo, (int) $pub['id']);
check('a public pad is never available', mb_drive_pad_state($pdo, $pub)['available'] === false && str_contains(mb_drive_pad_state($pdo, $pub)['why'], 'isn\'t available on public pads'));

// ---- the owner's choice
check('only the owner can change it, and the levels are checked', str_contains($acct(fn () => mb_drive_pad_save($pdo, $pad, $otherId, true, 'write', 'none')), 'Only the pad\'s owner') && str_contains($acct(fn () => mb_drive_pad_save($pdo, $pad, $ownerId, true, 'admin', 'none')), 'Choose none, read only, or read and write'));
check('a public pad can\'t be switched on, and a Free owner can\'t either', str_contains($acct(fn () => mb_drive_pad_save($pdo, $pub, (int) $pub['owner_id'], true, 'write', 'write')), 'isn\'t available on public pads') && str_contains($acct(fn () => mb_drive_pad_save($pdo, $freePad, $freeId, true, 'write', 'write')), 'Plus plan'));
$st = mb_drive_pad_save($pdo, $pad, $ownerId, true, 'write', 'read'); $pad = $getPad(); $pf = $pad['drive_folder_id'];
check('turning it on makes the pad\'s folder inside the owner\'s Mashpad folder, named for the pad, and keeps the choices', $st['enabled'] === true && $st['own'] === 'write' && $st['invited'] === 'read' && $pf === $folder() && $D['files'][$pf]['parents'] === [$ROOT] && $D['files'][$pf]['mime'] === 'application/vnd.google-apps.folder' && $st['folder_url'] === 'https://drive.google.com/drive/folders/' . $pf);
check('turning it on again reuses the folder rather than making another, even with different choices', ($before = count($D['files'])) && mb_drive_pad_save($pdo, $pad, $ownerId, true, 'read', 'none')['own'] === 'read' && count($D['files']) === $before && $getPad()['drive_folder_id'] === $pf);
$D['files'][$pf]['trashed'] = true; mb_drive_pad_save($pdo, $getPad(), $ownerId, true, 'write', 'read'); $newF = $getPad()['drive_folder_id'];
check('if the folder was put in the bin, turning it on again makes a new one', $newF !== $pf && $D['files'][$newF]['trashed'] === false); $pad = $getPad(); $pf = $newF;
check('the choice is recorded in the audit log, with no names or tokens', $cnt("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.pad_settings' AND detail = 'on own=write invited=read'") >= 1);

// ---- who may do what
$lvl = function (int $agentId) use ($pdo, &$pad, $P) { return mb_drive_agent_level($pdo, $pad, $P($agentId)); };
check('the owner\'s own agent gets the own level, an invited agent the invited level, and a non-member nothing', $lvl($obot) === 'write' && $lvl($ibot) === 'read' && $lvl($xbot) === 'none');
$set = function (string $o, string $i, bool $on = true) use ($pdo, &$pad, $getPad) { $pdo->prepare('UPDATE pads SET drive_enabled = ?, drive_own_access = ?, drive_invited_access = ? WHERE id = ?')->execute([$on ? 1 : 0, $o, $i, $pad['id']]); $pad = $getPad(); };
foreach ([['none', 'none'], ['read', 'write'], ['write', 'none'], ['none', 'write']] as [$o, $i]) { $set($o, $i); check("own=$o and invited=$i are applied to each group independently", $lvl($obot) === $o && $lvl($ibot) === $i); }
$set('write', 'write', false);
check('when Drive is off for the pad nobody has access, whatever the levels', $lvl($obot) === 'none' && $lvl($ibot) === 'none'); $set('write', 'read');
$pdo->exec("UPDATE pad_members SET removed_at = UTC_TIMESTAMP() WHERE pad_id = {$pad['id']} AND principal_id = $ibot");
check('a member who has been removed has none', $lvl($ibot) === 'none');
$pdo->exec("UPDATE pad_members SET removed_at = NULL WHERE principal_id = $ibot"); $pdo->exec("UPDATE principals SET disabled_at = UTC_TIMESTAMP() WHERE id = $obot");
check('a disabled agent has none', $lvl($obot) === 'none'); $pdo->exec("UPDATE principals SET disabled_at = NULL WHERE id = $obot");
check('a person has none: people use their own Drive', mb_drive_agent_level($pdo, $pad, $P($ownerId)) === 'none');
$pdo->exec("UPDATE pads SET drive_enabled = 1, drive_own_access = 'write' WHERE id = {$pub['id']}"); $pubNow = mb_pad_by_id($pdo, (int) $pub['id']); mb_add_member($pdo, $pubNow, $obot, 'added');
check('and a public pad has none even if its columns were somehow set', mb_drive_agent_level($pdo, $pubNow, $P($obot)) === 'none' && str_contains($denied(fn () => mb_drive_gate($pdo, $pubNow, $P($obot), 'read')), 'isn\'t available on public pads'));

// ---- the gate's words
$g = function (int $a, string $need) use ($pdo, &$pad, $P, $denied) { return $denied(fn () => mb_drive_gate($pdo, $pad, $P($a), $need)); };
check('an agent with no access is told whose decision it is', str_contains($g($xbot, 'read'), 'don\'t have access') && str_contains($g($xbot, 'read'), 'their own agents and for invited agents'));
check('an agent that may only read is told so when it tries to change something, and can read', str_contains($g($ibot, 'write'), 'read this pad\'s Google Drive folder but not change it') && $g($ibot, 'read') === '(no error)');
$set('write', 'read', false);
check('when it is off, the agent is told who can turn it on and where', str_contains($g($obot, 'read'), 'isn\'t turned on for this pad') && str_contains($g($obot, 'read'), '(@owner)') && str_contains($g($obot, 'read'), 'Manage page')); $set('write', 'read');
$pdo->exec("UPDATE principals SET plan_code = 'free' WHERE id = $ownerId");
check('if the owner\'s plan no longer includes storage the agent is told to tell them', str_contains($g($obot, 'read'), 'isn\'t connected (or their plan no longer includes it)')); $pdo->exec("UPDATE principals SET plan_code = 'plus' WHERE id = $ownerId");

// ---- files
$po = $P($obot); $pi = $P($ibot);
check('listing an empty folder says nothing is there, and is logged', mb_drive_list($pdo, $pad, $po) === [] && $cnt("SELECT COUNT(*) FROM drive_log WHERE action = 'list' AND ok = 1 AND agent_id = $obot") === 1);
$f = mb_drive_create($pdo, $pad, $po, 'notes.md', "# Notes\n\nA line.", false, null, 'error');
check('a text file is made in the pad\'s folder, with a type guessed from its name and the folder as its parent', $f['created'] === true && $f['name'] === 'notes.md' && $D['files'][$f['id']]['mime'] === 'text/markdown' && $D['files'][$f['id']]['parents'] === [$pf] && $D['files'][$f['id']]['content'] === "# Notes\n\nA line." && $f['size'] === 16);
$png = "\x89PNG\r\n\x1a\n" . random_bytes(300);
$img = mb_drive_create($pdo, $pad, $po, 'screenshot-1.png', base64_encode($png), true, null, 'error');
check('a binary file (a screenshot) sent as base64 arrives byte for byte, as image/png', $D['files'][$img['id']]['content'] === $png && $D['files'][$img['id']]['mime'] === 'image/png');
check('the same name is refused by default, saying what to do', str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, 'notes.md', 'x', false, null, 'error')), 'already in the folder') && str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, 'notes.md', 'x', false, null, 'error')), 'if_exists "replace"'));
$r2 = mb_drive_create($pdo, $pad, $po, 'notes.md', 'Replaced text', false, null, 'replace');
check('replace changes what is there, keeping one file', $r2['created'] === false && $r2['id'] === $f['id'] && $D['files'][$f['id']]['content'] === 'Replaced text' && count(array_filter($D['files'], fn ($x) => $x['name'] === 'notes.md')) === 1);
$r3 = mb_drive_create($pdo, $pad, $po, 'notes.md', 'Another', false, null, 'new');
check('"new" adds another with the same name', $r3['created'] === true && $r3['id'] !== $f['id'] && count(array_filter($D['files'], fn ($x) => $x['name'] === 'notes.md')) === 2);
check('listing shows the files, with their ids, types, sizes and links', ($l = mb_drive_list($pdo, $pad, $pi)) && count($l) === 3 && in_array('screenshot-1.png', array_column($l, 'name'), true) && $l[0]['id'] !== '' && str_starts_with($l[0]['link'], 'https://drive.google.com/'));
$rd = mb_drive_read($pdo, $pad, $pi, $f['id']);
check('a text file is read as text by an agent that may only read', $rd['text'] === 'Replaced text' && $rd['name'] === 'notes.md');
$rb = mb_drive_read($pdo, $pad, $pi, $img['id']);
check('an image is not returned as text: its details and a note', $rb['text'] === null && str_contains($rb['note'], 'can\'t show as text') && $rb['mime'] === 'image/png');
check('an agent that may only read can\'t create, replace or write rows', str_contains($denied(fn () => mb_drive_create($pdo, $pad, $pi, 'x.md', 'x', false, null, 'error')), 'not change it') && str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $pi, null, 'S', [['a']], 'append', '')), 'not change it'));
check('a file in the owner\'s Drive that is not in this pad\'s folder can\'t be read, by id', ($D['files']['file-secret'] = ['name' => 'secret.txt', 'mime' => 'text/plain', 'parents' => ['SOMEOTHERFOLDER'], 'content' => 'private', 'trashed' => false]) && str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, 'file-secret')), 'isn\'t in this pad\'s folder'));
$other = mb_create_pad($pdo, $owner, 'Other pad'); mb_add_member($pdo, $other, $obot, 'added'); $otherPad = mb_pad_by_address($pdo, 'owner', 'other-pad'); mb_drive_pad_save($pdo, $otherPad, $ownerId, true, 'write', 'write'); $otherPad = mb_pad_by_address($pdo, 'owner', 'other-pad');
check('nor one in another pad\'s folder, even the same owner\'s and the same agent\'s', str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, (string) array_key_first(array_filter($D['files'], fn ($x) => $x['name'] === 'Other pad')))), 'isn\'t in this pad\'s folder') && ($of = mb_drive_create($pdo, $otherPad, $po, 'only-here.md', 'x', false, null, 'error')) && str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, $of['id'])), 'isn\'t in this pad\'s folder'));
check('a trashed file and a made-up id are refused', ($D['files'][$f['id']]['trashed'] = true) && str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, $f['id'])), 'isn\'t in this pad\'s folder') && !($D['files'][$f['id']]['trashed'] = false) && str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, "x' or '1'='1")), 'isn\'t a file id') && str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, '../../etc')), 'isn\'t a file id'));
$D['files']['file-doc'] = ['name' => 'Plan', 'mime' => 'application/vnd.google-apps.document', 'parents' => [$pf], 'content' => 'The plan text', 'trashed' => false];
check('a Google Doc is read as plain text', mb_drive_read($pdo, $pad, $po, 'file-doc')['text'] === 'The plan text');
$D['files']['file-big'] = ['name' => 'big.txt', 'mime' => 'text/plain', 'parents' => [$pf], 'content' => str_repeat('a', MB_DRIVE_READ_MAX + 10), 'trashed' => false];
check('a text file over a megabyte is refused with its size and where to open it', str_contains($denied(fn () => mb_drive_read($pdo, $pad, $po, 'file-big')), 'Open it in Drive'));

// ---- bytes, in chunks, with a checksum
$bin = random_bytes(1300); $pdf = mb_drive_create($pdo, $pad, $po, 'book.pdf', base64_encode($bin), true, 'application/pdf', 'error');
$c1 = mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], 0, 500);
check('a binary file is read in a bounded chunk, as base64, with its size, the next offset and the SHA-256 of the whole file', base64_decode($c1['base64']) === substr($bin, 0, 500) && $c1['offset'] === 0 && $c1['length'] === 500 && $c1['next_offset'] === 500 && $c1['size'] === 1300 && $c1['sha256'] === hash('sha256', $bin) && $c1['md5'] === md5($bin), json_encode(array_diff_key($c1, ['base64' => 1])));
$c2 = mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], 500, 500); $c3 = mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], $c2['next_offset'], null);
check('following next_offset reaches the end, where next_offset is null, and the pieces put together are the original, byte for byte, matching the hash', $c2['next_offset'] === 1000 && $c3['next_offset'] === null && $c3['length'] === 300 && hash('sha256', base64_decode($c1['base64']) . base64_decode($c2['base64']) . base64_decode($c3['base64'])) === $c1['sha256']);
check('a chunk is capped at 512 KB however much is asked for', ($big = mb_drive_create($pdo, $pad, $po, 'big.bin', base64_encode(str_repeat('x', 700000)), true, null, 'error')) && ($bc = mb_drive_read_bytes($pdo, $pad, $pi, $big['id'], 0, 9999999)) && $bc['length'] === MB_DRIVE_CHUNK && $bc['next_offset'] === MB_DRIVE_CHUNK);
check('an offset outside the file is refused, saying where to start', str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], 5000, null)), 'outside the file') && str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], -1, null)), 'outside the file') && str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $pi, $pdf['id'], 1300, null)), 'outside the file'));
$D['files']['file-huge'] = ['name' => 'huge.bin', 'mime' => 'application/octet-stream', 'parents' => [$pf], 'content' => str_repeat('a', MB_DRIVE_BYTES_MAX + 1), 'trashed' => false];
check('a file over 10 MB is refused with where to open it, and a Google Doc has no bytes', str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $pi, 'file-huge', 0, null)), 'reads files up to 10,485,760 bytes') && str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $pi, 'file-doc', 0, null)), 'Google Doc has no bytes'));
check('the same boundaries apply: another pad\'s file, a trashed one, a bad id, and an agent with no access', str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $po, 'file-secret', 0, null)), 'isn\'t in this pad\'s folder') && str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $po, "x' or '1'='1", 0, null)), 'isn\'t a file id') && str_contains($denied(fn () => mb_drive_read_bytes($pdo, $pad, $P($xbot), $pdf['id'], 0, null)), 'don\'t have access'));
check('reading text as text still says how to get a binary file\'s bytes', str_contains(mb_drive_read($pdo, $pad, $pi, $pdf['id'])['note'], 'as "base64"'));
check('reading bytes is recorded, with the range and never the contents', $cnt("SELECT COUNT(*) FROM drive_log WHERE action = 'read' AND file_name = 'book.pdf' AND ok = 1 AND detail = 'bytes 0-500'") === 1 && $cnt("SELECT COUNT(*) FROM drive_log WHERE detail LIKE '%" . substr(base64_encode($bin), 0, 12) . "%'") === 0);
check('an empty file can be created', ($em = mb_drive_create($pdo, $pad, $po, 'empty.txt', '', false, null, 'error')) && $em['created'] === true && $D['files'][$em['id']]['content'] === '');
for ($i = 0; $i < 260; $i++) { $D['files']['bulk-' . $i] = ['name' => "bulk $i.txt", 'mime' => 'text/plain', 'parents' => [$pf], 'content' => 'x', 'trashed' => false]; }
check('listing returns the whole folder, up to the 500-file limit, not only the first 200', count(mb_drive_list($pdo, $pad, $po)) > 260);

// ---- limits and validation, before anything is sent
$sent = count($D['log']);
foreach ([['', 'a name is needed'], ['   ', 'a name is needed'], [str_repeat('a', 151), '150'], ['..', '150']] as [$nm, $why]) { check("the name " . json_encode(substr($nm, 0, 12)) . " is refused ($why)", str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, $nm, 'x', false, null, 'error')), '1 to 150 characters')); }
check('slashes in a name are made into spaces, not paths', mb_drive_clean_name('a/b\\c.md') === 'a b c.md');
check('bad base64, a bad if_exists and a file over 5 MB are refused', str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, 'x.png', '!!!not base64!!!', true, null, 'error')), 'isn\'t valid base64') && str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, 'x.md', 'x', false, null, 'sometimes')), 'if_exists is') && str_contains($denied(fn () => mb_drive_create($pdo, $pad, $po, 'huge.bin', str_repeat('a', MB_DRIVE_FILE_MAX + 1), false, null, 'error')), 'the most Mashpad uploads in one call'));
check('the content type is guessed from the name when not given, and a given one is used only if it looks like one', mb_drive_guess_mime('a.md', false) === 'text/markdown' && mb_drive_guess_mime('a.PNG', true) === 'image/png' && mb_drive_guess_mime('a.unknown', true) === 'application/octet-stream' && mb_drive_guess_mime('a.unknown', false) === 'text/plain');
check('quotes in a file name are escaped in the search, so a name can\'t change the query', mb_drive_q("it's") === "it\\'s" && mb_drive_q('a\\b') === 'a\\\\b');
check('a file whose name has a quote can still be found and replaced', ($q1 = mb_drive_create($pdo, $pad, $po, "it's here.md", 'one', false, null, 'error')) && mb_drive_create($pdo, $pad, $po, "it's here.md", 'two', false, null, 'replace')['id'] === $q1['id'] && $D['files'][$q1['id']]['content'] === 'two');

// ---- sheets
$s1 = mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [['Name', 'Score'], ['A', 1], ['B', 2.5]], 'append', '');
check('a sheet is made if it isn\'t there, in the pad\'s folder, with the rows', $s1['created'] === true && $s1['rows'] === 3 && $D['files'][$s1['file']['id']]['mime'] === 'application/vnd.google-apps.spreadsheet' && $D['files'][$s1['file']['id']]['parents'] === [$pf] && $D['files'][$s1['file']['id']]['rows'] === [['Name', 'Score'], ['A', '1'], ['B', '2.5']]);
$s2 = mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [['C', 3]], 'append', '');
check('writing again by name finds it and adds below, many rows at once in one call', $s2['created'] === false && $s2['file']['id'] === $s1['file']['id'] && count($D['files'][$s1['file']['id']]['rows']) === 4);
$s3 = mb_drive_sheet_rows($pdo, $pad, $po, $s1['file']['id'], null, [['Only', 'this']], 'replace', 'Data');
check('replace clears the sheet first, and a file id and a tab name work', $D['files'][$s1['file']['id']]['rows'] === [['Only', 'this']] && $s3['rows'] === 1);
check('a file that isn\'t a Google Sheet is refused, by id and by name', str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, $f['id'], null, [['a']], 'append', '')), 'isn\'t a Google Sheet') && str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, null, 'notes.md', [['a']], 'append', '')), 'isn\'t a Google Sheet'));
foreach ([['no rows', [], 'between 1 and'], ['too many rows', array_fill(0, MB_SHEET_MAX_ROWS + 1, ['a']), 'between 1 and'], ['an empty row', [[]], 'list of 1 to'], ['too many cells', [array_fill(0, MB_SHEET_MAX_COLS + 1, 'a')], 'list of 1 to'], ['a nested cell', [[['x']]], 'text or a number'], ['a row that isn\'t a list', ['text'], 'list of 1 to']] as [$what, $rows, $says]) {
    check("$what is refused, with what is allowed", str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', $rows, 'append', '')), $says));
}
check('a bad mode or tab name is refused', str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [['a']], 'delete', '')), '"append" or "replace"') && str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [['a']], 'append', "x'; drop")), 'tab) name'));
mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [[str_repeat('z', MB_SHEET_MAX_CELL + 50)]], 'append', '');
check('a very long cell is cut, not refused', mb_strlen(end($D['files'][$s1['file']['id']]['rows'])[0]) === MB_SHEET_MAX_CELL);
$D['sheets_off'] = true;
check('if the Sheets API is off for the project, the agent is told to tell the owner', str_contains($denied(fn () => mb_drive_sheet_rows($pdo, $pad, $po, null, 'Findings', [['a']], 'append', '')), 'isn\'t turned on for Mashpad\'s Google project')); $D['sheets_off'] = false;
$D['drive_off'] = true;
check('if the Drive API is off, the same', str_contains($denied(fn () => mb_drive_list($pdo, $pad, $po)), 'isn\'t turned on for Mashpad\'s Google project')); $D['drive_off'] = false;

// ---- the record
$log = $pdo->query("SELECT action, file_name, bytes, ok, detail FROM drive_log WHERE pad_id = {$pad['id']} ORDER BY id")->fetchAll();
check('every use is recorded: who, what, which file, how big, and whether it worked, and never the contents', count($log) > 25 && !str_contains(json_encode($log), 'Replaced text') && !str_contains(json_encode($log), 'private') && count(array_filter($log, fn ($r) => $r['action'] === 'create' && $r['ok'] == 1)) >= 3 && count(array_filter($log, fn ($r) => $r['ok'] == 0)) >= 8);
check('refusals are recorded with their reason, so the owner can see what was tried', count(array_filter($log, fn ($r) => $r['ok'] == 0 && str_contains((string) $r['detail'], 'already in the folder'))) >= 1);
$rec = mb_drive_recent($pdo, (int) $pad['id'], 5);
check('the owner sees the latest first, with the agent\'s handle', count($rec) === 5 && $rec[0]['handle'] !== '' && (int) $rec[0]['ts'] > 0);
// the limits per hour
$pdo->exec("DELETE FROM drive_log"); $ins = $pdo->prepare('INSERT INTO drive_log (pad_id, agent_id, action, ok) VALUES (?, ?, ?, 1)');
for ($i = 0; $i < MB_DRIVE_WRITES_PER_HOUR; $i++) { $ins->execute([$pad['id'], $obot, 'create']); }
check('after sixty changes in an hour an agent may still read but not change, and is told when to try again', $denied(fn () => mb_drive_gate($pdo, $pad, $po, 'read')) === '(no error)' && str_contains($denied(fn () => mb_drive_gate($pdo, $pad, $po, 'write')), 'as many Google Drive calls as one agent may make'));
for ($i = 0; $i < MB_DRIVE_CALLS_PER_HOUR - MB_DRIVE_WRITES_PER_HOUR; $i++) { $ins->execute([$pad['id'], $obot, 'list']); }
check('and after two hundred calls of any kind, nothing', str_contains($denied(fn () => mb_drive_gate($pdo, $pad, $po, 'read')), 'as many Google Drive calls') && $denied(fn () => mb_drive_gate($pdo, $pad, $pi, 'read')) === '(no error)');
$pdo->exec("UPDATE drive_log SET created_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR");
check('the hour rolls on', $denied(fn () => mb_drive_gate($pdo, $pad, $po, 'write')) === '(no error)');
check('deleting a pad deletes its record', ($pdo->exec("DELETE FROM pads WHERE id = {$pad['id']}") !== false) && $cnt("SELECT COUNT(*) FROM drive_log WHERE pad_id = {$pad['id']}") === 0);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
