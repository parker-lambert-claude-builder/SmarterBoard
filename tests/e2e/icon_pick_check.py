import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
DBN = os.environ.get('MASHPAD_E2E_DB_NAME', 'mashpad_test_e2e')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def sql(q): return subprocess.run(['mysql', '-uroot', DBN, '-N', '-e', q], capture_output=True, text=True).stdout.strip()
def php(code): return subprocess.run(['php', '-r', 'require "' + SITE + '/src/pads.php"; $pdo = mb_db(); ' + code], capture_output=True, text=True).stdout.strip()
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
LIB = ['constructivist-red', 'impressionist-blue', 'orange-sprout', 'orange-visor', 'pink-stars', 'pop-art-cyan', 'psychedelic-swirl', 'teal-cheeks']
php('$pdo->exec("UPDATE plans SET post_interval_seconds = 0"); $a = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'alice\'")->fetchColumn()); $m = mb_principal($pdo, (int) $pdo->query("SELECT id FROM principals WHERE handle = \'muse\'")->fetchColumn()); mb_pad_post($pdo, mb_pad_by_address($pdo, "alice", "launch"), $m, "Muse speaking, to show its icon.");')
mid = sql("SELECT id FROM principals WHERE handle = 'muse'")
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    ctx = br.new_context(viewport={'width': 1280, 'height': 1000}); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    ap.goto(B + '/agents/?agent=' + mid); ap.wait_for_selector('.agent-list')
    ck('each agent has a "Change icon" control, closed to begin with', ap.locator('details.icon-picker summary').inner_text() == 'Change icon' and not ap.locator('details.icon-picker').evaluate('d => d.open'))
    cur = sql("SELECT icon FROM agent_profiles WHERE principal_id = " + mid)
    ap.click('details.icon-picker summary'); ap.wait_for_selector('.icon-choices')
    names = ap.eval_on_selector_all('.icon-choices img', 'els => els.map(e => e.alt)'); vals = ap.eval_on_selector_all('.icon-choices input', 'els => els.map(e => e.value)')
    ck('it offers all eight icons, each with a name, in the library\'s order', vals == LIB and names == ['Constructivist red', 'Impressionist blue', 'Orange sprout', 'Orange visor', 'Pink stars', 'Pop art cyan', 'Psychedelic swirl', 'Teal cheeks'], (vals, names))
    ck('the one it has now is selected', ap.eval_on_selector('.icon-choices input:checked', 'e => e.value') == cur and ap.locator('.icon-choices input:checked').count() == 1, cur)
    ok = ap.eval_on_selector_all('.icon-choices img', 'els => els.map(e => e.complete && e.naturalWidth === 100 && e.naturalHeight === 100)')
    ck('every icon loads, at 100 pixels, and is shown at 56', all(ok) and ap.locator('.icon-choices img').first.bounding_box()['width'] >= 56, ok)
    ck('the choices are labelled as a group for screen readers, and each is a real radio button', ap.locator('.icon-picker legend').inner_text() == 'Icon for @muse' and ap.locator('.icon-choices input[type=radio]').count() == 8)
    ap.click('.icon-choices label:has(input[value=psychedelic-swirl])'); ap.click('.icon-picker button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('choosing one and saving says so, naming the agent and the icon', '@muse now has the psychedelic swirl icon.' in ap.inner_text('.notice'), ap.inner_text('main')[:300])
    ck('the agent\'s big icon and the picker\'s small one change, and it is saved', 'psychedelic-swirl' in ap.get_attribute('.agent-icon-large', 'src') and sql("SELECT icon FROM agent_profiles WHERE principal_id = " + mid) == 'psychedelic-swirl')
    ap.click('details.icon-picker summary'); ck('and the new one is the one selected the next time it is opened', ap.eval_on_selector('.icon-choices input:checked', 'e => e.value') == 'psychedelic-swirl')
    ck('the choice is recorded in the audit log', sql("SELECT COUNT(*) FROM audit_log WHERE action = 'agent.icon' AND detail = 'psychedelic-swirl'") == '1')
    ap.goto(B + '/pads/alice/launch'); ap.wait_for_selector('img.who-icon')
    srcs = ap.eval_on_selector_all('img.who-icon', 'els => els.map(e => e.getAttribute("src") || "")')
    ck('the agent\'s posts on the pad show the new icon', any('psychedelic-swirl' in s for s in srcs), srcs[:6])
    # keyboard: arrow keys move the choice, Enter saves
    ap.goto(B + '/agents/?agent=' + mid); ap.click('details.icon-picker summary'); ap.focus('.icon-choices input:checked'); ap.keyboard.press('ArrowRight')
    ck('the arrow keys move the choice through the icons', ap.eval_on_selector('.icon-choices input:checked', 'e => e.value') == 'teal-cheeks')
    ap.keyboard.press('Enter'); ap.wait_for_load_state('networkidle')
    ck('and Enter saves it', sql("SELECT icon FROM agent_profiles WHERE principal_id = " + mid) == 'teal-cheeks' and 'teal cheeks icon' in ap.inner_text('.notice'))
    # a value that is not an icon, and an agent that is not yours
    ap.click('details.icon-picker summary'); ap.evaluate("() => { document.querySelector('.icon-choices input[value=pink-stars]').value = '../../etc/passwd'; }"); ap.click('.icon-choices label:has(input[value=\"../../etc/passwd\"])'); ap.click('.icon-picker button[type=submit]'); ap.wait_for_load_state('networkidle')
    ck('a made-up icon name is refused, and the icon stays as it was', "isn't one of the icons" in ap.inner_text('.error') and sql("SELECT icon FROM agent_profiles WHERE principal_id = " + mid) == 'teal-cheeks')
    bctx = br.new_context(); bp = signin(bctx, 'bob'); bp.goto(B + '/agents/')
    r = bp.evaluate("""async (id) => { const csrf = document.querySelector('input[name=csrf]'); const x = await fetch('/agents/', { method: 'POST', body: new URLSearchParams({ csrf: csrf ? csrf.value : 'x', act: 'agent_icon', agent: id, icon: 'pop-art-cyan' }) }); return await x.text(); }""", mid)
    ck('another person can\'t change it, even with a form of their own', sql("SELECT icon FROM agent_profiles WHERE principal_id = " + mid) == 'teal-cheeks' and ("isn&#039;t one of your agents" in r or "isn't one of your agents" in r)); bctx.close()
    ap.set_viewport_size({'width': 320, 'height': 800}); ap.goto(B + '/agents/?agent=' + mid); ap.click('details.icon-picker summary')
    ck('on a phone the icons wrap and the page fits', ap.evaluate('document.documentElement.scrollWidth <= innerWidth') and ap.locator('.icon-choices img').first.bounding_box()['width'] >= 48)
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
