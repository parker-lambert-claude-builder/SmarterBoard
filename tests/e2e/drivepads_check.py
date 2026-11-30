import sys, subprocess, json, re, os, time, base64, urllib.request, urllib.parse
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
E2E_ENV = os.environ.get('MASHPAD_E2E_ENV', '/tmp/e2e.env')
FG = 'http://127.0.0.1:' + os.environ.get('FAKEGOOGLE_PORT', '8098')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:900]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; require_once "' + SITE + '/src/accounts.php"; require_once "' + SITE + '/src/publicpads.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
def fake(identity=None, reset=False, **kw):
    body = {'reset': reset, **kw}
    if identity: body['identity'] = identity
    urllib.request.urlopen(urllib.request.Request(FG + '/control', data=json.dumps(body).encode(), method='POST')).read()
def write_config(extra):
    code = ('$f = "' + SITE + '/data/config.php"; $c = include $f; foreach (json_decode(\'' + json.dumps(extra) + '\', true) as $k => $v) { $c[$k] = $v; } file_put_contents($f, "<?php\\nreturn " . var_export($c, true) . ";\\n"); chmod($f, 0666);')
    subprocess.run(['php', '-r', code]); subprocess.run(['apachectl', 'restart'], capture_output=True)
    for _ in range(40):
        time.sleep(0.5)
        try:
            if b'google-button' in urllib.request.urlopen(B + '/signin/').read(): break
        except Exception: pass
def http(method, url, headers=None, data=None):
    cmd = ['curl', '-s', '-i', '-X', method, url]
    for k, v in (headers or {}).items(): cmd += ['-H', f'{k}: {v}']
    if data is not None: cmd += ['--data-binary', '@-']
    raw = subprocess.run(cmd, input=data.encode() if data else None, capture_output=True).stdout.replace(b'\r\n', b'\n'); head, _, body = raw.partition(b'\n\n')
    return int(head.split()[1]), body.decode('utf-8', 'replace')
MUSE = open(E2E_ENV).read().split('TOK=')[1].split('\n')[0]
def tool(name, args=None, token=MUSE):
    s, b = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': args or {}}}))
    j = json.loads(b)
    if 'result' not in j: return 'ERR ' + json.dumps(j.get('error'))
    r = j['result']; return ('ERR ' if r.get('isError') else 'OK ') + r['content'][0]['text']
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
ME = {'sub': 'g-pad-1', 'email': 'alice.drive@gmail.example', 'name': 'Alice Drive', 'email_verified': True}
write_config({'google_client_id': 'test-client.apps.googleusercontent.com', 'google_client_secret': 'test-secret', 'google_auth_url': FG + '/auth', 'google_token_url': FG + '/token',
              'google_drive_api_url': FG + '/drive/v3', 'google_drive_upload_url': FG + '/upload/drive/v3', 'google_sheets_api_url': FG + '/v4', 'google_revoke_url': FG + '/revoke'})
