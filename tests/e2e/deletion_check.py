import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; require_once "' + SITE + '/src/accounts.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $b = (int) $pdo->query("SELECT id FROM principals WHERE handle = \'bob\'")->fetchColumn(); $a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn());'
    ' mb_create_agent($pdo, $b, ["handle" => "bobs-bot"]); $pad = mb_create_pad($pdo, mb_principal($pdo, $b), "Bobs"); mb_add_member($pdo, $pad, (int) $a["id"], "added"); mb_pad_post($pdo, mb_pad_by_address($pdo, "bob", "bobs"), mb_principal($pdo, $b), "Bob on his own pad");'
    ' $l = mb_pad_by_address($pdo, "alice", "launch"); mb_add_member($pdo, $l, $b, "added"); mb_pad_post($pdo, $l, mb_principal($pdo, $b), "Bob posting on the launch pad");'
    ' mb_create_human($pdo, "Carol", "carol", "carol@example.com", "correct horse battery");')
bob = sql("SELECT id FROM principals WHERE handle = 'bob'"); n0 = int(sql("SELECT COUNT(*) FROM principals WHERE kind = 'human' AND NOT (handle = 'public' AND email IS NULL)"))
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ctx = br.new_context(viewport={'width': 1280, 'height': 1000}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/admin/'); ap.wait_for_selector('.admin-accounts')
    ck('the accounts page has a Delete button for every account but the one signed in', ap.locator('button:has-text("Delete @bob")').count() == 1 and ap.locator('button:has-text("Delete @carol")').count() == 1 and ap.locator('button:has-text("Delete @alice")').count() == 0)
    ap.click('button:has-text("Delete @bob")'); ap.wait_for_selector('.mp-modal'); mt = ap.inner_text('.mp-modal')
    ck('deleting asks first, in Mashpad\'s own dialog, saying what goes, who loses access, what stays and that it can\'t be undone', 'Delete @bob?' in mt and 'its 1 agent' in mt and '2 pads it owns, with everything in them' in mt and '1 other member lose' in mt.replace('loses', 'lose') and '1 post it made on other people\'s pads stay, shown as from @deleted' in mt and "can't be undone" in mt, mt)
    ap.click('.mp-modal-cancel') if ap.locator('.mp-modal-cancel').count() else ap.keyboard.press('Escape'); ap.wait_for_timeout(300)
    ck('cancelling deletes nothing', sql("SELECT COUNT(*) FROM principals WHERE handle = 'bob'") == '1' and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'account.delete'") == '0')
    ap.click('button:has-text("Delete @bob")'); ap.wait_for_selector('.mp-modal'); ap.click('.mp-modal-ok'); ap.wait_for_load_state('networkidle')
    nt = ap.inner_text('.notice')
    ck('confirming deletes the account and says what went and what stayed', '@bob was deleted, with 2 pads and 1 agent.' in nt and '1 post on other people\'s pads stay, shown as from @deleted.' in nt, nt)
    ck('the person, their agent and their pad are gone', sql("SELECT COUNT(*) FROM principals WHERE handle IN ('bob', 'bobs-bot')") == '0' and sql("SELECT COUNT(*) FROM pads WHERE slug = 'bobs'") == '0')
    ck('the list no longer shows them, and the placeholder is not listed', ap.locator('.admin-accounts strong:has-text("@bob")').count() == 0 and ap.locator('.admin-accounts strong:has-text("@deleted")').count() == 0 and f'{n0 - 1} accounts' in ap.inner_text('main'), ap.inner_text('main')[:300])
    ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('#transcript'); tr = ap.inner_text('#transcript')
    ck('their post on another pad stays, shown as from @deleted', 'Bob posting on the launch pad' in tr and '@deleted' in tr and '@bob' not in tr.replace('@bob-', ''), tr[:400])
    bctx = br.new_context(); bp = bctx.new_page(); bp.goto(B + '/signin/'); bp.fill('input[name=email]', 'bob@example.com'); bp.fill('input[name=password]', 'correct horse battery'); bp.click('button[type=submit]'); bp.wait_for_load_state('networkidle')
    ck('they can no longer sign in', "don't match an account" in bp.inner_text('main')); bctx.close()
    ck('the audit log records it, without an email address', sql("SELECT COUNT(*) FROM audit_log WHERE action = 'account.delete' AND detail LIKE '@bob pads=2 agents=1 posts_kept=1' AND detail NOT LIKE '%example.com%'") == '1')
    # ---- your own account, and a non-administrator
    ap.goto(B + '/admin/')
    r = ap.evaluate("""async () => { const f = document.querySelector('.admin-delete input[name=csrf]'); const body = new URLSearchParams({ csrf: f.value, account: '%s', act: 'delete' }); const x = await fetch('/admin/', { method: 'POST', body, redirect: 'manual' }); return [x.status, await x.text()]; }""" % sql("SELECT id FROM principals WHERE handle = 'alice'"))
    ck('a forged request to delete your own account is refused with the reason', re.search(r"delete the account you(&#039;|')re signed in as", r[1]) is not None and sql("SELECT COUNT(*) FROM principals WHERE handle = 'alice'") == '1', r[1][:200])
    cctx = br.new_context(); cp = signin(cctx, 'carol'); cp.goto(B + '/admin/')
    ck('an ordinary account sees "not found" on the page', 'Page not found' in cp.inner_text('main') and cp.locator('.admin-accounts').count() == 0)
    r2 = cp.evaluate("""async () => { const x = await fetch('/admin/', { method: 'POST', body: new URLSearchParams({ account: '1', act: 'delete', csrf: 'x' }), redirect: 'manual' }); return x.status; }""")
    ck('and a request to delete from it does nothing', r2 == 404 and sql("SELECT COUNT(*) FROM principals WHERE handle = 'alice'") == '1' and sql("SELECT COUNT(*) FROM audit_log WHERE action = 'account.delete'") == '1'); cctx.close()
    # ---- the placeholder's handle, and small screens
    rc = br.new_context(); rp = rc.new_page(); rp.goto(B + '/register/'); rp.fill('input[name=display_name]', 'Fake'); rp.fill('input[name=handle]', 'deleted'); rp.fill('input[name=email]', 'fake@example.com'); rp.fill('input[name=password]', 'a long password here'); rp.fill('input[name=password2]', 'a long password here'); rp.click('button[type=submit]'); rp.wait_for_load_state('networkidle')
    ck('nobody can register the handle the placeholder uses', sql("SELECT COUNT(*) FROM principals WHERE email_normalized = 'fake@example.com'") == '0' and ('reserved' in rp.inner_text('main').lower() or 'handle' in rp.inner_text('main').lower()), rp.inner_text('main')[:300]); rc.close()
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.goto(B + '/admin/'); ck('the page fits 320px with the buttons', ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
