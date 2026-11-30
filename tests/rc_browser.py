"""Native Chromium release gate: four role journeys on desktop and mobile.
Only disposable fixture data. No production credentials, no live providers.
"""
import base64
import hmac
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import sync_playwright, expect
from web_e2e import ROOT, PHP, PASSWORD, application


def clean_env(path):
    env = {k:v for k,v in os.environ.items() if not k.startswith('WORKSPACE_')}
    return env | {'WORKSPACE_DB':'sqlite','WORKSPACE_DATA':str(path),
                  'WORKSPACE_RC_DISPOSABLE':'1'}


def keyboard(page, target, key='Enter'):
    """Reach an actual visible control in the tab order, without mouse or JS focus."""
    expect(target).to_have_count(1)
    for _ in range(250):
        if target.evaluate('(e) => e === document.activeElement'):
            assert target.evaluate('(e) => getComputedStyle(e).outlineStyle !== "none" || getComputedStyle(e).boxShadow !== "none"'), 'Missing visible focus'
            page.keyboard.press(key)
            return
        page.keyboard.press('Tab')
    raise AssertionError('Control not reachable by keyboard: '+str(target))


def layout(page):
    expect(page.locator('main')).to_be_visible()
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'), 'Horizontal page overflow: '+page.url
    assert page.locator('.workspace-nav > *').count() <= 6


def navigate(page, root, route):
    response = page.goto(root+route)
    assert response and response.status == 200, (route, response.status if response else None)
    layout(page)


def login(page, root, role, secret=None, step=-1):
    navigate(page,root,'?p=login')
    page.locator('input[name=email]').fill(role+'@example.test')
    page.locator('input[name=password]').fill(PASSWORD)
    keyboard(page,page.get_by_role('button',name='Войти',exact=True))
    page.wait_for_url('**/?p=overview')
    navigate(page,root,'?p=security')
    if secret is None:
        secret=base64.b32decode(page.locator('#mfa-secret').inner_text())
    while int(time.time())//30 <= step:
        time.sleep(.25)
    step=int(time.time())//30
    mac=hmac.digest(secret,step.to_bytes(8,'big'),'sha1'); off=mac[-1]&15
    code=f'{(int.from_bytes(mac[off:off+4],"big")&0x7fffffff)%1000000:06d}'
    page.locator('input[name=code]').fill(code)
    keyboard(page,page.get_by_role('button',name='Подключить и подтвердить' if page.locator('#mfa-secret').count() else 'Подтвердить',exact=True))
    expect(page.get_by_text('Второй фактор подтверждён.',exact=True).first).to_be_visible()
    return secret,step


def open_link(page, target, route):
    keyboard(page,target)
    page.wait_for_url(lambda u: parse_qs(urlsplit(u).query).get('p')==[route])
    layout(page)


def nav(page, name, route):
    group=page.locator('.workspace-nav details').filter(has=page.get_by_role('link',name=name,exact=True,include_hidden=True))
    if group.count() and group.get_attribute('open') is None:
        keyboard(page,group.locator('summary'),'Space')
    open_link(page,page.locator('.workspace-nav').get_by_role('link',name=name,exact=True),route)


