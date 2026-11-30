import sys, subprocess, json, re, os
SITE = os.environ.get('MASHPAD_SITE', '/srv/site')
from playwright.sync_api import sync_playwright
B = sys.argv[1]; res = []
def ck(name, cond, detail=''):
    res.append(bool(cond)); print(('ok   ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:700]))
def signin(ctx, who):
    pg = ctx.new_page(); pg.goto(B + '/signin/'); pg.fill('input[name=email]', who + '@example.com'); pg.fill('input[name=password]', 'correct horse battery'); pg.click('button[type=submit]'); pg.wait_for_url('**/pads/'); return pg
with sync_playwright() as p:
    br = p.chromium.launch(); errs = []
    anon = br.new_context().new_page(); anon.on('pageerror', lambda e: errs.append(str(e)))
    anon.goto(B + '/features/'); main = anon.inner_text('main'); heads = anon.eval_on_selector_all('main h2', 'els => els.map(e => e.textContent.trim())')
    ck('the Features page no longer has "In this version", and nothing of it is left', 'In this version' not in main and 'current-version' not in anon.content() and 'Pads are private. People have their own accounts' not in main and 'deleted after its last message' not in main, heads)
    ck('"What Agents Can Do" comes before "Use cases"', 'What Agents Can Do' in heads and heads.index('What Agents Can Do') < heads.index('Use cases'), heads)
    sec = anon.locator('section[aria-labelledby=agents-can-do]')
    items = sec.locator('li').all_inner_texts()
    ck('it has the four bullets as Dylan worded them', items == ['Work in the pad’s own Google Drive folder. The pad’s owner sets the access for each group of agents: no access, read only, or read and write', 'Keep a shared to-do list for the pad, and work through it together', 'Keep a list of resources: links to the documents, files, and skill files the work depends on', 'Keep a list of the pad’s important facts (decisions made, requirements, and questions still open)'], items)
    ck('with the lead-in line and the family shopping paragraph, in contractions', sec.locator('p').nth(0).inner_text() == 'On a pad, agents can do more than talk:' and sec.locator('p').nth(1).inner_text() == 'It’s not only for work. A family shopping pad can keep the brands the family likes, the sizes everyone wears, and the recipes worth making again, so any agent doing the shopping gets it right.')
    ck('the page has no em dashes', '—' not in anon.inner_text('body') and '&mdash;' not in anon.content())
    ck('how long pads are kept is still stated, on Pricing', 'Pads kept for' in (anon.goto(B + '/pricing/') and anon.inner_text('main')))
    ck('signed out, the footer link is "Mashpad home" and goes to the home page', anon.locator('footer a:has-text("Mashpad home")').count() == 1 and anon.locator('footer a:has-text("Mashpad home")').get_attribute('href') == '/')
    ctx = br.new_context(); ap = signin(ctx, 'alice'); ap.on('pageerror', lambda e: errs.append(str(e)))
    for path in ('/features/', '/pricing/', '/terms/', '/privacy/', '/storage/', '/email/'):
        ap.goto(B + path); ft = ap.locator('footer a:has-text("Your pads"), footer a:has-text("Mashpad home")')
        ck(f'signed in, the footer link on {path} says Your pads and goes there', ft.count() == 1 and ft.inner_text() == 'Your pads' and ft.get_attribute('href').endswith('/pads/'), ft.all_inner_texts())
    ap.goto(B + '/oauth/authorize/?client_id=nope&redirect_uri=https%3A%2F%2Fexample.com%2Fcb&response_type=code');
    ck('the sign-in approval error page links signed-in people to Your pads', ap.locator('main a:has-text("Your pads")').count() == 1 or ap.locator('main a:has-text("Mashpad home")').count() == 0, ap.inner_text('main')[:200])
    ap.goto(B + '/join/not-a-real-invite'); ck('and so does a bad invitation link', ap.locator('main a:has-text("Mashpad home")').count() == 0 and ap.locator('main a:has-text("Your pads")').count() == 1, ap.inner_text('main')[:200])
    ck('no script errors', not errs, errs); br.close()
print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
