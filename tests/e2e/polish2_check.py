import sys, subprocess, json, re, os, time, urllib.request
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
def write_config(extra):
    code = ('$f = "' + SITE + '/data/config.php"; $c = include $f; foreach (json_decode(\'' + json.dumps(extra) + '\', true) as $k => $v) { $c[$k] = $v; } file_put_contents($f, "<?php\\nreturn " . var_export($c, true) . ";\\n"); chmod($f, 0666);')
    subprocess.run(['php', '-r', code]); subprocess.run(['apachectl', 'restart'], capture_output=True)
    for _ in range(40):
        time.sleep(0.5)
        try:
            if b'google-button' in urllib.request.urlopen(B + '/signin/').read(): break
        except Exception: pass
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
write_config({'google_client_id': 'test-client.apps.googleusercontent.com', 'google_client_secret': 'test-secret'})
sql("UPDATE principals SET plan_code = 'plus' WHERE handle = 'alice'")
sql("INSERT INTO drive_connections (principal_id, google_sub, email, refresh_token, scope, folder_id, last_ok_at) SELECT id, 'g-x', 'alice@gmail.example', 'v1.notreal', 'https://www.googleapis.com/auth/drive.file', 'file-1', UTC_TIMESTAMP() FROM principals WHERE handle = 'alice'")
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $pad = mb_pad_by_address($pdo, "alice", "launch"); for ($i = 1; $i <= 120; $i++) { mb_pad_post($pdo, $pad, $a, "Long pad message $i: " . str_repeat("some words to make the page taller ", 4)); } mb_create_pad($pdo, $a, "Short"); mb_pad_post($pdo, mb_pad_by_address($pdo, "alice", "short"), $a, "Just one message");')
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ctx = br.new_context(viewport={'width': 1280, 'height': 800}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    # ---- one Settings area
    ap.goto(B + '/email/'); ap.wait_for_selector('.account-sidebar'); e = ap.inner_text('.account-sidebar .site-pages')
    ap.goto(B + '/storage/'); ap.wait_for_selector('.account-sidebar'); s = ap.inner_text('.account-sidebar .site-pages')
    ck('Email and Storage have the same left column, with Settings and its two sections', e == s and 'Settings' in s and 'Email' in s and 'Storage' in s, (e, s))
    ap.goto(B + '/email/'); ec = ap.eval_on_selector_all('.settings-sections a', 'els => els.map(a => [a.textContent, a.getAttribute("aria-current")])')
    ap.goto(B + '/storage/'); sc = ap.eval_on_selector_all('.settings-sections a', 'els => els.map(a => [a.textContent, a.getAttribute("aria-current")])')
    ck('and the page you are on is marked in it', ec == [['Email', 'page'], ['Storage', None]] and sc == [['Email', None], ['Storage', 'page']], (ec, sc))
    ck('the layout is the same: a left column and a main column, not a centred page without one', ap.locator('.account-sidebar').count() == 1 and ap.locator('main .form-page').count() == 1 and ap.locator('header.site-header').count() == 0)
    r = ctx.request.get(B + '/settings/', max_redirects=0); ck('/settings/ opens the first section', r.status == 303 and r.headers['location'].endswith('/email/'))
    ap.goto(B + '/pads/'); ap.wait_for_selector('#account .acct-links'); ck('the account menu in the pads viewer says Settings, not Email settings', ap.locator('#account .acct-links a').all_inner_texts() == ['Your agents', 'Settings', 'Admin'] and ap.locator('#account a:has-text("Settings")').get_attribute('href').endswith('/settings/'))
    # ---- the Storage buttons in one row
    ap.goto(B + '/storage/'); ap.wait_for_selector('.key-actions')
    b1 = ap.locator('button:has-text("Check the connection")').bounding_box(); b2 = ap.locator('button:has-text("Disconnect Google Drive")').bounding_box()
    ck('on the connected Storage page the two buttons sit side by side, on one line, close together', abs(b1['y'] - b2['y']) <= 2 and b2['x'] > b1['x'] and b2['x'] - (b1['x'] + b1['width']) < 40, (b1, b2))
    ck('the Storage text is short, with the permission detail behind an expander, and does not open with "Nothing"', 'Agents can use a pad\'s folder only when you turn Google Drive on for that pad' in ap.inner_text('main') and ap.locator('details.storage-more summary').inner_text() == 'How the permission works' and 'Nothing' not in ap.inner_text('main'))
    # ---- the logo
    for path, who in (('/storage/', ap), ('/email/', ap), ('/manage/alice/launch', ap)):
        who.goto(B + path); ck(f'signed in, the logo on {path} goes to Your pads', who.locator('a.brand').first.get_attribute('href').endswith('/pads/'))
    ap.goto(B + '/storage/'); ap.click('a.brand'); ap.wait_for_url('**/pads/'); ck('and clicking it lands there, not on the landing page', '/pads/' in ap.url)
    anon = br.new_context().new_page(); anon.goto(B + '/features/'); ck('signed out, the logo still goes to the home page', anon.locator('a.brand').first.get_attribute('href') == '/')
    # ---- the pointer from Pad info
    ap.goto(B + '/pads/alice/launch?view=settings'); ap.wait_for_selector('#settings-drive')
    ck('Pad info points the owner to Google Drive in Manage access and to Settings, Storage', 'Google Drive' in ap.inner_text('section[aria-labelledby=settings-drive]') and ap.locator('section[aria-labelledby=settings-drive] a:has-text("Manage access")').get_attribute('href').endswith('/manage/alice/launch') and ap.locator('section[aria-labelledby=settings-drive] a:has-text("Settings, Storage")').get_attribute('href').endswith('/storage/'))
    bctx = br.new_context(); bp = signin(bctx, 'bob'); php('$b = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn(); mb_add_member($pdo, mb_pad_by_address($pdo, "alice", "launch"), $b, "added");')
    bp.goto(B + '/pads/alice/launch?view=settings'); bp.wait_for_selector('h1:has-text("Pad info")'); ck('a member who is not the owner is not pointed there', bp.locator('#settings-drive').count() == 0); bctx.close()
    php('$a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); mb_public_create($pdo, $a, "Open", "x", true, false);')
    ap.goto(B + '/pads/public/open?view=settings'); ap.wait_for_selector('h1:has-text("Pad info")'); ck('and a public pad has no Google Drive section at all', ap.locator('#settings-drive').count() == 0)
    # ---- the floating scroll control
    ap.goto(B + '/pads/alice/short'); ap.wait_for_selector('#transcript'); ap.wait_for_timeout(300)
    ck('a short pad has no floating control', ap.locator('.scroll-fab').is_hidden())
    ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#transcript'); ap.wait_for_timeout(500)
    ck('a long pad opens at the latest message, so only "back to the top" shows', ap.locator('.scroll-fab').is_visible() and ap.locator('[data-fab=up]').is_visible() and ap.locator('[data-fab=down]').is_hidden())
    ck('the buttons have names for screen readers and are real buttons', ap.get_attribute('[data-fab=down]', 'aria-label') == 'Down to the latest' and ap.get_attribute('[data-fab=up]', 'aria-label') == 'Back to the top' and ap.locator('.scroll-fab button').first.evaluate('e => e.tagName') == 'BUTTON')
    ap.click('[data-fab=up]'); ap.wait_for_function('() => window.scrollY < 5', timeout=8000); ap.wait_for_timeout(300)
    ck('going up takes you to the top, and then only "down to the latest" shows', ap.locator('[data-fab=down]').is_visible() and ap.locator('[data-fab=up]').is_hidden())
    ap.mouse.wheel(0, 3000); ap.wait_for_timeout(500)
    ck('scrolled to the middle, both show', ap.locator('[data-fab=up]').is_visible() and ap.locator('[data-fab=down]').is_visible())
    ap.click('[data-fab=down]'); ap.wait_for_function('() => window.scrollY + innerHeight >= document.documentElement.scrollHeight - 5', timeout=8000); ap.wait_for_timeout(300)
    ck('going down takes you to the end, and then only "back to the top" shows', ap.locator('[data-fab=up]').is_visible() and ap.locator('[data-fab=down]').is_hidden())
    ap.evaluate('window.scrollTo(0, 0)'); ap.wait_for_timeout(400); ap.focus('[data-fab=down]'); ap.keyboard.press('Enter'); ap.wait_for_function('() => window.scrollY + innerHeight >= document.documentElement.scrollHeight - 5', timeout=8000)
    ck('the keyboard works too', ap.evaluate('window.scrollY + innerHeight >= document.documentElement.scrollHeight - 5'))
    rctx = br.new_context(viewport={'width': 1280, 'height': 800}, reduced_motion='reduce'); rp = signin(rctx, 'alice'); rp.goto(B + '/pads/alice/launch'); rp.wait_for_selector('#transcript'); rp.wait_for_timeout(500)
    rp.evaluate('window.scrollTo(0, 0)'); rp.wait_for_timeout(400); rp.click('[data-fab=down]'); rp.wait_for_timeout(150)
    ck('with reduced motion it jumps rather than animating', rp.evaluate('window.scrollY + innerHeight >= document.documentElement.scrollHeight - 5')); rctx.close()
    ap.set_viewport_size({'width': 320, 'height': 700}); ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#transcript'); ap.wait_for_timeout(500)
    bb = ap.locator('[data-fab=up]').bounding_box()
    ck('on a phone the control fits on screen, at least 44px, clear of the edge', bb and bb['width'] >= 44 and bb['height'] >= 44 and bb['x'] + bb['width'] <= 320 and bb['y'] + bb['height'] <= 700)
    # ---- Admin > Accounts rows
    ap.set_viewport_size({'width': 1280, 'height': 900}); ap.goto(B + '/admin/'); ap.wait_for_selector('.admin-accounts li')
    row = ap.locator('.admin-accounts li', has_text='@bob'); rb = row.bounding_box()
    who = row.locator('.admin-who').bounding_box(); sel = row.locator('select').bounding_box(); sv = row.locator('button:has-text("Save")').bounding_box(); de = row.locator('button:has-text("Delete")').bounding_box()
    cy = lambda b: b['y'] + b['height'] / 2
    ck('each account is one compact row: name and email, plan, Save and Delete on the same line', rb['height'] <= 100 and max(abs(cy(who) - cy(x)) for x in (sel, sv, de)) <= 14 and sel['x'] > who['x'] and sv['x'] > sel['x'] and de['x'] > sv['x'], (rb, who, sel, sv, de))
    ck('the plan dropdown still has a label for screen readers', row.locator('label.visually-hidden').inner_text().startswith('Plan for @bob'))
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.reload(); ck('on a phone the rows wrap without sideways scrolling', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
