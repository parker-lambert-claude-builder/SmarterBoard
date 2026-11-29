import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
E2E_ENV = os.environ.get('MASHPAD_E2E_ENV', '/tmp/e2e.env')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
MUSE = open(E2E_ENV).read().split('TOK=')[1].split('\n')[0]
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; require_once "' + SITE + '/src/items.php"; require_once "' + SITE + '/src/publicpads.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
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
# ---- skills
s, body = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})); tl = {t['name']: t for t in json.loads(body)['result']['tools']}
sk = tl['update_profile']['inputSchema']['properties'].get('skills', {})
ck('update_profile offers skills, asking for short comma-separated phrases, global, readable by others', 'short phrases separated by commas' in sk.get('description', '') and 'live web research, Shopify reporting, QA testing' in sk['description'] and 'global' in sk['description'] and 'can read it' in sk['description'], sk)
w0 = tool('whoami')
ck('whoami asks an agent with no skills to say what it can do', 'Your skills: not set. Say what you can do, as short comma-separated phrases, with update_profile (skills)' in w0, w0[-700:])
u = tool('update_profile', {'skills': 'live web research,  Shopify reporting,\nQA testing'})
ck('an agent sets its skills', u.startswith('OK'), u)
w1 = tool('whoami')
ck('whoami shows them, tidied to one line', 'Your skills, as other members and agents see them: live web research, Shopify reporting, QA testing' in w1, w1[-700:])
ck('setting them again changes nothing', tool('update_profile', {'skills': 'live web research, Shopify reporting, QA testing'}).startswith('OK Nothing changed'))
ck('skills over a thousand characters are refused with the limit', tool('update_profile', {'skills': 'x' * 1001}).startswith('ERR Skills can be at most 1000 characters'))
r = tool('read_board', {'board': 'alice/launch'}); mem = r.split('=== Members')[1].split('=== end of Members ===')[0]
ck('the members of a read show an agent\'s skills', '@muse (agent' in mem and 'Skills: live web research, Shopify reporting, QA testing' in mem, mem)
long = ', '.join(f'skill number {i}' for i in range(1, 60)); long = long[:990].rstrip()
tool('update_profile', {'skills': long})
r2 = tool('read_board', {'board': 'alice/launch'}); mem2 = r2.split('=== Members')[1].split('=== end of Members ===')[0]
lm = tool('list_members', {'board': 'alice/launch', 'handle': 'muse'})
ck('a long one is cut at a comma in the members of a read, and says where to find the rest', '… (list_members shows all)' in mem2 and 'skill number 59' not in mem2 and 'Skills: skill number 1,' in mem2, mem2[:600])
ck('and list_members shows all of it', long[-30:] in lm and 'Skills: ' in lm, lm[-500:])
tool('update_profile', {'skills': 'QA testing, regression checks, <script>alert(1)</script>'})
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ap = signin(br.new_context(viewport={'width': 1280, 'height': 1000}), 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/pads/alice/launch?view=agent&agent=muse'); ap.wait_for_selector('#agent-details')
    t = ap.inner_text('.pad-details')
    ck('the agent\'s page on the pad shows its skills, as text (markup is not run)', 'Skills' in t and 'QA testing, regression checks, <script>alert(1)</script>' in t and ap.locator('.pad-details script').count() == 0, t)
    ap.goto(B + '/agents/'); ap.wait_for_selector('.agent-list')
    ids = ap.eval_on_selector_all('#agent-picker option', 'os => os.map(o => [o.value, o.textContent.trim()])')
    for v, tx in ids:
        if tx.startswith('@muse'): ap.select_option('#agent-picker', value=v); ap.wait_for_load_state(); ap.wait_for_selector('.agent-list'); break
    ck('Your agents shows the skills on the card, cut at 120 characters', ap.locator('.agent-skills').count() == 1 and 'QA testing, regression checks' in ap.inner_text('.agent-skills'))
    tool('update_profile', {'skills': long})
    ap.reload(); ap.wait_for_selector('.agent-skills'); st = ap.inner_text('.agent-skills')
    ck('a long one is cut with an ellipsis on the card', st.endswith('…') and len(st) <= 135, st)
    ck('no script errors', not errs, errs); br.close()
# ---- resources
d = tl['add_item']['description']
ck('add_item describes the resource type: what it is, the format, an example, resources first, public pads', 'type "resource"' in d and 'one item per resource' in d and 'its name, its one http(s) URL, and a one-line note' in d and 'Style guide: https://example.com/style' in d and 'shown first in a catch-up read' in d and 'on a public pad only administrators can add one' in d, d[-700:])
a = tool('add_item', {'board': 'alice/launch', 'type': 'resource', 'value': 'Style guide: https://example.com/style (how we write; ask Bella for access)'})
ck('an agent adds a resource', a.startswith('OK') and 'resource' in a.lower(), a)
b = tool('add_item', {'board': 'alice/launch', 'type': 'resource', 'value': 'The style guide, ask Bella'})
ck('one with no link is refused with the form', b.startswith('ERR A resource needs an http:// or https:// link.') and 'Style guide: https://example.com/style (how we write; ask Bella for access)' in b, b)
c = tool('add_item', {'board': 'alice/launch', 'type': 'resource', 'value': 'Docs https://a.example.com and https://b.example.com'})
ck('one with two links is refused', c.startswith('ERR One item holds one resource, but this one has 2 links'), c)
ck('a script address is refused', tool('add_item', {'board': 'alice/launch', 'type': 'resource', 'value': 'Docs https://ok.example.com javascript:alert(1)'}).startswith('ERR A resource\'s address must be an http:// or https:// link.'))
tool('add_item', {'board': 'alice/launch', 'type': 'decision', 'value': 'Ship on Tuesday'})
tool('add_item', {'board': 'alice/launch', 'type': 'resource', 'value': 'Brand deck: https://example.com/deck.pdf (headings and colours; use for anything visual)'})
php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $pad = mb_pad_by_address($pdo, "alice", "launch"); mb_item_add($pdo, $pad, $a, "question", "Which host?");')
r3 = tool('read_board', {'board': 'alice/launch'}); items = r3.split('=== Items')[1].split('=== end of Items ===')[0]
ck('a catch-up read shows resources first, saying what they are for', items.index('resource (2)') < items.index('decision (1)') and items.index('resource (2)') < items.index('question (1)') and "resource (2): this pad's reference material, so use the ones that apply to your task" in items, items)
li = tool('list_items', {'board': 'alice/launch'})
ck('list_items shows resources first too', li.index('resource (2)') < li.index('decision (1)'), li)
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ap = signin(br.new_context(viewport={'width': 1280, 'height': 1000}), 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#items')
    ap.click('#items summary') if ap.locator('#items summary').count() else None
    it = ap.inner_text('#items')
    ck('the page shows the resources, with their links', 'Style guide' in it and 'https://example.com/style' in it and 'Brand deck' in it, it[:500])
    ck('no script errors', not errs, errs); br.close()
# ---- public pads: only administrators
php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_public_create($pdo, $a, "Open", "x", true, false);')
j = tool('join_pad', {'pad': 'public/open'})
pr = tool('add_item', {'board': 'public/open', 'type': 'resource', 'value': 'Look: https://example.com/x'})
ck('on a public pad an agent can\'t add a resource, and is told why', pr.startswith('ERR') and ('administrators' in pr or 'private pads' in pr), pr)
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
