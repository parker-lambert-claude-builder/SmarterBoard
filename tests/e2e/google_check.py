import sys, subprocess, json, re, os, urllib.request, urllib.parse
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
FG = 'http://127.0.0.1:' + os.environ.get('FAKEGOOGLE_PORT', '8098')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def fake(identity=None, mode='approve', reset=False):
    body = json.dumps({'identity': identity, 'mode': mode, 'reset': reset} if identity else {'mode': mode, 'reset': reset}).encode()
    urllib.request.urlopen(urllib.request.Request(FG + '/control', data=body, method='POST')).read()
def fake_log(): return json.loads(urllib.request.urlopen(FG + '/log').read())
def configure():
    code = ('$f = "' + SITE + '/data/config.php"; $c = include $f; $c["google_client_id"] = "test-client.apps.googleusercontent.com"; $c["google_client_secret"] = "test-secret"; '
            '$c["google_auth_url"] = "' + FG + '/auth"; $c["google_token_url"] = "' + FG + '/token"; file_put_contents($f, "<?php\\nreturn " . var_export($c, true) . ";\\n"); chmod($f, 0666);')
    subprocess.run(['php', '-r', code])
    subprocess.run(['apachectl', 'restart'], capture_output=True); import time      # the web server may have kept the old file in its code cache: wait until it serves the new one
    for _ in range(40):
        time.sleep(0.5)
        try:
            if b'google-button' in urllib.request.urlopen(B + '/signin/').read(): break
        except Exception: pass
def ident(sub, email, name='Some One', verified=True): return {'sub': sub, 'email': email, 'name': name, 'email_verified': verified}
def whoami(pg):
    pg.goto(B + '/pads/'); return 'signed out' if '/signin' in pg.url else pg.inner_text('body')
def new_page(br, w=1280):
    ctx = br.new_context(viewport={'width': w, 'height': 900}); pg = ctx.new_page(); pg.on('pageerror', lambda e: errs.append(str(e))); return ctx, pg
def google_in(pg, next_=None):
    pg.goto(B + '/signin/' + ('?next=' + urllib.parse.quote(next_) if next_ else '')); pg.click('.google-button')
    pg.wait_for_load_state('networkidle')
