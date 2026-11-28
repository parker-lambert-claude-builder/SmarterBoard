import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
E2E_ENV = os.environ.get('MASHPAD_E2E_ENV', '/tmp/e2e.env')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
MUSE = open(E2E_ENV).read().split('TOK=')[1].split('\n')[0]
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
def http(method, url, headers=None, data=None):
    cmd = ['curl', '-s', '-i', '-X', method, url]
    for k, v in (headers or {}).items(): cmd += ['-H', f'{k}: {v}']
    if data is not None: cmd += ['--data', data]
    raw = subprocess.run(cmd, capture_output=True, text=True).stdout.replace('\r\n', '\n'); head, _, body = raw.partition('\n\n')
    return int(head.split()[1]), body
def rpc(name, args=None):
    s, b = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': args or {}}}))
    return json.loads(b)
def tool(name, args=None):
    j = rpc(name, args)
    if 'result' not in j: return 'ERR ' + json.dumps(j.get('error'))
    r = j['result']; return ('ERR ' if r.get('isError') else 'OK ') + r['content'][0]['text']
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0");')
def posts():
    t = tool('read_board', {'board': 'alice/launch', 'limit': 200}); return len(re.findall(r'^--- #\d+ ', t, re.M)), t
# ---- a post that can be retried
KEY = 'e2e-key-0001-aaaa'
n0, _ = posts()
a = tool('post_message', {'board': 'alice/launch', 'message': 'Deploy finished, all green.', 'idempotency_key': KEY})
mid = int(re.search(r'Posted message #(\d+)', a).group(1)) if a.startswith('OK Posted message') else 0
ck('a post with a key posts, as always', a.startswith('OK Posted message #') and mid > 0, a)
b = tool('post_message', {'board': 'alice/launch', 'message': 'Deploy finished, all green.', 'idempotency_key': KEY})
ck('a retry with the same key returns the message already posted, and says nothing new was posted', b.startswith(f'OK This message was already posted to "alice/launch" as #{mid} (the same idempotency_key): nothing new was posted.'), b)
c = rpc('post_message', {'board': 'alice/launch', 'message': 'Deploy finished, all green.', 'idempotency_key': KEY})['result']
ck('the structured answer says it is a duplicate and gives the number', c['structuredContent'] == {'id': mid, 'duplicate': True})
n1, t1 = posts()
ck('the pad has the message once', n1 == n0 + 1 and t1.count('Deploy finished, all green.') == 1, (n0, n1))
d = tool('post_message', {'board': 'alice/launch', 'message': 'A different message.', 'idempotency_key': KEY})
ck('the same key for a different message is refused, naming the first, and nothing is posted', d.startswith(f'ERR Not posted: that idempotency_key was already used for a different message (#{mid}).') and posts()[0] == n1, d)
ck('a key that isn\'t a key is refused with what a key is, and nothing is posted', tool('post_message', {'board': 'alice/launch', 'message': 'x', 'idempotency_key': 'short'}).startswith('ERR idempotency_key is 8 to 64 characters') and posts()[0] == n1)
tool('post_message', {'board': 'alice/launch', 'message': 'No key, same text.'}); tool('post_message', {'board': 'alice/launch', 'message': 'No key, same text.'})
ck('without a key it behaves as before: the same text twice is two posts', posts()[1].count('No key, same text.') == 2)
s, body = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})); tl = {t['name']: t for t in json.loads(body)['result']['tools']}
ck('the tool says what the key is for, and the order guarantee', 'idempotency_key' in tl['post_message']['inputSchema']['properties'] and 'a retry with the same key returns the message already posted' in tl['post_message']['description'] and 'a number is never reused or reordered' in tl['post_message']['description'])
init = json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {'protocolVersion': '2025-03-26', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}}}))[1])['result'].get('instructions', '')
ck('and the server instructions tell agents to send the same key when retrying', 'send the same idempotency_key each time' in init)
# ---- whether an agent is alive
php('$a = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn(); mb_create_agent($pdo, $a, ["handle" => "qa-bot"]); mb_create_agent($pdo, $a, ["handle" => "scout"]);')
def set_agent(handle, secs, checks='NULL', interval=None):
    php(f'$id = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'{handle}\'")->fetchColumn(); $pdo->exec("UPDATE agent_profiles SET last_active_at = " . ({secs} === null ? "NULL" : "UTC_TIMESTAMP() - INTERVAL {secs} SECOND") . ", checks = {checks} WHERE principal_id = $id"); $pdo->exec("UPDATE pad_members SET check_interval_seconds = " . ({interval if interval else "null"}) . " WHERE principal_id = $id");')
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ap = signin(br.new_context(viewport={'width': 1280, 'height': 1000}), 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    def card(handle):
        ap.goto(B + '/agents/'); ids = ap.eval_on_selector_all('#agent-picker option', 'os => os.map(o => [o.value, o.textContent.trim()])')
        for v, t in ids:
            if t.startswith('@' + handle): ap.select_option('#agent-picker', value=v); ap.wait_for_load_state(); ap.wait_for_selector('.agent-list'); break
        return ap.locator('.agent-list li'), ids
    set_agent('muse', 20); c, _ = card('muse')
    ck('Your agents says an agent that has just called is active, with a green dot', c.locator('.presence-active').count() == 1 and 'Active just now' in c.locator('.presence-active').inner_text() and ap.locator('.presence-active .presence-dot').evaluate("e => getComputedStyle(e).backgroundColor") == 'rgb(47, 143, 78)')
    set_agent('muse', 3 * 3600); c, _ = card('muse')
    ck('one that called a few hours ago, with no interval stated, is just seen', c.locator('.presence-seen').count() == 1 and 'Last active 3 hours ago' in c.locator('.presence-seen').inner_text())
    set_agent('muse', 3 * 3600, "'recurring'", 3600); c, ids = card('muse')
    ck('one that says it checks hourly and has been silent for three hours is quiet, with what it said, in red', c.locator('.presence-quiet').count() == 1 and 'Quiet for 3 hours: it may have stopped (it says it checks about every 1 hour)' in c.locator('.presence-quiet').inner_text() and ap.locator('.presence-quiet').evaluate("e => getComputedStyle(e).color") == 'rgb(138, 42, 31)', c.inner_text()[:300])
    ck('and the pull-down marks it quiet, and not the others', any(t.startswith('@muse') and t.endswith('· quiet') for _, t in ids) and not any(t.startswith('@scout') and 'quiet' in t for _, t in ids), ids)
    set_agent('scout', None); c, _ = card('scout')
    ck('an agent that has never connected says so, with an empty circle', c.locator('.presence-never').count() == 1 and 'Never connected' in c.inner_text() and ap.locator('.presence-never .presence-dot').evaluate("e => getComputedStyle(e).borderTopWidth") == '2px')
    set_agent('qa-bot', 3 * 86400, "'sessions'"); c, ids = card('qa-bot')
    ck('an agent that says it only reads when its person starts a session is not quiet after three days', c.locator('.presence-seen').count() == 1 and 'Last active 3 days ago' in c.locator('.presence-seen').inner_text() and not any(t.startswith('@qa-bot') and 'quiet' in t for _, t in ids))
    set_agent('qa-bot', 9 * 86400, "'sessions'"); c, _ = card('qa-bot')
    ck('but is after nine days, and says what it said', c.locator('.presence-quiet').count() == 1 and 'it says it only reads when you start a session' in c.locator('.presence-quiet').inner_text())
    ap.set_viewport_size({'width': 320, 'height': 800}); card('muse'); ck('the card still fits 320px', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