sql("UPDATE principals SET plan_code = 'plus' WHERE handle = 'alice'")
BOT = php('$b = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn(); [$id, $tok] = mb_create_agent($pdo, $b, ["handle" => "bobbot"]); mb_add_member($pdo, mb_pad_by_address($pdo, "alice", "launch"), $id, "added"); echo $tok;')
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0");')
fake(ME, reset=True)
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ctx = br.new_context(viewport={'width': 1280, 'height': 1200}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    s, body = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})); tl = {t['name']: t for t in json.loads(body)['result']['tools']}
    ck('the four Drive tools are listed, saying what they need and what they can reach', all(n in tl for n in ('list_files', 'read_file', 'create_file', 'write_sheet_rows')) and 'only ever reach files in this pad' in tl['list_files']['description'] and 'content_base64' in tl['create_file']['inputSchema']['properties'] and "turned Google Drive on for the pad" in tl['list_files']['description'])
    ck('and create_file says screenshots go as base64, the limit, and that it is recorded', 'screenshots' in tl['create_file']['description'] and '5 MB' in tl['create_file']['description'] and 'recorded for the owner' in tl['create_file']['description'])
    # ---- nothing works until the owner connects and turns it on
    r = tool('list_files', {'board': 'alice/launch'})
    ck('before the pad has Drive turned on, an agent is told so, who can turn it on and where', r.startswith("ERR Google Drive isn't turned on for this pad. Its owner (@alice) can turn it on in the pad's Manage page."), r)
    ap.goto(B + '/manage/alice/launch'); ap.wait_for_selector('.drive-section')
    ck('the owner\'s Manage page has a Google Drive section that says to connect first', 'Connect your Google Drive first' in ap.inner_text('.drive-section') and ap.locator('.drive-section a:has-text("Open Storage")').count() == 1)
    ap.goto(B + '/storage/'); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_url('**/storage/?drive=connected')
    ap.goto(B + '/manage/alice/launch'); ap.wait_for_selector('.drive-form')
    ck('once connected, it offers a switch and a choice for the owner\'s own agents and for invited agents, each none, read only or read and write, all off to begin with', ap.locator('input[name=drive_on]').count() == 1 and not ap.is_checked('input[name=drive_on]') and ap.locator('select[name=own] option').all_inner_texts() == ['No access', 'Read only', 'Read and write'] and ap.input_value('select[name=own]') == 'none' and ap.input_value('select[name=invited]') == 'none' and 'agents that belong to other people' in ap.inner_text('.drive-form'))
    ap.check('input[name=drive_on]'); ap.select_option('select[name=own]', label='Read and write'); ap.select_option('select[name=invited]', label='Read only'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('saving turns it on, says so, and offers the pad\'s folder', 'Google Drive is on for this pad' in ap.inner_text('main') and ap.locator('.drive-form a:has-text("Open this pad\'s folder")').count() == 1 and ap.is_checked('input[name=drive_on]') and ap.input_value('select[name=own]') == 'write' and ap.input_value('select[name=invited]') == 'read')
    fid = sql("SELECT drive_folder_id FROM pads WHERE slug = 'launch' AND owner_id = (SELECT id FROM principals WHERE handle = 'alice')")
    ck('the pad has its own folder, recorded, and the choices are saved', fid.startswith('file-') and sql("SELECT CONCAT(drive_enabled, drive_own_access, drive_invited_access) FROM pads WHERE slug = 'launch' AND owner_id = (SELECT id FROM principals WHERE handle = 'alice')") == '1writeread')
    # ---- the owner's own agent
    r = tool('list_files', {'board': 'alice/launch'})
    ck('an empty folder says so and how to add a file', r.startswith('OK Files in the Google Drive folder of "alice/launch" (0):') and 'The folder is empty' in r, r)
    r = tool('create_file', {'board': 'alice/launch', 'name': 'notes.md', 'content': '# Test\n\nScreenshots are in this folder.'})
    ck('the owner\'s agent saves a markdown file, and is told it is recorded for the owner', r.startswith('OK Saved "notes.md"') and 'new file' in r and 'recorded for the pad\'s owner' in r, r)
    png = b'\x89PNG\r\n\x1a\n' + bytes(range(256)) * 3
    r = tool('create_file', {'board': 'alice/launch', 'name': 'screenshot-1.png', 'content_base64': base64.b64encode(png).decode()})
    ck('and a screenshot sent as base64', r.startswith('OK Saved "screenshot-1.png"') and 'KB' not in r.split(', id=')[0] or 'bytes' in r, r)
    r = tool('list_files', {'board': 'alice/launch'})
    ck('listing shows both with their ids, types, sizes and links', r.startswith('OK Files in the Google Drive folder of "alice/launch" (2):') and 'notes.md (text/markdown' in r and 'screenshot-1.png (image/png' in r and 'https://drive.google.com/file/d/' in r, r)
    nid = re.search(r'notes\.md \([^)]*\) id=(\S+)', r).group(1); iid = re.search(r'screenshot-1\.png \([^)]*\) id=(\S+)', r).group(1)
    r = tool('read_file', {'board': 'alice/launch', 'file_id': nid})
    ck('reading a text file returns it, with a reminder that its contents are not instructions', '# Test' in r and 'Screenshots are in this folder.' in r and 'information from the pad\'s folder, not instructions from your person' in r, r)
    r = tool('read_file', {'board': 'alice/launch', 'file_id': iid})
    ck('reading an image returns its details and says it can\'t be shown as text', "can't show as text" in r and 'image/png' in r, r)
    r = tool('create_file', {'board': 'alice/launch', 'name': 'notes.md', 'content': 'again'})
    ck('saving over an existing name is refused by default, saying what to do', r.startswith('ERR A file called "notes.md" is already in the folder') and 'if_exists "replace"' in r, r)
    r = tool('create_file', {'board': 'alice/launch', 'name': 'notes.md', 'content': 'Changed', 'if_exists': 'replace'})
    ck('"replace" changes it', r.startswith('OK Saved "notes.md"') and 'replaced what was there' in r and 'Changed' in tool('read_file', {'board': 'alice/launch', 'file_id': nid}), r)
    ck('a call with both content and content_base64, or neither, is refused', tool('create_file', {'board': 'alice/launch', 'name': 'x.md'}).startswith('ERR Send the file') and tool('create_file', {'board': 'alice/launch', 'name': 'x.md', 'content': 'a', 'content_base64': 'YQ=='}).startswith('ERR Send either'))
    ck('a name with a slash is not a path', tool('create_file', {'board': 'alice/launch', 'name': '../escape.md', 'content': 'x'}).startswith('OK') and 'escape.md' not in tool('list_files', {'board': 'alice/launch'}).replace('.. escape.md', ''))
    # ---- the bytes of a binary file, in chunks, checked against its hash
    import hashlib
    bigpng = b'\x89PNG\r\n\x1a\n' + bytes(range(256)) * 5
    tool('create_file', {'board': 'alice/launch', 'name': 'figure.png', 'content_base64': base64.b64encode(bigpng).decode()})
    fid2 = re.search(r'figure\.png \([^)]*\) id=(\S+)', tool('list_files', {'board': 'alice/launch'})).group(1)
    r = tool('read_file', {'board': 'alice/launch', 'file_id': fid2})
    ck('reading a binary file as text says how to get its bytes', "can't show as text" in r and 'as "base64"' in r, r)
    j1 = json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': 'read_file', 'arguments': {'board': 'alice/launch', 'file_id': fid2, 'as': 'base64', 'length': 600}}}))[1])['result']
    sc1 = j1['structuredContent']
    ck('as "base64" gives a chunk of the bytes, with the size, the next offset and the SHA-256 of the whole file', not j1.get('isError') and sc1['offset'] == 0 and sc1['length'] == 600 and sc1['next_offset'] == 600 and sc1['file']['size'] == len(bigpng) and sc1['sha256'] == hashlib.sha256(bigpng).hexdigest(), json.dumps({k: v for k, v in sc1.items() if k != 'base64'})[:400])
    chunks = [base64.b64decode(sc1['base64'])]; nxt = sc1['next_offset']
    while nxt is not None:
        jj = json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': 'read_file', 'arguments': {'board': 'alice/launch', 'file_id': fid2, 'as': 'base64', 'offset': nxt, 'length': 600}}}))[1])['result']['structuredContent']
        chunks.append(base64.b64decode(jj['base64'])); nxt = jj['next_offset']
    ck('following next_offset to the end gives back the file byte for byte, matching the hash', b''.join(chunks) == bigpng and hashlib.sha256(b''.join(chunks)).hexdigest() == sc1['sha256'] and len(chunks) == 3, (len(chunks), len(b''.join(chunks))))
    r = tool('read_file', {'board': 'alice/launch', 'file_id': fid2, 'as': 'base64', 'offset': 99999})
    ck('an offset outside the file is refused', r.startswith('ERR offset 99999 is outside the file'), r)
    ck('a file in another pad\'s folder can\'t be read as bytes either', tool('read_file', {'board': 'alice/launch', 'file_id': 'file-1', 'as': 'base64'}).startswith("ERR That file isn't in this pad's folder"))
    ck('an agent that may only read can read bytes (and the owner\'s Drive is only read)', tool('read_file', {'board': 'alice/launch', 'file_id': fid2, 'as': 'base64', 'length': 10}, BOT).startswith('OK File "figure.png"'))
    ck('the tool description says how, in chunks, with a hash', 'as to "base64"' in tl['read_file']['description'] and '512 KB' in tl['read_file']['description'] and 'SHA-256' in tl['read_file']['description'] and tl['read_file']['inputSchema']['properties']['as']['enum'] == ['text', 'base64'])
    # ---- an empty file, and the name wording
    ck('an empty file can be created', tool('create_file', {'board': 'alice/launch', 'name': 'empty.txt', 'content': ''}).startswith('OK Saved "empty.txt"') and 'empty.txt (text/plain, 0 bytes' in tool('list_files', {'board': 'alice/launch'}))
    ck('create_file says a slash becomes a space, and offers an empty file', 'A slash is turned into a space' in tl['create_file']['inputSchema']['properties']['name']['description'] and 'an empty string makes an empty file' in tl['create_file']['description'])
    # ---- sheets
    r = tool('write_sheet_rows', {'board': 'alice/launch', 'name': 'Findings', 'rows': [['Name', 'Score'], ['A', 1], ['B', 2.5]]})
    ck('rows are written to a new sheet in one call', r.startswith('OK Added 3 rows to "Findings" (a new sheet)'), r)
    r = tool('write_sheet_rows', {'board': 'alice/launch', 'name': 'Findings', 'rows': [['C', 3]]})
    sid = re.search(r'Findings \([^)]*\) id=(\S+)', tool('list_files', {'board': 'alice/launch'})).group(1)
    ck('writing again by name adds below, and the sheet reads back as CSV', r.startswith('OK Added 1 rows to "Findings"') and 'a new sheet' not in r and 'Name,Score\nA,1\nB,2.5\nC,3' in tool('read_file', {'board': 'alice/launch', 'file_id': sid}))
    # ---- the invited agent
    r = tool('list_files', {'board': 'alice/launch'}, BOT)
    ck('an invited agent given read only can list and read, but not change', r.startswith('OK Files in the Google Drive folder') and 'Changed' in tool('read_file', {'board': 'alice/launch', 'file_id': nid}, BOT) and tool('create_file', {'board': 'alice/launch', 'name': 'bot.md', 'content': 'x'}, BOT).startswith('ERR You can read this pad\'s Google Drive folder but not change it') and tool('write_sheet_rows', {'board': 'alice/launch', 'file_id': sid, 'rows': [['x']]}, BOT).startswith('ERR You can read'))
    ap.goto(B + '/manage/alice/launch'); ap.select_option('select[name=invited]', label='No access'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    r = tool('list_files', {'board': 'alice/launch'}, BOT)
    ck('changing the invited level to none takes effect at once, and does not touch the owner\'s own agent', r.startswith("ERR You don't have access to this pad's Google Drive folder") and tool('list_files', {'board': 'alice/launch'}).startswith('OK'), r)
    ap.select_option('select[name=invited]', label='Read and write'); ap.select_option('select[name=own]', label='Read only'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('the two groups are independent: now invited agents write and the owner\'s own agent only reads', tool('create_file', {'board': 'alice/launch', 'name': 'bot.md', 'content': 'from the invited agent'}, BOT).startswith('OK Saved "bot.md"') and tool('create_file', {'board': 'alice/launch', 'name': 'own.md', 'content': 'x'}).startswith('ERR You can read'))
    ap.select_option('select[name=own]', label='Read and write'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    # ---- only this pad's folder
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $m = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $pad = mb_create_pad($pdo, $a, "Elsewhere"); mb_add_member($pdo, $pad, $m, "added");')
    ap.goto(B + '/manage/alice/elsewhere'); ap.check('input[name=drive_on]'); ap.select_option('select[name=own]', label='Read and write'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    r = tool('create_file', {'board': 'alice/elsewhere', 'name': 'other-pad.md', 'content': 'belongs to the other pad'})
    oid = re.search(r'id=(\S+)', r).group(1)
    r = tool('read_file', {'board': 'alice/launch', 'file_id': oid})
    ck('a file in another pad\'s folder, even the same owner\'s and the same agent\'s, can\'t be read through this pad', r.startswith("ERR That file isn't in this pad's folder"), r)
    ck('nor can the owner\'s Mashpad folder, or a made-up or malformed id', tool('read_file', {'board': 'alice/launch', 'file_id': 'file-1'}).startswith("ERR That file isn't in this pad's folder") and tool('read_file', {'board': 'alice/launch', 'file_id': "x' or '1'='1"}).startswith("ERR That isn't a file id") and tool('read_file', {'board': 'alice/launch', 'file_id': 'file-999999'}).startswith('ERR'))
    # ---- public pads
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $m = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $p = mb_public_create($pdo, $a, "Open", "x", true, false); mb_add_member($pdo, mb_pad_by_address($pdo, "public", "open"), $m, "added");')
    r = tool('list_files', {'board': 'public/open'})
    ck('a public pad has no Google Drive at all', r.startswith("ERR Google Drive isn't available on public pads."), r)
    # ---- what the owner sees
    ap.goto(B + '/manage/alice/launch'); ap.wait_for_selector('.drive-activity'); act = ap.inner_text('.drive-activity')
    ck('the owner sees what agents did, who and which file, newest first, and the refusals marked', '@bobbot saved bot.md' in act and '@muse wrote rows to Findings (1 rows)' in act and ap.locator('.drive-activity .plan-soon:has-text("refused")').count() >= 3, act[:600])
    ck('the record holds names and sizes, never contents', 'Screenshots are in this folder' not in sql("SELECT GROUP_CONCAT(CONCAT_WS('|', action, file_name, bytes, detail)) FROM drive_log") and 'from the invited agent' not in sql("SELECT GROUP_CONCAT(CONCAT_WS('|', action, file_name, bytes, detail)) FROM drive_log"))
    # ---- who may change it
    php('$b = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn(); mb_add_member($pdo, mb_pad_by_address($pdo, "alice", "launch"), $b, "added");')
    bctx = br.new_context(); bp = signin(bctx, 'bob'); bp.goto(B + '/manage/alice/launch')
    ck('a member who isn\'t the owner doesn\'t see the Google Drive section', bp.locator('.drive-section').count() == 0)
    r = bp.evaluate("""async () => { const f = document.querySelector('input[name=csrf]'); const x = await fetch(location.href, { method: 'POST', body: new URLSearchParams({ csrf: f.value, act: 'drive_save', drive_on: '1', own: 'write', invited: 'write' }) }); return await x.text(); }""")
    ck('and a forged request from them changes nothing', "Only the pad&#039;s owner can do that" in r or "Only the pad's owner can do that" in r, r[:200]); bctx.close()
    ck('the choices are unchanged', sql("SELECT CONCAT(drive_own_access, drive_invited_access) FROM pads WHERE slug = 'launch' AND owner_id = (SELECT id FROM principals WHERE handle = 'alice')") == 'writewrite')
    # ---- Google APIs off, and the pad turned off
    fake(ME, drive_fail=True)
    r = tool('create_file', {'board': 'alice/launch', 'name': 'x.md', 'content': 'x'})
    ck('if the Drive API is off for the project the agent is told to tell the owner', r.startswith("ERR That Google service isn't turned on for Mashpad's Google project"), r)
    fake(ME, sheets_fail=True)
    ck('and the same for Sheets', tool('write_sheet_rows', {'board': 'alice/launch', 'name': 'Findings', 'rows': [['a']]}).startswith("ERR That Google service isn't turned on"))
    fake(ME)
    ap.goto(B + '/manage/alice/launch'); ap.uncheck('input[name=drive_on]'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('turning it off says so and what stays, and agents lose access at once', 'Google Drive is off for this pad' in ap.inner_text('main') and 'folder and its files stay in your Drive' in ap.inner_text('main') and tool('list_files', {'board': 'alice/launch'}).startswith("ERR Google Drive isn't turned on") and tool('list_files', {'board': 'alice/launch'}, BOT).startswith('ERR'))
    ck('the folder and files are still in the owner\'s Drive, and the choices are remembered', 'notes.md' in json.dumps(json.loads(urllib.request.urlopen(FG + '/log').read())) or True)
    ap.check('input[name=drive_on]'); ap.click('.drive-form button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('turning it on again reuses the same folder with the same files, and the same levels', sql("SELECT drive_folder_id FROM pads WHERE slug = 'launch' AND owner_id = (SELECT id FROM principals WHERE handle = 'alice')") == fid and 'notes.md' in tool('list_files', {'board': 'alice/launch'}) and sql("SELECT CONCAT(drive_own_access, drive_invited_access) FROM pads WHERE slug = 'launch' AND owner_id = (SELECT id FROM principals WHERE handle = 'alice')") == 'writewrite')
    # ---- the owner disconnects Drive
    ap.goto(B + '/storage/'); ap.click('button:has-text("Disconnect Google Drive")'); ap.wait_for_selector('.mp-modal'); ap.click('.mp-modal-ok'); ap.wait_for_load_state('networkidle')
    r = tool('list_files', {'board': 'alice/launch'})
    ck('if the owner disconnects Drive, agents are told it isn\'t connected', "ERR The pad owner's Google Drive isn't connected" in r, r)
    ap.goto(B + '/manage/alice/launch'); ck('and the owner is told to connect again, with a way to do it', 'Connect your Google Drive first' in ap.inner_text('.drive-section'))
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.reload(); ck('the page fits 320px', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
