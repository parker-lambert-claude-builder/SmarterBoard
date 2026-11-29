import sys, subprocess, json, re, os, time, urllib.request, urllib.parse
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
FG = 'http://127.0.0.1:' + os.environ.get('FAKEGOOGLE_PORT', '8098')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def fake(identity=None, mode='approve', redirect_ok=True):
    body = json.dumps({'identity': identity, 'mode': mode, 'redirect_ok': redirect_ok, 'reset': True} if identity else {'mode': mode, 'redirect_ok': redirect_ok, 'reset': True}).encode()
    urllib.request.urlopen(urllib.request.Request(FG + '/control', data=body, method='POST')).read()
def write_config(extra):
    code = ('$f = "' + SITE + '/data/config.php"; $c = include $f; foreach (json_decode(\'' + json.dumps(extra) + '\', true) as $k => $v) { $c[$k] = $v; } file_put_contents($f, "<?php\\nreturn " . var_export($c, true) . ";\\n"); chmod($f, 0666);')
    subprocess.run(['php', '-r', code]); subprocess.run(['apachectl', 'restart'], capture_output=True)
    for _ in range(40):
        time.sleep(0.5)
        try: urllib.request.urlopen(B + '/signin/').read(); break
        except Exception: pass
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
CID, GOOD = 'test-client.apps.googleusercontent.com', 'test-secret'; WRONG = 'GOCSPX-wrongsecret-AbCd'
write_config({'google_auth_url': FG + '/auth', 'google_token_url': FG + '/token'})
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    # ---- who can see it
    anon = br.new_context(); r = anon.request.get(B + '/admin/keys/'); ck('signed out, the page does not exist', r.status == 404 and 'Keys and secrets' not in r.text())
    bp = signin(br.new_context(), 'bob'); bp.goto(B + '/admin/keys/'); ck('and an ordinary account gets the same "not found"', 'Page not found' in bp.inner_text('main') and 'Keys and secrets' not in bp.content())
    ctx = br.new_context(viewport={'width': 1280, 'height': 1100}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/admin/'); ck('the admin menu has a Keys link', ap.locator('nav[aria-label="Admin sections"] a:has-text("Keys")').count() == 1)
    ap.goto(B + '/admin/keys/'); t = ap.inner_text('main')
    ck('an administrator sees Keys and secrets, with Google first, its return address and that sign-in is off', 'Keys and secrets' in t and 'Sign in with Google' in t and B + '/google/callback/' in t and 'Sign in with Google is off' in t and 'Not set.' in t, t[:500])
    ck('it says secrets are encrypted and never shown again, and that data/config.php wins', 'stored encrypted and are never shown again' in t and 'data/config.php wins' in t)
    ck('the secret box is a password box that doesn\'t autofill; the ID box is text', ap.get_attribute('input[name=google_client_secret]', 'type') == 'password' and ap.get_attribute('input[name=google_client_id]', 'type') == 'text' and ap.get_attribute('input[name=google_client_secret]', 'autocomplete') == 'off')
    ck('the other keys section points to the Email page', ap.locator('#other-h').count() == 1 and ap.locator('main a[href$="admin/email/"]').count() >= 1)
    # ---- saving
    ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle'); ck('saving with every box empty says nothing changed', 'Nothing changed.' in ap.inner_text('main') and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'key.set'") == '0')
    ap.fill('input[name=google_client_id]', 'not-a-client-id'); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('a client ID of the wrong shape is refused, saying what one looks like', 'A Google client ID looks like' in ap.inner_text('main') and sql("SELECT COUNT(*) FROM settings WHERE name = 'key.google_client_id'") == '0')
    ap.fill('input[name=google_client_id]', CID); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('a client ID is saved, shown back, with who saved it and when; the secret still not set; sign-in still off', 'Saved.' in ap.inner_text('main') and ap.input_value('input[name=google_client_id]') == CID and 'Saved by @alice' in ap.inner_text('[data-key=google_client_id]') and 'Sign in with Google is off' in ap.inner_text('main'), ap.inner_text('main')[:500])
    ap.fill('input[name=google_client_secret]', 'has spaces in it ok'); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('a secret with spaces is refused without being shown back', 'A client secret is one run of at least 8 characters' in ap.inner_text('main') and 'has spaces' not in ap.content())
    ap.fill('input[name=google_client_secret]', WRONG); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    st = ap.inner_text('[data-key=google_client_secret]'); html = ap.content()
    ck('a secret is saved, and the page shows only its last four characters', 'Saved, ends AbCd' in st and 'wrongsecret' not in html and 'GOCSPX' not in html and 'Leave the box empty to keep it' in st, st)
    ck('the secret box is empty after saving, and the page says sign-in is on', ap.input_value('input[name=google_client_secret]') == '' and 'Sign in with Google is on' in ap.inner_text('main'))
    raw = sql("SELECT value FROM settings WHERE name = 'key.google_client_secret'")
    ck('in the database the secret is sealed: not the text, and not part of it', raw.startswith('v1.') and 'wrongsecret' not in raw and 'GOCSPX' not in raw and sql("SELECT value FROM settings WHERE name = 'key.google_client_id'") == CID, raw[:30])
    ck('the audit log says who set the keys and never the values', sql("SELECT COUNT(*) FROM audit_log WHERE action = 'key.set'") == '2' and sql("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%wrongsecret%' OR detail LIKE '%test-client%' OR subject LIKE '%wrongsecret%'") == '0')
    ap.reload(); ck('after a reload (and a repeat of the form is not offered) the secret is still not in the page', 'wrongsecret' not in ap.content() and 'AbCd' in ap.inner_text('[data-key=google_client_secret]'))
    # ---- the check with Google
    fake(); ap.click('form:has(input[name=act][value=check]) button'); ap.wait_for_load_state('networkidle')
    ck('checking with a wrong secret says Google rejected it, and where to copy them from', 'Google rejected the client ID or the client secret' in ap.inner_text('main') and ap.locator('.error').count() >= 1, ap.inner_text('main')[:400])
    ap.fill('input[name=google_client_secret]', GOOD); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('pasting the right one replaces it (the old last four are gone)', 'AbCd' not in ap.inner_text('[data-key=google_client_secret]'), ap.inner_text('[data-key=google_client_secret]'))
    ap.click('form:has(input[name=act][value=check]) button'); ap.wait_for_load_state('networkidle')
    ck('checking now says Google accepted both and names the return address', 'Google accepted the client ID and secret' in ap.inner_text('main') and B + '/google/callback/' in ap.inner_text('.notice'), ap.inner_text('main')[:400])
    fake(redirect_ok=False); ap.click('form:has(input[name=act][value=check]) button'); ap.wait_for_load_state('networkidle')
    ck('and if Google hasn\'t the return address listed, it says which address to add', 'isn\'t listed as an authorized redirect URI' in ap.inner_text('main') and B + '/google/callback/' in ap.inner_text('.error'))
    fake()
    # ---- it works: the button, and a real sign-up through the stand-in Google, with nothing in data/config.php
    ck('the config file holds neither value', 'google_client_secret' not in open(SITE + '/data/config.php').read() and 'google_client_id' not in open(SITE + '/data/config.php').read())
    gc = br.new_context(); gp = gc.new_page(); gp.goto(B + '/signin/')
    ck('the sign-in page now has the Google button', gp.locator('.google-button').count() == 1)
    fake({'sub': 'g-9001', 'email': 'viakeys@example.com', 'name': 'Via Keys', 'email_verified': True})
    gp.click('.google-button'); gp.wait_for_load_state('networkidle')
    ck('and signing in works with values saved on the page', '/google/finish/' in gp.url and 'viakeys@example.com' in gp.inner_text('main'), gp.url); gc.close()
    # ---- the form token, and small screens
    ap.goto(B + '/admin/keys/'); ap.evaluate("() => { document.querySelector('form[autocomplete=off] input[name=csrf]').value = 'forged'; }"); ap.fill('input[name=google_client_id]', 'forged-attempt.apps.googleusercontent.com'); ap.click('form[autocomplete=off] button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('a form with a wrong form token changes nothing', 'session form expired' in ap.inner_text('main') and sql("SELECT value FROM settings WHERE name = 'key.google_client_id'") == CID)
    # ---- removing, with a confirmation
    ap.goto(B + '/admin/keys/'); ap.click('button:has-text("Remove client secret")'); ap.wait_for_selector('.mp-modal')
    ck('removing asks first, saying what stops', 'Mashpad stops using the client secret' in ap.inner_text('.mp-modal') and sql("SELECT COUNT(*) FROM settings WHERE name = 'key.google_client_secret'") == '1')
    ap.click('.mp-modal-ok'); ap.wait_for_load_state('networkidle')
    ck('confirming removes the secret and its record, says so, turns sign-in off, and the ID stays', 'Client secret removed.' in ap.inner_text('main') and sql("SELECT COUNT(*) FROM settings WHERE name LIKE 'key.google_client_secret%'") == '0' and 'Sign in with Google is off' in ap.inner_text('main') and sql("SELECT COUNT(*) FROM settings WHERE name = 'key.google_client_id'") == '1')
    ap.goto(B + '/signin/'); ck('the button is gone from the sign-in page', ap.locator('.google-button').count() == 0)
    ap.goto(B + '/admin/keys/'); ap.click('form:has(input[name=act][value=check]) button'); ap.wait_for_load_state('networkidle')
    ck('checking with nothing saved says to save both first', 'Save both the client ID and the client secret first.' in ap.inner_text('main'))
    ck('the audit log records the removal, without a value', sql("SELECT COUNT(*) FROM audit_log WHERE action = 'key.clear'") == '1')
    # ---- the file wins
    write_config({'google_client_id': 'file-client.apps.googleusercontent.com', 'google_client_secret': 'FILE-SECRET-123456789'})
    ap2 = signin(br.new_context(viewport={'width': 1280, 'height': 1100}), 'alice'); ap2.goto(B + '/admin/keys/')
    sc = ap2.inner_text('[data-key=google_client_secret]')
    ck('values set in data/config.php are shown as such, with their last four characters for a secret, and can\'t be edited here', 'Set in data/config.php (ends 6789), which wins' in sc and ap2.is_disabled('input[name=google_client_secret]') and ap2.is_disabled('input[name=google_client_id]') and 'FILE-SECRET' not in ap2.content(), sc)
    ck('and the button is on, because the file set both', 'Sign in with Google is on' in ap2.inner_text('main'))
    ap2.set_viewport_size({'width': 320, 'height': 800}); ap2.reload(); ck('the page fits 320px', ap2.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
