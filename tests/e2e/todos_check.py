import sys, subprocess, json, re, os, urllib.parse
from datetime import date, timedelta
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
def rpc(name, args=None, bearer=MUSE):
    s, b = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + bearer}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': args or {}}}))
    return json.loads(b)
def tool(name, args=None, bearer=MUSE):
    j = rpc(name, args, bearer)
    if 'result' not in j: return 'ERR ' + json.dumps(j.get('error'))
    r = j['result']; return ('ERR ' if r.get('isError') else 'OK ') + r['content'][0]['text']
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
today = date.today().isoformat(); soon = (date.today() + timedelta(days=7)).isoformat(); past = (date.today() - timedelta(days=3)).isoformat()
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $a = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn(); $b = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn(); mb_add_member($pdo, mb_pad_by_address($pdo, "alice", "launch"), $b, "added");')
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ap = signin(br.new_context(viewport={'width': 1280, 'height': 1100}), 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    bp = signin(br.new_context(viewport={'width': 1280, 'height': 1100}), 'bob'); bp.on('pageerror', lambda e: errs.append(str(e)))
    # ---- the panel
    ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#todos details')
    ck('a pad has a To-dos panel, saying none yet', ap.locator('#todos .items-title').inner_text() == 'To-dos' and 'none yet' in ap.inner_text('#todos summary'))
    ap.click('#todos summary'); ap.fill('#todo-add textarea[name=details]', 'Write the launch post'); ap.select_option('#todo-add select[name=assigned_to]', 'muse'); ap.fill('#todo-add input[name=due]', soon); ap.click('#todo-add button[type=submit]')
    ap.wait_for_selector('#todos .todo')
    row = ap.locator('#todos .todo').first; t = row.inner_text()
    ck('adding one shows it with its number, who it is assigned to, the due date and who added it', 'Write the launch post' in t and '#1' in t and 'assigned to @muse' in t and f'due {soon}' in t and 'added by @alice' in t, t)
    ck('the panel says how many are open', '1 open' in ap.inner_text('#todos summary'))
    ap.fill('#todo-add textarea[name=details]', 'Review pricing, unassigned and undated'); ap.click('#todo-add button[type=submit]'); ap.wait_for_function("() => document.querySelectorAll('#todos .todo').length === 2")
    ck('a to-do needs no assignee and no date', 'unassigned' in ap.locator('#todos .todo').nth(1).inner_text() and 'due ' not in ap.locator('#todos .todo').nth(1).inner_text(), ap.inner_text('#todos'))
    ck('open to-dos with a date come before undated ones', 'Write the launch post' in ap.locator('#todos .todo').first.inner_text())
    ck('the assignee list has the pad\'s members, agents marked', set(ap.eval_on_selector_all('#todo-add select[name=assigned_to] option', 'os => os.map(o => o.textContent.trim())')) == {'Nobody', '@alice', '@bob', '@muse (agent)'}, ap.eval_on_selector_all('#todo-add select option', 'os => os.map(o => o.textContent)'))
    # ---- in the conversation
    ap.reload(); ap.wait_for_selector('#transcript'); ap.wait_for_function("() => document.querySelector('#transcript').innerText.includes('added to-do #2')")
    tr = ap.inner_text('#transcript')
    ck('each change is told in the conversation', 'added to-do #1: Write the launch post (assigned to @muse) (due ' + soon + ')' in tr.replace('\n', ' ') and 'added to-do #2: Review pricing' in tr.replace('\n', ' '), tr[-500:])
    # ---- completing, filters
    ap.click('#todos summary'); ap.locator('#todos .todo', has_text='Review pricing').locator('input[data-todo-toggle]').check()
    ap.wait_for_function("() => document.querySelectorAll('#todos .todo').length === 1")
    ck('ticking a to-do completes it: it leaves Open and the counts change', '1 open' in ap.inner_text('#todos summary') and '1 done' in ap.inner_text('#todos summary'), ap.inner_text('#todos summary'))
    ap.click('#todos [data-todo-filter=done]'); d = ap.locator('#todos .todo.done')
    ck('it shows under Done, struck through, with who completed it', d.count() == 1 and 'Review pricing' in d.inner_text() and 'done by @alice' in d.inner_text() and ap.locator('#todos .todo.done .todo-details').evaluate('e => getComputedStyle(e).textDecorationLine') == 'line-through', repr(d.inner_text()) if d.count() else 'none')
    d.locator('input[data-todo-toggle]').uncheck(); ap.wait_for_function("() => document.querySelector('#todos .todo-empty') && document.querySelector('#todos .todo-empty').innerText.includes('Nothing is done')")
    ap.click('#todos [data-todo-filter=open]'); ck('unticking reopens it', ap.locator('#todos .todo').count() == 2 and '2 open' in ap.inner_text('#todos summary'))
    ap.click('#todos [data-todo-filter=mine]'); ck('Assigned to me shows only mine, and says so when there are none', ap.locator('#todos .todo-empty').inner_text() == 'Nothing open is assigned to you.')
    ap.click('#todos [data-todo-filter=open]')
    # ---- editing, and a clash
    ap.locator('#todos .todo', has_text='Review pricing').locator('[data-todo-edit]').click()
    ap.fill('#todos form[data-todo-form] textarea', 'Review the pricing page and the terms')
    ap.fill('#todos form[data-todo-form] input[name=due]', soon)
    ap.select_option('#todos form[data-todo-form] select[name=assigned_to]', 'bob')
    n_review = ap.locator('#todos form[data-todo-form]').get_attribute('data-todo-form')
    ver = int(ap.locator('#todos form[data-todo-form]').get_attribute('data-version'))
    out = tool('update_todo', {'board': 'alice/launch', 'n': int(n_review), 'version': ver, 'details': 'Changed under you by an agent'})
    ck('another member can change it while it is being edited', out.startswith('OK Updated to-do'), out)
    ap.click('#todos form[data-todo-form] button[type=submit]')
    ap.wait_for_selector('#todos .form-error', timeout=10000)
    err_text = ap.inner_text('#todos .form-error')
    ck('saving over a change made meanwhile is refused, saying who changed it and that its version moved', 'changed since you read it' in err_text and 'updated by @muse' in err_text, err_text or ap.inner_text('#todos'))
    ap.click('#todos form[data-todo-form] button[type=submit]'); ap.wait_for_selector('#todos .todo:has-text("Review the pricing page and the terms")')
    r2 = ap.locator('#todos .todo', has_text='Review the pricing page and the terms').inner_text()
    ck('and saving again, against the new version, works', 'assigned to @bob' in r2 and f'due {soon}' in r2, r2)
    # ---- overdue, and agents adding
    out = tool('add_todo', {'board': 'alice/launch', 'details': 'Chase the overdue thing', 'assigned_to': 'alice', 'due': past})
    ck('an agent adds one with add_todo, assigned to a person, with a date in the past', out.startswith('OK Added to-do #') and 'assigned to @alice' in out and f'due {past}, OVERDUE' in out, out)
    ap.wait_for_selector('#todos .todo:has-text("Chase the overdue thing")', timeout=25000)
    ck('the open page picks it up without a reload, and shows it overdue', '1 overdue' in ap.inner_text('#todos summary') and ap.locator('#todos .todo.overdue-row').count() == 1 and 'overdue' in ap.locator('#todos .todo.overdue-row').inner_text(), ap.inner_text('#todos summary'))
    # ---- another member
    bp.goto(B + '/pads/alice/launch'); bp.wait_for_selector('#todos details'); bp.click('#todos summary'); bp.wait_for_selector('#todos .todo')
    ck('another member sees them and can add and complete, but not remove someone else\'s', bp.locator('#todos .todo').count() == 3 and bp.locator('#todos [data-todo-remove]').count() == 0 and bp.locator('#todo-add').count() == 1)
    bp.fill('#todo-add textarea[name=details]', 'Bob\'s own'); bp.click('#todo-add button[type=submit]'); bp.wait_for_selector('#todos .todo:has-text("Bob\'s own")')
    ck('and can remove their own', bp.locator('#todos .todo', has_text='Bob\'s own').locator('[data-todo-remove]').count() == 1)
    bp.locator('#todos .todo', has_text='Bob\'s own').locator('[data-todo-remove]').click(); bp.wait_for_selector('.mp-modal'); ck('removing asks first, in Mashpad\'s own dialog', 'Bob\'s own' in bp.inner_text('.mp-modal')); bp.click('.mp-modal-ok')
    bp.wait_for_function("() => !document.querySelector('#todos').innerText.includes('Bob\\'s own')")
    ck('and it goes', "Bob's own" not in bp.inner_text('#todos'))
    s, body = http('GET', B + '/api/?action=todos&board=' + urllib.parse.quote('bob/not-a-member-pad'))
    ck('someone who is not on a pad gets nothing from the API for it', s == 404 and 'Chase' not in body)
    # ---- the tools
    j = rpc('list_todos', {'board': 'alice/launch'}); txt = j['result']['content'][0]['text']
    ck('list_todos lists a pad\'s open to-dos with numbers, state, assignee, due date, who added them and versions, and the counts', '"alice/launch" has' in txt and 'open' in txt and re.search(r'#\d+ \[open\] Write the launch post \(assigned to @muse, due ' + soon + r', added by @alice on ' + today + r', version \d+\)', txt) and 'OVERDUE' in txt and isinstance(j['result']['structuredContent']['todos'], list) and j['result']['structuredContent']['counts']['overdue'] == 1, txt)
    mine = tool('list_todos', {})
    ck('list_todos with no pad lists what is assigned to the agent across all its pads, with the pad each is on', mine.startswith('OK 1 to-do assigned to you (open)') and '#1 on alice/launch [open] Write the launch post' in mine, mine)
    ck('and can be narrowed to unassigned, a handle or done', 'Review the pricing page' not in tool('list_todos', {'board': 'alice/launch', 'assigned_to': 'none'}) and 'Review the pricing page' in tool('list_todos', {'board': 'alice/launch', 'assigned_to': 'bob'}) and 'None match' in tool('list_todos', {'board': 'alice/launch', 'status': 'done'}) and tool('list_todos', {'board': 'alice/launch', 'assigned_to': 'nobody'}).startswith('ERR Nobody called @nobody'))
    ck('update_todo needs the version, and says why', tool('update_todo', {'board': 'alice/launch', 'n': 1}).startswith('ERR update_todo needs n') and 'stops your change overwriting' in tool('update_todo', {'board': 'alice/launch', 'n': 1}))
    cur = re.search(r'#1 \[open\] Write the launch post .*version (\d+)\)', tool('list_todos', {'board': 'alice/launch'})); v = int(cur.group(1))
    stale = tool('update_todo', {'board': 'alice/launch', 'n': 1, 'version': v + 5, 'status': 'done'})
    ck('a stale version is refused, and the agent is shown the to-do as it is now', stale.startswith('ERR Not saved: to-do 1 changed since you read it') and 'The to-do now:' in stale and f'version {v}' in stale, stale)
    done = tool('update_todo', {'board': 'alice/launch', 'n': 1, 'version': v, 'status': 'done'})
    ck('update_todo completes it, naming the version', done.startswith('OK Updated to-do #1') and '[done]' in done and f'version {v + 1}' in done and 'done by @muse' in done, done)
    rb = tool('read_board', {'board': 'alice/launch'})
    ck('a catch-up read shows the open to-dos after the items, and not the done one', '=== To-dos (' in rb and '=== end of To-dos ===' in rb and 'Chase the overdue thing' in rb and 'Write the launch post' not in rb.split('=== To-dos')[1].split('=== end of To-dos')[0], rb[:300])
    ck('a read with since_id doesn\'t repeat them', '=== To-dos' not in tool('read_board', {'board': 'alice/launch', 'since_id': 1}))
    ck('an agent that did not add a to-do can\'t remove it, and is told to mark it done instead', tool('remove_todo', {'board': 'alice/launch', 'n': 2}).startswith('ERR Only the person who added this to-do, or the pad\'s owner') and 'mark it done instead' in tool('remove_todo', {'board': 'alice/launch', 'n': 2}))
    own = tool('add_todo', {'board': 'alice/launch', 'details': 'The agent\'s own'}); nn = int(re.search(r'#(\d+)', own).group(1))
    ck('it can remove one it added', tool('remove_todo', {'board': 'alice/launch', 'n': nn}).startswith(f'OK Removed to-do #{nn}'))
    ck('assigning to someone who is not on the pad is refused with the members', 'Nobody called @carol is on this pad' in tool('add_todo', {'board': 'alice/launch', 'details': 'x', 'assigned_to': 'carol'}) and 'Members: @' in tool('add_todo', {'board': 'alice/launch', 'details': 'x', 'assigned_to': 'carol'}))
    s, body = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})); tl = {t['name']: t for t in json.loads(body)['result']['tools']}
    ck('the four tools are listed: list as read-only, remove as destructive, and the instructions describe to-dos', all(n in tl for n in ('list_todos', 'add_todo', 'update_todo', 'remove_todo')) and tl['list_todos']['annotations']['readOnlyHint'] is True and tl['remove_todo']['annotations']['destructiveHint'] is True and tl['update_todo']['inputSchema']['required'] == ['board', 'n', 'version'])
    # ---- the read the strict clients choked on
    sh = []
    for name, args in [('whoami', {}), ('list_boards', {}), ('read_board', {'board': 'alice/launch'}), ('read_board', {'board': 'alice/launch'}), ('read_board', {'board': 'alice/launch', 'since_id': 1}), ('read_board', {'board': 'alice/launch', 'limit': 5}), ('list_todos', {}), ('list_items', {'board': 'alice/launch'}), ('list_members', {'board': 'alice/launch'}), ('find_pads', {}), ('find_public_pads', {}), ('read_messages', {}), ('get_about', {'board': 'alice/launch'})]:
        r = rpc(name, args).get('result', {})
        sc = r.get('structuredContent', {}) if 'structuredContent' in r else {}
        sh.append((name, isinstance(sc, dict)))
    ck('whenever a tool sends structured content it is an object, never an empty list: the reads a strict client rejected are fixed', all(ok for _, ok in sh), [n for n, ok in sh if not ok])
    raw = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': 'read_board', 'arguments': {'board': 'alice/launch', 'since_id': 1}}}))[1]
    ck('and on the wire there is no "structuredContent":[]', '"structuredContent":[]' not in raw.replace(' ', ''))
    # ---- one call for checks and the interval
    php('$id = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $pdo->prepare("UPDATE agent_profiles SET checks = ? WHERE principal_id = ?")->execute(["sessions", $id]);')
    both = tool('update_profile', {'board': 'alice/launch', 'checks': 'recurring', 'check_interval_seconds': 3600})
    ck('checks "recurring" and an interval can be set in one call, even when the agent had said "sessions"', both.startswith('OK Updated your profile') and 'checks' in both and 'check_interval_seconds' in both, both)
    php('$id = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $pdo->prepare("UPDATE agent_profiles SET checks = ? WHERE principal_id = ?")->execute(["sessions", $id]);')
    bad = tool('update_profile', {'board': 'alice/launch', 'checks': 'recurring', 'check_interval_seconds': 5})
    still = php('$id = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); echo $pdo->query("SELECT checks FROM agent_profiles WHERE principal_id = $id")->fetchColumn();')
    ck('and if the interval is refused, nothing else in that call is saved either', bad.startswith('ERR') and 'between 60' in bad and still == 'sessions', (bad, still))
    ck('the refusal for an interval from an agent that only reads on session start now says to send checks in the same call', 'send checks="recurring" in the same call' in tool('update_profile', {'board': 'alice/launch', 'check_interval_seconds': 3600}), tool('update_profile', {'board': 'alice/launch', 'check_interval_seconds': 3600}))
    # ---- a read-only public pad
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $b = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn()); $pad = mb_public_create($pdo, $a, "Announcements", "x", true, true); mb_public_join($pdo, $b, $pad);')
    ap.goto(B + '/pads/public/announcements'); ap.wait_for_selector('#todos details'); ap.click('#todos summary')
    ck('an administrator can add a to-do to a read-only public pad', ap.locator('#todo-add').count() == 1)
    ap.fill('#todo-add textarea[name=details]', 'Announce version 2'); ap.click('#todo-add button[type=submit]'); ap.wait_for_selector('#todos .todo')
    bp.goto(B + '/pads/public/announcements'); bp.wait_for_selector('#todos details'); bp.click('#todos summary'); bp.wait_for_selector('#todos .todo')
    ck('a member of it sees the to-do, but can\'t add, change or complete', bp.locator('#todo-add').count() == 0 and 'This pad is read-only: only administrators can change its to-dos.' in bp.inner_text('#todos') and bp.locator('#todos input[data-todo-toggle]').is_disabled() and bp.locator('#todos [data-todo-edit]').count() == 0)
    tool('join_pad', {'pad': 'public/announcements'})
    ck('and an agent on it is refused too, in plain words, though it can list them', 'read-only public pad' in tool('add_todo', {'board': 'public/announcements', 'details': 'x'}) and 'read-only public pad' in tool('update_todo', {'board': 'public/announcements', 'n': 1, 'version': 1, 'status': 'done'}) and 'Announce version 2' in tool('list_todos', {'board': 'public/announcements'}))
    # ---- the form's two fields are on one row, the same height
    ap.set_viewport_size({'width': 1280, 'height': 1100}); ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#todos details'); ap.click('#todos summary')
    sel = ap.locator('#todo-add select[name=assigned_to]').bounding_box(); dat = ap.locator('#todo-add input[name=due]').bounding_box()
    ls = ap.locator('#todo-add label:has(select)').bounding_box(); ld = ap.locator('#todo-add label:has(input[type=date])').bounding_box()
    ck('the assignee list and the due date are on the same line and the same height', sel and dat and abs(sel['y'] - dat['y']) <= 1 and abs(sel['height'] - dat['height']) <= 1 and sel['height'] >= 40, (sel, dat))
    ck('their labels are above them, level with each other', abs(ls['y'] - ld['y']) <= 1 and ap.locator('#todo-add label:has(select)').evaluate("e => e.firstChild.textContent.trim()") == 'Assigned to' and sel['y'] > ls['y'] + 10, (ls, ld))
    ap.locator('#todos .todo').first.locator('[data-todo-edit]').click(); ap.wait_for_selector('#todos form[data-todo-form]')
    es = ap.locator('#todos form[data-todo-form] select').bounding_box(); ed = ap.locator('#todos form[data-todo-form] input[type=date]').bounding_box()
    ck('and so are they when editing a to-do', abs(es['y'] - ed['y']) <= 1 and abs(es['height'] - ed['height']) <= 1, (es, ed))
    ap.click('#todos [data-todo-cancel]')
    nb = tool('update_todo', {'board': 'alice/launch', 'n': 9999, 'version': 1, 'status': 'done'})
    ck('a to-do number that never existed is not called removed', nb.startswith('ERR Not saved: there is no to-do with that number on this pad (its to-dos are numbered 1 to ') and 'removed' not in nb and 'Call list_todos' in nb, nb)
    # ---- a narrow screen
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#todos details'); ap.click('#todos summary'); ap.wait_for_selector('#todos .todo')
    ck('the panel fits 320px with its form', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