def run(browser, root, ids, width, height, fixtures):
    results=[]
    # Fresh browser contexts per role; owner modes share the same genuine MFA session.
    for role in ('developer','manager','owner'):
        ctx=browser.new_context(viewport={'width':width,'height':height},accept_downloads=False)
        try:
            page=ctx.new_page(); page.set_default_timeout(10000)
            errors=[]; page.on('pageerror',lambda e: errors.append(str(e)))
            fixtures[role]=login(page,root,role,*fixtures.get(role,(None,-1)))
            navigate(page,root,'?p=overview')
            keyboard(page,page.get_by_role('link',name='К содержимому',exact=True))
            assert page.evaluate('document.activeElement.id')=='content','Skip link did not move focus'
            if role=='developer':
                assert 'Secret task' not in page.locator('main').inner_text()
                open_link(page,page.locator('.today-section').get_by_role('link',name='RC keyboard task',exact=True),'task')
                state=page.locator('select[name=state]'); state.select_option('doing')
                keyboard(page,page.locator('form.task-state').get_by_role('button',name='Сохранить',exact=True))
                expect(page.get_by_text('Статус задачи сохранён.',exact=True)).to_be_visible()
                expect(state).to_have_value('doing')
                open_link(page,page.get_by_role('link',name='Постоянная ссылка и связи',exact=True),'object')
                expect(page.locator('main')).to_contain_text('RC keyboard task');results.append('developer')
                # Actual forbidden navigation (not a missing link alone).
                assert page.goto(root+f'?p=project&id={ids["private"]}').status in (403,404)
            elif role=='manager':
                nav(page,'Сервисы и review','catalog')
                expect(page.locator('main')).to_contain_text('PR #7')
                expect(page.locator('main')).to_contain_text('ожидание')
                open_link(page,page.get_by_role('link',name='Очередь проекта',exact=True),'lead')
                expect(page.locator('main')).to_contain_text('Implement')
                # A complete commit identifier must stay readable inside the review card,
                # not merely be clipped to the viewport to satisfy layout().
                card=page.locator(f'#review-task-{ids["task"]}')
                sha=card.locator('.review-head-sha')
                expect(sha).to_have_text('a'*40)
                expect(sha).to_be_visible()
                assert sha.evaluate('''e => {
                    const bounds=e.closest('article').getBoundingClientRect();
                    const range=document.createRange(); range.selectNodeContents(e);
                    return [...range.getClientRects()].every(r =>
                        r.left >= bounds.left - 1 && r.right <= bounds.right + 1);
                }'''), 'Commit SHA escapes review card: '+page.url
                decision=page.locator(f'#review-task-{ids["task"]} form').filter(has=page.locator('select[name=operation]'))
                decision.locator('select[name=operation]').select_option('approved')
                decision.locator('input[name=note]').fill('RC verified review')
                keyboard(page,decision.get_by_role('button',name='Сохранить (MFA)',exact=True))
                expect(page.get_by_text('Изменения сохранены.',exact=True)).to_be_visible()
                expect(page.locator(f'#review-task-{ids["task"]}')).to_contain_text('approved');results.append('team')
            else:
                nav(page,'Сценарии портфеля','company')
                for name in ('a','b'):
                    page.locator(f'select[name="{name}[projects][]"]').select_option(str(ids['project']))
                keyboard(page,page.get_by_role('button',name='Сравнить',exact=True))
                expect(page.get_by_role('heading',name='Разница B − A по валютам (известные суммы)')).to_be_visible()
                layout(page)
                page.locator('select[name=selected]').select_option('1')
                page.locator('input[name=note]').fill('RC comparison accepted with disclosed missing costs')
                keyboard(page,page.get_by_role('button',name='Зафиксировать решение и снимок',exact=True))
                expect(page.get_by_role('heading',name='Сохранённый снимок',exact=True)).to_be_visible()
                layout(page);results.append('company')
                navigate(page,root,'?p=overview')
                profiles=page.locator('details.work-profiles')
                keyboard(page,profiles.locator('summary'),'Space')
                company=profiles.locator('input[name="modes[]"][value=company]')
                freelancer=profiles.locator('input[name="modes[]"][value=freelancer]')
                expect(company).to_be_checked()
                expect(freelancer).not_to_be_checked()
                keyboard(page,freelancer,'Space')
                expect(freelancer).to_be_checked()
                keyboard(page,profiles.get_by_role('button',name='Сохранить профили',exact=True))
                expect(page.get_by_text('Рабочие профили сохранены.',exact=True)).to_be_visible()
                expect(profiles.locator('summary')).to_contain_text('Developer Company + Freelancer')
                expect(company).to_be_checked()
                expect(freelancer).to_be_checked()
                open_link(page,page.locator('.today-section').get_by_role('link',name='Offered order',exact=True),'clients')
                expect(page.get_by_role('heading',name='Сводная карточка заказа')).to_be_visible()
                expect(page.get_by_text('Согласовать предложение v1',exact=True)).to_be_visible()
                open_link(page,page.get_by_role('link',name='Постоянная ссылка заказа и связи',exact=True),'object')
                expect(page.locator('main')).to_contain_text('Offered order');results.append('freelancer')
            assert not errors, errors
        finally:ctx.close()
    return results


if __name__=='__main__':
    with tempfile.TemporaryDirectory(prefix='cw-rc-') as tmp, sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_BIN') or shutil.which('chromium') or None,headless=True)
        try:
            report=[]
            for w,h in ((1280,820),(390,844)):
                # Independently seeded install so mobile exercises actual writes too.
                data=Path(tmp)/f'data-{w}';data.mkdir(mode=0o700)
                env=clean_env(data)
                ids=json.loads(subprocess.check_output([PHP,'tests/rc_seed.php'],cwd=ROOT,env=env,text=True))
                with application(env) as root:
                    journeys=run(browser,root,ids,w,h,{})
                    assert journeys==['developer','team','company','freelancer']
                    report.append({'viewport':[w,h],'journeys':journeys})
            print(json.dumps({'status':'passed','live_acceptance':False,'browser':browser.version,'runs':report}))
        finally:browser.close()
