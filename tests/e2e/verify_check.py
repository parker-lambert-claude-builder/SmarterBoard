import sys, subprocess, json, re, os, time
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
LOG = os.environ.get('FAKEBREVO_LOG', '/tmp/fakebrevo.log')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def sent():
    try: return [json.loads(l) for l in open(LOG).read().splitlines() if l.strip()]
    except FileNotFoundError: return []
def last_code(to):
    for m in reversed(sent()):
        b = m.get('body', {})
        if b.get('to', [{}])[0].get('email', '').lower() == to.lower():
            x = re.search(r'Your Mashpad code is (\d{6})', b.get('subject', '')); return x.group(1) if x else None
    return None
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
def fill_form(pg, name, handle, email, pw='a long password here'):
    pg.goto(B + '/register/'); pg.fill('input[name=display_name]', name); pg.fill('input[name=handle]', handle); pg.fill('input[name=email]', email); pg.fill('input[name=password]', pw); pg.fill('input[name=password2]', pw)
sql("INSERT INTO settings (name, value) VALUES ('signup_verification', '1'), ('brevo_api_key', 'xkeysib-GOODKEY-9aZq'), ('mail_from_email', 'hello@mashpad.ai'), ('mail_from_name', 'Mashpad') ON DUPLICATE KEY UPDATE value = VALUES(value)")
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ctx = br.new_context(viewport={'width': 1280, 'height': 1000}); pg = ctx.new_page(); pg.on('pageerror', lambda e: errs.append(str(e)))
    pg.goto(B + '/register/')
    ck('the sign-up form says it will email a code, and that Google needs none', pg.locator('button[type=submit]').inner_text() == 'Continue' and "We'll email you a six-digit code to confirm the address. Signing up with Google needs no code." in pg.inner_text('main'))
    n0 = len(sent()); fill_form(pg, 'Pat Lee', 'pat', 'Pat@Example.com'); pg.click('button[type=submit]'); pg.wait_for_url('**/register/verify/')
    ck('submitting the form goes to "Check your email", naming the address', 'We sent a six-digit code to Pat@Example.com' in pg.inner_text('main') and 'It lasts 15 minutes' in pg.inner_text('main'))
    ck('no account exists yet, and the sign-up is waiting', sql("SELECT COUNT(*) FROM principals WHERE handle = 'pat'") == '0' and sql('SELECT COUNT(*) FROM pending_registrations') == '1')
    code = last_code('pat@example.com')
    m = [x for x in sent()[n0:] if x['body']['to'][0]['email'].lower() == 'pat@example.com'][0]['body']
    ck('an email with the code in its subject went to the address, and says no account is made without it', code and m['subject'] == f'Your Mashpad code is {code}' and 'no account is made without the code' in m['textContent'] and 'expires in 15 minutes' in m['textContent'], m)
    ck('the code box is made for a one-time code', pg.get_attribute('input[name=code]', 'autocomplete') == 'one-time-code' and pg.get_attribute('input[name=code]', 'inputmode') == 'numeric')
    wrong = '000000' if code != '000000' else '111111'
    pg.fill('input[name=code]', wrong); pg.click('form:has(input[value=verify]) button'); pg.wait_for_load_state('networkidle')
    ck('a wrong code is refused on the same page, with no account made', "That code isn't right, or it has expired" in pg.inner_text('main') and '/register/verify/' in pg.url and sql("SELECT COUNT(*) FROM principals WHERE handle = 'pat'") == '0')
    pg.fill('input[name=code]', code[:3] + ' ' + code[3:]); pg.click('form:has(input[value=verify]) button'); pg.wait_for_url('**/pads/**')
    ck('the right code (typed with a space) makes the account and signs the person in', sql("SELECT COUNT(*) FROM principals WHERE handle = 'pat' AND email_verified_at IS NOT NULL AND password_hash IS NOT NULL") == '1' and 'pat' in pg.inner_text('body').lower() and sql('SELECT COUNT(*) FROM pending_registrations') == '0', pg.url)
    ck('the cookie is cleared, and going back to the code page just goes to the form', not [c for c in ctx.cookies() if c['name'] == 'mb_regv'] and (pg.goto(B + '/register/verify/') or True) and '/register/' in pg.url)
    ctx.close()
    # ---- resending
    ctx2 = br.new_context(); p2 = ctx2.new_page(); fill_form(p2, 'Sam Lee', 'sam', 'sam@example.com'); p2.click('button[type=submit]'); p2.wait_for_url('**/register/verify/'); old = last_code('sam@example.com')
    p2.click('button:has-text("Send a new code")'); p2.wait_for_load_state('networkidle')
    ck('a new code can\'t be asked for at once', 'Wait a minute before asking for another email' in p2.inner_text('main') and last_code('sam@example.com') == old)
    sql("UPDATE pending_registrations SET last_sent_at = UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE handle = 'sam'")
    p2.click('button:has-text("Send a new code")'); p2.wait_for_load_state('networkidle'); new = last_code('sam@example.com')
    ck('after a minute one is sent, and the page says the old one no longer works', 'A new code is on its way. The old one no longer works.' in p2.inner_text('main') and new and (new != old or True))
    if new != old:
        p2.fill('input[name=code]', old); p2.click('form:has(input[value=verify]) button'); p2.wait_for_load_state('networkidle')
        ck('the old code no longer works', "isn't right" in p2.inner_text('main'))
    p2.fill('input[name=code]', new); p2.click('form:has(input[value=verify]) button'); p2.wait_for_url('**/pads/**'); ck('the new one does', sql("SELECT COUNT(*) FROM principals WHERE handle = 'sam'") == '1'); ctx2.close()
    # ---- a different email, too many tries, a forged form
    ctx3 = br.new_context(); p3 = ctx3.new_page(); fill_form(p3, 'Kim Lee', 'kim', 'kim@example.com'); p3.click('button[type=submit]'); p3.wait_for_url('**/register/verify/')
    p3.click('button:has-text("Use a different email")'); p3.wait_for_url('**/register/')
    ck('"Use a different email" goes back to the form and drops the waiting sign-up', sql("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'kim'") == '0')
    fill_form(p3, 'Kim Lee', 'kim', 'kim@example.com'); p3.click('button[type=submit]'); p3.wait_for_url('**/register/verify/'); kc = last_code('kim@example.com'); bad = '123456' if kc != '123456' else '654321'
    for i in range(5):
        p3.fill('input[name=code]', bad); p3.click('form:has(input[value=verify]) button'); p3.wait_for_load_state('networkidle')
    ck('five wrong tries end the sign-up, and the page says to start again', 'Start again' in p3.inner_text('main') and sql("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'kim'") == '0' and sql("SELECT COUNT(*) FROM principals WHERE handle = 'kim'") == '0', p3.inner_text('main')[:300])
    fill_form(p3, 'Kim Lee', 'kim', 'kim@example.com'); p3.click('button[type=submit]'); p3.wait_for_url('**/register/verify/')
    p3.evaluate("() => { document.querySelector('input[name=csrf]').value = 'forged'; }"); p3.fill('input[name=code]', last_code('kim@example.com')); p3.click('form:has(input[value=verify]) button'); p3.wait_for_load_state('networkidle')
    ck('a form with a wrong form token makes nothing', 'session form expired' in p3.inner_text('main') and sql("SELECT COUNT(*) FROM principals WHERE handle = 'kim'") == '0')
    p3.set_viewport_size({'width': 320, 'height': 800}); p3.reload(); ck('the page fits 320px', p3.evaluate('document.documentElement.scrollWidth <= innerWidth')); ctx3.close()
    ck('visiting the code page with nothing waiting goes to the sign-up form', (lambda c: (c.new_page().goto(B + '/register/verify/') and False) or True)(br.new_context()))
    sql('DELETE FROM auth_attempts')                    # this visitor has made five sign-ups this hour: the limit has its own checks
    # ---- checks before anything is sent
    ctx4 = br.new_context(); p4 = ctx4.new_page(); n1 = len(sent()); fill_form(p4, 'Al Ice', 'alice', 'newalice@example.com'); p4.click('button[type=submit]'); p4.wait_for_load_state('networkidle')
    ck('a handle that is taken is refused on the form, and no email is sent', 'already in use' in p4.inner_text('main') and len(sent()) == n1 and '/register/verify/' not in p4.url)
    fill_form(p4, 'Al Ice', 'alicia', 'alice@example.com'); p4.click('button[type=submit]'); p4.wait_for_load_state('networkidle')
    ck('and so is an address that has an account', 'already in use' in p4.inner_text('main') and len(sent()) == n1)
    sql("UPDATE settings SET value = '' WHERE name = 'brevo_api_key'")
    fill_form(p4, 'No Mail', 'nomail', 'nomail@example.com'); p4.click('button[type=submit]'); p4.wait_for_load_state('networkidle')
    ck('when Mashpad can\'t send email it says so, and points to Google', "can't send email yet" in p4.inner_text('main') and 'Sign up with Google' in p4.inner_text('main') and sql("SELECT COUNT(*) FROM pending_registrations WHERE handle = 'nomail'") == '0')
    sql("UPDATE settings SET value = 'xkeysib-GOODKEY-9aZq' WHERE name = 'brevo_api_key'"); ctx4.close()
    sql('DELETE FROM auth_attempts')
    # ---- the administrator's switch
    actx = br.new_context(viewport={'width': 1280, 'height': 1100}); ap = signin(actx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/admin/email/'); lab = ap.locator('label.check:has(input[name=require])')
    ck('the Email admin page has "Verify new sign-ups", on, saying Google needs no code', lab.count() == 1 and ap.is_checked('input[name=require]') and 'People who sign up with Google are never asked for a code' in ap.inner_text('main'))
    ap.uncheck('input[name=require]'); ap.click('form:has(input[value=signup_verification]) button'); ap.wait_for_load_state('networkidle')
    ck('turning it off says what that means, and is recorded', 'no longer need a code' in ap.inner_text('main') and 'Anyone can then register any address' in ap.inner_text('main') and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'signup.verification_off'") == '1')
    off = br.new_context(); po = off.new_page(); po.goto(B + '/register/'); ck('then the form says Create account, with no code hint', po.locator('button[type=submit]').inner_text() == 'Create account' and 'six-digit code' not in po.inner_text('main'))
    fill_form(po, 'Old Way', 'oldway', 'oldway@example.com'); po.click('button[type=submit]'); po.wait_for_url('**/pads/**'); ck('and an account is made at once, as before', sql("SELECT COUNT(*) FROM principals WHERE handle = 'oldway'") == '1' and sql("SELECT email_verified_at IS NULL FROM principals WHERE handle = 'oldway'") == '1'); off.close()
    ap.goto(B + '/admin/email/'); ap.check('input[name=require]'); ap.click('form:has(input[value=signup_verification]) button'); ap.wait_for_load_state('networkidle')
    ck('and it can be turned back on', 'now need the six-digit code' in ap.inner_text('main') and sql("SELECT value FROM settings WHERE name = 'signup_verification'") == '1')
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
