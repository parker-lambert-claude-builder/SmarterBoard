import sys, subprocess, json, re, os, time, urllib.request, urllib.parse
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
FG = 'http://127.0.0.1:' + os.environ.get('FAKEGOOGLE_PORT', '8098')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def fake(identity=None, **kw):
    body = {'reset': True, **kw}
    if identity: body['identity'] = identity
    urllib.request.urlopen(urllib.request.Request(FG + '/control', data=json.dumps(body).encode(), method='POST')).read()
def fake_log(): return json.loads(urllib.request.urlopen(FG + '/log').read())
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
ME = {'sub': 'g-drive-1', 'email': 'alice.drive@gmail.example', 'name': 'Alice Drive', 'email_verified': True}
write_config({'google_client_id': 'test-client.apps.googleusercontent.com', 'google_client_secret': 'test-secret', 'google_auth_url': FG + '/auth', 'google_token_url': FG + '/token', 'google_drive_api_url': FG + '/drive/v3', 'google_revoke_url': FG + '/revoke'})
sql("UPDATE principals SET plan_code = 'plus' WHERE handle = 'alice'")
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    anon = br.new_context(); r = anon.request.get(B + '/storage/', max_redirects=0)
    ck('signed out, Storage sends people to sign in and back', r.status == 303 and '/signin/?next=' in r.headers['location'])
    bctx = br.new_context(); bp = signin(bctx, 'bob'); bp.goto(B + '/storage/')
    ck('a Free account sees what Storage is, that it needs Plus, and no Connect button', 'Storage is part of the Plus plan' in bp.inner_text('main') and bp.locator('button:text-is("Connect Google Drive")').count() == 0 and bp.locator('nav[aria-label="Main navigation"] a:has-text("Storage")').count() == 1)
    r2 = bp.evaluate("""async () => { const t = document.querySelector('input[name=csrf]'); const x = await fetch('/storage/', { method: 'POST', body: new URLSearchParams({ csrf: t ? t.value : 'x', act: 'connect' }), redirect: 'manual' }); return [x.status, x.type]; }""")
    ck('and a forged request to connect from it goes nowhere', sql("SELECT COUNT(*) FROM drive_connections") == '0' and sql("SELECT COUNT(*) FROM google_auth WHERE kind = 'drive'") == '0', r2)
    ctx = br.new_context(viewport={'width': 1280, 'height': 1000}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e))); ap.goto(B + '/storage/')
    ck('a Plus account is offered Connect Google Drive, with what it does and that it is separate from signing in', ap.locator('button:text-is("Connect Google Drive")').count() == 1 and 'Agents can use a pad\'s folder only when you turn Google Drive on for that pad' in ap.inner_text('main') and 'separate from signing in with Google' in ap.locator('.storage-more').text_content() and "can't see anything else in your Drive" in ap.locator('.storage-more').text_content() and 'Nothing in your Drive' not in ap.inner_text('main'))
    # ---- connecting
    fake(ME); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_url('**/storage/?drive=connected'); t = ap.inner_text('main')
    ck('connecting returns to Storage and says so, naming the Google account, with a link to the Mashpad folder', 'Google Drive is connected.' in t and 'alice.drive@gmail.example' in t and ap.locator('a:has-text("Open the Mashpad folder")').count() == 1 and ap.get_attribute('a:has-text("Open the Mashpad folder")', 'href').startswith('https://drive.google.com/drive/folders/file-'), t[:400])
    lg = fake_log(); au = [x['auth'] for x in lg if 'auth' in x][0]; tk = [x['token'] for x in lg if 'token' in x][0]
    ck('Google was asked for the narrow permission and the email only, with lasting access, a consent screen, PKCE, state and a nonce', au['scope'] == 'openid email https://www.googleapis.com/auth/drive.file' and au['access_type'] == 'offline' and 'consent' in au['prompt'] and au['code_challenge_method'] == 'S256' and len(au['state']) >= 40 and len(au['nonce']) >= 40 and au['redirect_uri'] == B + '/google/callback/', au)
    ck('the code was exchanged with the secret and the PKCE verifier, and a folder named Mashpad was made in the Drive', tk['grant_type'] == 'authorization_code' and len(tk['code_verifier']) >= 43 and any(x.get('drive') == 'POST /drive/v3/files' for x in lg), lg)
    raw = sql("SELECT refresh_token FROM drive_connections"); html = ap.content()
    ck('the lasting token is sealed in the database, and appears nowhere in the page', raw.startswith('v1.') and 'refresh' not in raw and '1//refresh' not in html and 'v1.' not in html and sql("SELECT COUNT(*) FROM drive_connections") == '1')
    ck('connecting did not sign anyone in or link a Google sign-in', sql("SELECT COUNT(*) FROM google_identities") == '0' and sql("SELECT COUNT(*) FROM audit_log WHERE action IN ('google.sign_in', 'google.link', 'google.register')") == '0' and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.connect'") == '1' and sql("SELECT COUNT(*) FROM google_auth") == '0')
    ck('the page offers to check and to disconnect, and not to connect again', ap.locator('button:has-text("Check the connection")').count() == 1 and ap.locator('button:has-text("Disconnect Google Drive")').count() == 1 and ap.locator('button:text-is("Connect Google Drive")').count() == 0)
    ap.click('button:has-text("Check the connection")'); ap.wait_for_load_state('networkidle')
    ck('checking says it is connected and the folder is there', 'Connected as alice.drive@gmail.example. The Mashpad folder is there.' in ap.inner_text('.notice'))
    # ---- disconnecting
    ap.click('button:has-text("Disconnect Google Drive")'); ap.wait_for_selector('.mp-modal'); mt = ap.inner_text('.mp-modal')
    ck('disconnecting asks first, and says the folder and files stay in the Drive', 'Disconnect Google Drive?' in mt and 'stay in your Drive' in mt, mt)
    ap.click('.mp-modal-ok'); ap.wait_for_load_state('networkidle'); lg2 = fake_log()
    ck('confirming revokes the access at Google, forgets the connection here, and says what stays', any('revoke' in x for x in lg2) and sql("SELECT COUNT(*) FROM drive_connections") == '0' and 'The Mashpad folder and its files are still in your Drive' in ap.inner_text('.notice') and ap.locator('button:text-is("Connect Google Drive")').count() == 1, ap.inner_text('main')[:300])
    ck('nothing was deleted in the Drive, and the disconnect is recorded', not [x for x in lg2 if str(x.get('drive', '')).startswith('DELETE')] and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'drive.disconnect'") == '1')
    # ---- what can go wrong
    for label, kw, text in (('cancelling at Google', {'mode': 'deny'}, 'You cancelled at Google'),
                            ('leaving the folder permission unticked', {'drive_scope': False}, 'Mashpad needs permission to create its own folder'),
                            ('Google not giving lasting access', {'no_refresh': True}, "didn't give Mashpad lasting access"),
                            ('the Drive API not being turned on', {'drive_fail': True}, 'Is the Google Drive API turned on')):
        fake(ME, **kw); ap.goto(B + '/storage/'); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_url('**/storage/?drive=*'); ap.wait_for_load_state('networkidle')
        ck(f'{label} is explained on the Storage page, and nothing is kept', text in ap.inner_text('.error') and sql("SELECT COUNT(*) FROM drive_connections") == '0' and sql("SELECT COUNT(*) FROM google_auth") == '0', (ap.url, ap.inner_text('main')[:200]))
    # ---- a stale or forged return
    fake(ME); ctx7 = br.new_context(); api = ctx7.request
    ap.goto(B + '/storage/'); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_url('**/storage/?drive=connected'); sql("DELETE FROM drive_connections")
    ap.evaluate("() => document.querySelector('input[name=csrf]')") ; ap.goto(B + '/storage/')
    ap.evaluate("() => { document.querySelector('input[name=csrf]').value = 'forged'; }"); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_load_state('networkidle')
    ck('a connect form with a wrong form token goes nowhere', 'session form expired' in ap.inner_text('main') and ap.url.endswith('/storage/'))
    # ---- the plan drops
    fake(ME); ap.goto(B + '/storage/'); ap.click('button:text-is("Connect Google Drive")'); ap.wait_for_url('**/storage/?drive=connected')
    sql("UPDATE principals SET plan_code = 'free' WHERE handle = 'alice'"); ap.goto(B + '/storage/')
    ck('if the plan drops to Free the connection is still shown, with a note, and can be disconnected', 'alice.drive@gmail.example' in ap.inner_text('main') and 'no longer includes storage' in ap.inner_text('main') and ap.locator('button:has-text("Disconnect Google Drive")').count() == 1)
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.reload(); ck('the page fits 320px', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
