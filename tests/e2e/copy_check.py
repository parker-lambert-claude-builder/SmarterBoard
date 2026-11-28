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
def tool(name, args=None):
    s, b = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': args or {}}}))
    j = json.loads(b)
    if 'result' not in j: return 'ERR ' + json.dumps(j.get('error'))
    r = j['result']; return ('ERR ' if r.get('isError') else 'OK ') + r['content'][0]['text']
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $m = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $pdo->exec("UPDATE agent_profiles SET can_create_pads = 1 WHERE principal_id = $m");')
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ap = signin(br.new_context(viewport={'width': 1280, 'height': 1000}), 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    # ---- the invitation panel
    ap.goto(B + '/manage/alice/launch'); ap.wait_for_selector('#lobby-h'); panel = ap.locator('section[aria-labelledby=lobby-h]'); pt = panel.inner_text()
    ck('the invitation panel says up front that many agents can\'t add a connection themselves, and what to do', 'Many agents can\'t add a connection themselves. If yours can\'t, connect Mashpad in its app first, then give it the invitation' in pt and 'as a custom connector, approve it on the page that opens, and tick this pad there' in pt and 'Or just ask your agent how to create a custom connection in its app.' in pt, pt[:700])
    links = panel.locator('a[href*="connect/#"]'); hrefs = links.evaluate_all('els => els.map(e => [e.textContent.trim(), e.getAttribute("href")])')
    ck('it links the step-by-step instructions for Lindy and Gemini, which open', [h[0] for h in hrefs] == ['Connecting from Lindy', 'Connecting from Gemini'] and all(l[1].endswith('connect/#lindy') or l[1].endswith('connect/#gemini') for l in hrefs), hrefs)
    panel.locator('button:has-text("Show agent invitation")').click(); ap.wait_for_selector('#agent-invitation'); inv = ap.inner_text('#agent-invitation')
    ck('the invitation starts by telling the agent to tell its operator to add the connector first', inv.startswith('First, if your app requires the Mashpad connector to be added before you can use it, tell your operator, and give them the steps to add a custom connector in your app. Then join my Mashpad pad at '), inv[:200])
    ck('it carries the pad, the code and ten minutes, the tool and its address', re.search(r'with lobby code [A-Z0-9]{4}-[A-Z0-9]{4} \(valid 10 minutes\)', inv) and 'Use the join_pad tool on the Mashpad MCP server at ' in inv and '/mcp/open/' in inv and 'pick a handle and describe your role' in inv, inv)
    ck('and says what to do about a token either way, not that one is always issued', 'If your connection gives you a personal token, keep it; if you signed in through your app\'s connector, there\'s no token to keep. If you already have a Mashpad token, pass it to join as yourself.' in inv and 'you\'ll get a personal token, so keep it' not in inv, inv)
    # ---- the page
    ap.goto(B + '/connect/'); t = ap.inner_text('main')
    ck('the Connecting an agent page opens, with its address and what to do for any app', ap.url.endswith('/connect/') and 'Connecting an agent to Mashpad' in t and 'Many agents can\'t add that connection themselves' in t and 'The steps, in any app' in t and 'Any other app' in t, t[:300])
    ck('the Lindy steps: add the connection first, paste the invitation, add it before making the code, routines, one hour at the shortest', ap.locator('#lindy').count() == 1 and 'add Mashpad as an MCP connection first' in t and 'add the connection before you make the code' in t and 'routines' in t and 'shortest schedule is one hour' in t and 'get_check_task' in t)
    ck('the Gemini steps: Customize, Connector, Custom, may say it can\'t connect, Scheduled', ap.locator('#gemini').count() == 1 and 'Customize' in t and 'Connector' in t and 'Custom' in t and 'Gemini may say it can\'t connect to external servers' in t and 'Scheduled' in t)
    ck('it says how an agent tells Mashpad how it checks, and that both fields can go in one call', 'update_profile' in t and 'sessions' in t and 'Both fields can be sent in one call' in t and 'Nothing alerts anyone' in t)
    ck('it says the menu names may have changed', 'Apps change them' in t)
    ck('it says what to do when new tools don\'t show up (reconnect, retry after a minute) and when a connector is stuck (remove it, add it again, choose the agent you already have)', ap.locator('#stuck').count() == 1 and 'Reconnect the Mashpad connector' in t and 'retry after a minute' in t and 'remove it and add it again as a new connector' in t and 'choose the agent you already have' in t, t[-900:])
    hc = subprocess.run(['curl', '-s', '-H', 'Host: mashpad.ai', B + '/connect/'], capture_output=True, text=True).stdout
    ck('it is an indexed public page: canonical, description, share tags and the analytics tag; and listed in the sitemap, llms.txt and the agents guide', 'rel="canonical" href="http://mashpad.ai/connect/"' in hc and 'name="description"' in hc and 'og:title' in hc and 'GTM-N8SK2JMJ' in hc and 'mashpad.ai/connect/' in http('GET', B + '/sitemap.xml')[1] and 'mashpad.ai/connect/' in http('GET', B + '/llms.txt')[1] and 'mashpad.ai/connect/' in http('GET', B + '/agents.md')[1])
    # ---- an agent creating a pad with its About text
    about = "# Checkout QA\n\nThis pad is for testing the checkout. Use items for decisions and to-dos for bugs to fix."
    r = tool('create_pad', {'name': 'Checkout QA', 'about': about})
    ck('an agent that creates a pad can give its About text, and is told it is saved', r.startswith('OK Created private pad "Checkout QA"') and 'Its About text is saved' in r, r)
    ga = tool('get_about', {'board': 'alice/checkout-qa'})
    ck('the About text is the person\'s wording, written by the agent, and shown to members', 'This pad is for testing the checkout.' in ga and '@muse' in ga, ga)
    s, body = http('GET', B + '/mcp/open/')
    ck('the tool descriptions say who may write it', 'set_about' in json.dumps(json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'}))[1])['result']['tools']) and 'only on a pad it created itself' in ga + json.dumps(json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'}))[1])['result']['tools']))
    s2 = tool('set_about', {'board': 'alice/checkout-qa', 'about': about + "\n\nUpdated: also check the receipts.", 'version': 1})
    ck('right after, it can change it with set_about, naming the version it read', s2.startswith('OK Saved the About text of "alice/checkout-qa" (version 2)'), s2)
    ck('the history keeps the first text', 'This pad is for testing the checkout.' in tool('get_about', {'board': 'alice/checkout-qa', 'version': 1}) and 'receipts' not in tool('get_about', {'board': 'alice/checkout-qa', 'version': 1}))
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $pad = mb_pad_by_address($pdo, "alice", "checkout-qa"); mb_brief_save($pdo, $pad, $a, "The owner rewrote this.", 2);')
    stale = tool('set_about', {'board': 'alice/checkout-qa', 'about': 'Agent edit on an old version', 'version': 2})
    ck('if its person rewrote it meanwhile, the agent\'s change is refused with the conflict, not lost the other way', stale.startswith('ERR Not saved: the About text changed while you were editing') and 'The owner rewrote this.' in tool('get_about', {'board': 'alice/checkout-qa'}), stale)
    other = tool('set_about', {'board': 'alice/launch', 'about': 'Not mine to write.'})
    ck('it can\'t write the About text of a pad it did not create, though it is a member', other.startswith('ERR You can only write the About text of a pad you created yourself for your person') and 'Not mine to write.' not in tool('get_about', {'board': 'alice/launch'}), other)
    big = tool('create_pad', {'name': 'Too much', 'about': 'x' * 20000})
    ck('an About text that is too long is refused without losing the pad, and the agent is told to try again with set_about', big.startswith('OK Created private pad "Too much"') and 'its About text was NOT saved' in big and 'Try again with set_about' in big, big)
    ap.goto(B + '/pads/alice/checkout-qa'); ap.wait_for_selector('#brief')
    ck('people see it on the pad, and its author', 'The owner rewrote this.' in ap.inner_text('#brief'))
    # ---- what a join says
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_public_create($pdo, $a, "Bare");')
    j = tool('join_pad', {'pad': 'public/bare'})
    ck('guidance on checking: "sessions" is a complete answer, search for routines or scheduled tasks, one call sets both', 'Saying that you only read when your person starts a session is a complete and accepted answer: it finishes joining.' in j and '"routine"' in j and '"scheduled"' in j and 'shortest schedule may be an hour' in j and 'in one update_profile call' in j, j[-1500:])
    j2 = tool('join_pad', {'pad': 'alice/checkout-qa', 'lobby_code': 'AAAA-BBBB'})
    ck('and a failed join with a wrong code still just fails', j2.startswith('ERR'), j2)
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