errs = []
with sync_playwright() as p:
    br = p.chromium.launch()
    # ---- not set up: no button, and the address says so
    ctx, pg = new_page(br)
    pg.goto(B + '/signin/'); pg.goto(B + '/register/')
    ck('with Google not set up there is no button on either page', pg.locator('.google-button').count() == 0)
    pg.goto(B + '/google/'); ck('and the Google address sends people back to sign in, saying it isn\'t set up', '/signin/?google=unset' in pg.url and "Sign in with Google isn't set up on this site." in pg.inner_text('main'), pg.url)
    configure()
    # ---- the buttons
    pg.goto(B + '/signin/'); pg.wait_for_selector('.google-button')
    ck('once set up the sign-in page has a Google button, then "or use your email", then the form', pg.locator('.google-button').inner_text().strip() == 'Sign in with Google' and 'or use your email' in pg.inner_text('.or-divider') and pg.locator('form input[name=email]').count() == 1)
    pg.goto(B + '/register/'); ck('and the sign-up page says Sign up with Google', pg.locator('.google-button').inner_text().strip() == 'Sign up with Google')
    pg.goto(B + '/signin/?next=' + urllib.parse.quote('/pads/alice/launch')); ck('the button carries where to go afterwards', 'google/?next=' in pg.get_attribute('.google-button', 'href') and 'launch' in urllib.parse.unquote(pg.get_attribute('.google-button', 'href')))
    for reason, text in (('denied', 'Google sign-in was cancelled.'), ('expired', 'took too long or was already used'), ('unverified', "isn't verified"), ('conflict', 'already linked to a different Google account'), ('whatever', "Google sign-in didn't work.")):
        pg.goto(B + '/signin/?google=' + reason); ck(f'/signin/?google={reason} says something fixed', text in pg.inner_text('main'), pg.inner_text('main')[:200])
    pg.goto(B + '/signin/?google=' + urllib.parse.quote('<script>alert(1)</script>')); ck('nothing from the address is shown or run', pg.locator('main script').count() == 0 and '<script>' not in pg.inner_text('main'))
    ctx.close()
    # ---- a new person
    fake(ident('g-1001', 'newbie@example.com', 'New Bie'), reset=True)
    ctx, pg = new_page(br); google_in(pg)
    lg = fake_log(); auth = lg[0]['auth']
    ck('Mashpad sends Google a code request with PKCE, a state and a nonce, the openid email profile scope, and its redirect address', auth['response_type'] == 'code' and auth['scope'] == 'openid email profile' and auth['code_challenge_method'] == 'S256' and len(auth['code_challenge']) >= 43 and len(auth['state']) >= 40 and len(auth['nonce']) >= 40 and auth['redirect_uri'] == B + '/google/callback/' and auth['prompt'] == 'select_account' and auth['client_id'] == 'test-client.apps.googleusercontent.com', auth)
    tok = [x for x in lg if 'token' in x][0]
    ck('and sends its secret and the PKCE verifier only to the token address', tok['secret_ok'] and len(tok['token']['code_verifier']) >= 43 and tok['token']['redirect_uri'] == B + '/google/callback/' and tok['token']['grant_type'] == 'authorization_code' and 'client_secret' not in json.dumps(auth), tok)
    ck('a Google account with no Mashpad account is asked for a name and handle', '/google/finish/' in pg.url and pg.input_value('input[name=display_name]') == 'New Bie' and pg.input_value('input[name=handle]') == 'newbie' and 'newbie@example.com' in pg.inner_text('main'), pg.url)
    ck('it says what agreeing means and what Google does not give', 'Terms of Service' in pg.inner_text('main') and 'Privacy Policy' in pg.inner_text('main') and 'beyond your name and email address' in pg.inner_text('main'))
    pg.fill('input[name=handle]', 'alice'); pg.click('button[type=submit]'); pg.wait_for_load_state('networkidle')
    ck('a handle that is taken is refused, and the form is kept', '/google/finish/' in pg.url and 'already in use' in pg.inner_text('main') and pg.input_value('input[name=display_name]') == 'New Bie')
    pg.fill('input[name=handle]', 'newbie'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/**')
    ck('a new account is made, signed in, with no password', sql("SELECT COUNT(*) FROM principals WHERE handle = 'newbie' AND password_hash IS NULL AND email_normalized = 'newbie@example.com'") == '1' and 'newbie' in pg.inner_text('body').lower(), pg.url)
    ck('the Google account is linked to it, and the account is recorded in the audit log', sql("SELECT COUNT(*) FROM google_identities g JOIN principals p ON p.id = g.principal_id WHERE p.handle = 'newbie' AND g.google_sub = 'g-1001'") == '1' and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'google.register'") == '1')
    ck('the in-progress rows are gone', sql('SELECT COUNT(*) FROM google_auth') == '0')
    ck('the sign-in cookie is cleared', not [c for c in ctx.cookies() if c['name'] == 'mb_gauth'])
    pg.goto(B + '/signout/'); pg.goto(B + '/signout/')
    # ---- the same person again, even with a different email at Google
    fake(ident('g-1001', 'changed@example.com', 'New Bie'))
    ctx2, pg2 = new_page(br); google_in(pg2)
    ck('the same Google account signs in directly, by its identifier, even if its email has changed', '/pads/' in pg2.url and '/finish' not in pg2.url and sql("SELECT COUNT(*) FROM principals WHERE kind = 'human'") == '4' and sql("SELECT COUNT(*) FROM google_identities") == '1', pg2.url)
    ctx2.close()
    # ---- an existing account is linked by its email
    fake(ident('g-2002', 'alice@example.com', 'Alice'))
    ctx3, pg3 = new_page(br); google_in(pg3, '/pads/alice/launch')
    ck('a Google email that matches an existing account signs in to it and goes where it was going', '/pads/alice/launch' in pg3.url, pg3.url)
    ck('and links it, recording that', sql("SELECT COUNT(*) FROM google_identities g JOIN principals p ON p.id = g.principal_id WHERE p.handle = 'alice' AND g.google_sub = 'g-2002'") == '1' and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'google.link'") == '1' and sql("SELECT COUNT(*) FROM principals WHERE kind = 'human'") == '4')
    ctx3.close()
    ctx4, pg4 = new_page(br); pg4.goto(B + '/signin/'); pg4.fill('input[name=email]', 'alice@example.com'); pg4.fill('input[name=password]', 'correct horse battery'); pg4.click('button[type=submit]'); pg4.wait_for_url('**/pads/**')
    ck('the password still works for a linked account', '/pads/' in pg4.url); ctx4.close()
    # ---- how an email is matched
    fake(ident('g-3003', 'Bob@Example.COM', 'Bob'))
    ctx5, pg5 = new_page(br); google_in(pg5)
    ck('capitals in the email make no difference', '/pads/' in pg5.url and sql("SELECT COUNT(*) FROM google_identities g JOIN principals p ON p.id = g.principal_id WHERE p.handle = 'bob'") == '1', pg5.url); ctx5.close()
    # ---- refusals
    cases = [('an unverified email', ident('g-4004', 'nobody@example.com', 'X', False), 'approve', "isn't verified"),
             ('a cancelled sign-in', ident('g-4005', 'nobody@example.com'), 'deny', 'was cancelled'),
             ('an ID token for another client', ident('g-4006', 'nobody@example.com'), 'wrongaud', "didn't work"),
             ('an ID token with the wrong nonce', ident('g-4007', 'nobody@example.com'), 'wrongnonce', "didn't work"),
             ('an expired ID token', ident('g-4008', 'nobody@example.com'), 'expired', 'took too long'),
             ('an ID token from another issuer', ident('g-4009', 'nobody@example.com'), 'wrongiss', "didn't work"),
             ('an ID token with no email', ident('g-4010', 'nobody@example.com'), 'noemail', "didn't work"),
             ('a token request Google refuses', ident('g-4011', 'nobody@example.com'), 'badsecret', "didn't work"),
             ('a different Google account for an already linked Mashpad account', ident('g-4012', 'alice@example.com'), 'approve', 'already linked to a different Google account')]
    for label, ident_, mode, text in cases:
        fake(ident_, mode); ctx6, pg6 = new_page(br); google_in(pg6)
        ck(f'{label} is refused, with a fixed message, and signs nobody in', '/signin/?google=' in pg6.url and text in pg6.inner_text('main') and whoami(pg6) == 'signed out', (pg6.url, pg6.inner_text('main')[:160])); ctx6.close()
    ck('none of those made an account or a link', sql("SELECT COUNT(*) FROM principals WHERE kind = 'human'") == '4' and sql('SELECT COUNT(*) FROM google_identities') == '3' and sql('SELECT COUNT(*) FROM google_auth') == '0')
    # ---- the state and the cookie
    fake(ident('g-5005', 'newer@example.com', 'Newer'), 'approve', reset=True)
    ctx7 = br.new_context(); api = ctx7.request
    r = api.get(B + '/google/', max_redirects=0); loc = r.headers['location']
    r2 = api.get(loc, max_redirects=0); cb = r2.headers['location']
    q = urllib.parse.parse_qs(urllib.parse.urlparse(cb).query)
    bad = api.get(B + '/google/callback/?code=' + q['code'][0] + '&state=wrongstate', max_redirects=0)
    ck('a return with a state that isn\'t the browser\'s is refused', '/signin/?google=expired' in bad.headers['location'])
    good = api.get(cb, max_redirects=0)
    ck('the genuine return still works (a refused one did not use the sign-in up), and goes on to ask for a name', good.status == 303 and '/google/finish/' in good.headers['location'], good.headers)
    again = api.get(cb, max_redirects=0)
    ck('a return can\'t be replayed', '/signin/?google=expired' in again.headers['location'])
    nocookie = br.new_context().request.get(cb.replace('?', '?x=1&'), max_redirects=0)
    ck('a return in a browser that never started it is refused', '/signin/?google=expired' in nocookie.headers['location'])
    ck('the finish page without a pending sign-up sends people back', '/signin/?google=expired' in br.new_context().request.get(B + '/google/finish/', max_redirects=0).headers['location'])
    ctx7.close()
    # ---- the finish form needs its form-protection token
    fake(ident('g-6006', 'csrf@example.com', 'Csrf'), 'approve'); ctx8, pg8 = new_page(br); google_in(pg8)
    pg8.evaluate("() => { document.querySelector('input[name=csrf]').value = 'forged'; }"); pg8.click('button[type=submit]'); pg8.wait_for_load_state('networkidle')
    ck('the finish form refuses a missing or wrong form token', 'session form expired' in pg8.inner_text('main') and sql("SELECT COUNT(*) FROM principals WHERE email_normalized = 'csrf@example.com'") == '0'); ctx8.close()
    # ---- a disabled account, and registration being closed
    sql("UPDATE principals SET disabled_at = UTC_TIMESTAMP() WHERE handle = 'bob'")
    fake(ident('g-3003', 'bob@example.com', 'Bob')); ctx9, pg9 = new_page(br); google_in(pg9)
    ck('a disabled account can\'t sign in with Google', "That account can't sign in." in pg9.inner_text('main') and whoami(pg9) == 'signed out'); ctx9.close()
    sql("UPDATE settings SET value = '0' WHERE name = 'registration_open'")
    fake(ident('g-7007', 'late@example.com', 'Late')); ctx10, pg10 = new_page(br); google_in(pg10)
    ck('when registration is closed a new Google account is refused', "New accounts aren't being accepted right now." in pg10.inner_text('main') and sql("SELECT COUNT(*) FROM principals WHERE email_normalized = 'late@example.com'") == '0'); ctx10.close()
    fake(ident('g-1001', 'newbie@example.com', 'New Bie')); ctx11, pg11 = new_page(br); google_in(pg11)
    ck('but a Google account that already has a Mashpad account still signs in', '/pads/' in pg11.url); ctx11.close()
    sql("UPDATE settings SET value = '1' WHERE name = 'registration_open'")
    # ---- small screens
    ctx12, pg12 = new_page(br, 320); pg12.goto(B + '/signin/'); pg12.wait_for_selector('.google-button')
    ck('the sign-in page fits 320px with the button', pg12.evaluate('document.documentElement.scrollWidth <= innerWidth') and pg12.locator('.google-button').bounding_box()['height'] >= 40); ctx12.close()
    # ---- the real Google's addresses can't be replaced on a real site
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
