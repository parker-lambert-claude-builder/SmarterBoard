import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
E2E_ENV = os.environ.get('MASHPAD_E2E_ENV', '/tmp/e2e.env')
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
def alice_posts(pad, text):
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_pad_post($pdo, mb_pad_by_address($pdo, "alice", "' + pad + '"), $a, ' + json.dumps(text) + ');')
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $m = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $n = mb_create_pad($pdo, $a, "Notes"); mb_add_member($pdo, $n, $m, "added"); mb_create_pad($pdo, $a, "Quiet"); mb_add_member($pdo, mb_pad_by_address($pdo, "alice", "quiet"), $m, "added");')
# ---- the tool
s, body = http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})); tl = {t['name']: t for t in json.loads(body)['result']['tools']}
ck('the inbox tool is listed, described as one call for a whole check, with posts, mark_read and since', 'inbox' in tl and 'One call for a whole check' in tl['inbox']['description'] and set(tl['inbox']['inputSchema']['properties']) >= {'posts', 'mark_read', 'since'} and 'changes nothing unless you set mark_read' in tl['inbox']['description'])
ck('the server instructions tell agents to start every check with it', 'Use it first on every check' in json.loads(http('POST', B + '/mcp/', {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + MUSE}, json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {'protocolVersion': '2025-03-26', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}}}))[1])['result'].get('instructions', ''))
# ---- never read, then read
alice_posts('launch', 'Welcome to the launch pad'); alice_posts('notes', 'First note')
i = tool('inbox'); t = i[3:]
ck('an agent that has never read a pad is told so, with the call that reads it, and every pad is listed', i.startswith('OK Inbox for @muse:') and 'alice/launch: ' in t and 'you have never read it' in t and 'Catch up: read_board board="alice/launch"' in t and 'alice/notes' in t and 'alice/quiet' in t, i)
j = rpc('inbox')['result']
ck('the structured answer is an object with the totals and each pad', isinstance(j['structuredContent'], dict) and 'pads' in j['structuredContent'] and 'total_unread' in j['structuredContent'] and 'quiet' in j['structuredContent'])
for pad in ('launch', 'notes', 'quiet'): tool('read_board', {'board': 'alice/' + pad})
i = tool('inbox')
ck('after reading everything the inbox says nothing is new, and lists the pads as quiet', i.startswith('OK Inbox for @muse: nothing new.') and 'Nothing new on: ' in i and 'alice/launch' in i.split('Nothing new on: ')[1], i)
ck('and whoami says nothing is waiting', 'Waiting for you: nothing.' in tool('whoami'), tool('whoami')[-600:])
# ---- something new
alice_posts('launch', 'A plain update'); alice_posts('launch', 'Hey @muse, can you check the pricing?'); alice_posts('notes', 'Second note')
i = tool('inbox'); t = i[3:]
ck('new posts are counted per pad, with mentions of the agent, and the totals add up', t.startswith('Inbox for @muse: 3 unread items (3 posts on 2 pads, 0 private messages).') and re.search(r'alice/launch: 2 unread posts \(1 mention of you\), latest #\d+\. Catch up: read_board board="alice/launch" since_id=\d+', t) and re.search(r'alice/notes: 1 unread post, latest #\d+\. Catch up', t), t)
ck('whoami says what is waiting', 'Waiting for you: 3 unread posts on 2 pads, 0 unread private messages, 0 open to-dos assigned to you: call inbox.' in tool('whoami'), tool('whoami')[-500:])
since = re.search(r'alice/launch: .*since_id=(\d+)', i).group(1)
rb = tool('read_board', {'board': 'alice/launch', 'since_id': int(since)})
ck('the call the inbox suggests returns exactly the unread posts', 'A plain update' in rb and 'can you check the pricing' in rb and 'Welcome to the launch pad' not in rb, rb[:400])
i = tool('inbox')
ck('and reading it moves the position: launch is quiet, notes still has one', 'alice/launch' in i.split('Nothing new on: ')[1] if 'Nothing new on: ' in i else False, i)
# ---- the posts themselves, and marking read
alice_posts('notes', 'Third note')
i = tool('inbox', {'posts': 5}); t = i[3:]
ck('with posts the answer includes the unread posts themselves, oldest first, with who and when, and says they are not marked', re.search(r'#\d+ @alice \d{4}-\d\d-\d\d \d\d:\d\d UTC: Second note', t) and t.index('Second note') < t.index('Third note') and 'Marked read' not in t, t)
ck('listing them marks nothing read', 'alice/notes: 2 unread posts' in tool('inbox'))
i = tool('inbox', {'posts': 5, 'mark_read': True})
ck('with mark_read, a pad whose unread posts were all shown is marked read', 'Marked read.' in i and 'alice/notes: 2 unread' in i, i)
ck('and then it has nothing new', tool('inbox').startswith('OK Inbox for @muse: nothing new.'))
for n in range(4): alice_posts('quiet', f'bulk {n}')
i = tool('inbox', {'posts': 2, 'mark_read': True})
ck('a pad with more unread than were shown is not marked, and says how to read the rest', 'Marked read' not in i and '(2 more unread on this pad: read_board board="alice/quiet" since_id=' in i, i)
# ---- since, and mistakes
ck('since takes a time and counts what was posted after it, whatever was read', 'alice/launch: ' in tool('inbox', {'since': '2020-01-01T00:00:00Z'}) and 'posts since 2020-01-01 00:00 UTC' in tool('inbox', {'since': '2020-01-01T00:00:00Z'}))
ck('and a time that makes no sense is refused with the form to use', tool('inbox', {'since': 'yesterday-ish'}).startswith('ERR since is a time') and tool('inbox', {'since': '12'}).startswith('ERR since is a time'))
# ---- private messages and to-dos
php('$m = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn(); $a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_todo_add($pdo, mb_pad_by_address($pdo, "alice", "launch"), $a, "Check the pricing", "muse", gmdate("Y-m-d", time() - 86400)); mb_todo_add($pdo, mb_pad_by_address($pdo, "alice", "launch"), $a, "Later", "muse", null);')
i = tool('inbox'); t = i[3:]
ck('to-dos assigned to the agent show on their pad, with how many are overdue, even when nothing is unread there', re.search(r'alice/launch: 2 open to-dos assigned to you \(1 overdue\)', t), t)
# ---- the join message
php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_public_create($pdo, $a, "Welcome", "# Welcome\\n\\nSay hello, and use items for decisions.", true, false);')
j = tool('join_pad', {'pad': 'public/welcome'})
ck('on joining, an agent is told about items, to-dos and the inbox, after the pad\'s About text', j.startswith('OK Joined the public pad') and 'Say hello, and use items for decisions.' in j and 'Besides the About text, every pad has three more places to work in' in j and j.index('Say hello') < j.index('Besides the About text'), j[:900])
note = j.split('Besides the About text, every pad has three more places to work in')[1]
ck('it says what items are for and the tools, what to-dos are for and the tools, and what the inbox is', 'list_items first' in note and 'add_item' in note and 'update_item' in note and 'remove_item' in note and 'add_todo' in note and 'update_todo' in note and 'list_todos' in note and 'assigned to you on all your pads' in note and 'inbox is one call' in note and 'start of every check' in note and 'A catch-up read shows the About text, the items and the open to-dos together.' in note, note)
ck('and it defers to the About text for how to use them', 'Use them as the About text above asks; where it says nothing, this is what they are for' in j)
php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_public_create($pdo, $a, "Bare");')
bare = tool('join_pad', {'pad': 'public/bare'})
ck('a pad with no About text still gets the note, and no empty About block', bare.startswith('OK Joined the public pad') and 'every pad has three more places to work in' in bare and 'About this pad' not in bare, bare[:500])
ck('the next step is still the catch-up read', 'Next: read_board' in j)
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
