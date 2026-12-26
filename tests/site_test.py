"""
Проверки сайта в настоящих браузерах: нажимает всё, что нажимается.
Заявки никуда не уходят, ответы сервера подставные.

Запуск из корня проекта (нужен Python с playwright и его браузерами):
  python tests/site_test.py              все браузеры сразу
  python tests/site_test.py safari-phone один браузер
  python tests/site_test.py chrome опрос  одна проверка, по части названия
"""
import functools, http.server, os, random, re, subprocess, sys, threading, time, traceback
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent.parent / 'site'
SETS = {
    'chrome': ('chromium', dict(viewport=dict(width=1280, height=800))),
    'chrome-phone': ('chromium', dict(viewport=dict(width=375, height=740), has_touch=True, is_mobile=True)),
    'safari-phone': ('webkit', dict(viewport=dict(width=390, height=760), has_touch=True, is_mobile=True)),
}
SLUGS = ['frezernaya-obrabotka', 'tokarnaya-obrabotka', 'lazernaya-rezka', 'gibka-metalla', 'shlifovka', 'partnery']
OK = (200, 'application/json', '{"ok":true,"number":7}')
MAIL = (502, 'application/json', '{"ok":false,"error":"Заявка не отправилась. Попробуйте ещё раз или позвоните: +7 (937) 225-84-27.","field":""}')
TESTS = []
def test(fn): TESTS.append(fn); return fn


class Quiet(http.server.SimpleHTTPRequestHandler):
    extensions_map = {**http.server.SimpleHTTPRequestHandler.extensions_map, '.woff2': 'font/woff2'}
    def log_message(self, *a): pass
    def do_GET(self):  # главная с включёнными формами; /index.html отдаётся как есть
        if self.path != '/': return super().do_GET()
        data = (ROOT / 'index.html').read_text('utf-8').replace('<body class="bez-form">', '<body>').encode()
        self.send_response(200); self.send_header('Content-Type', 'text/html; charset=utf-8'); self.send_header('Content-Length', str(len(data))); self.end_headers(); self.wfile.write(data)


class Server(http.server.ThreadingHTTPServer):
    def handle_error(self, *a): pass  # браузер сам обрывает загрузку видео


class Site:
    """Страница вместе с тем, что с ней произошло: ошибки, чужие адреса, отправленные заявки."""
    def __init__(self, browser, options, base):
        self.browser, self.options, self.base = browser, options, base
        self.phone, self.ctxs = options.get('is_mobile', False), []

    def open(self, path='', answer=OK, delay=0, **extra):
        ctx = self.browser.new_context(**{**self.options, **extra}); self.ctxs.append(ctx)
        p = ctx.new_page(); p.set_default_timeout(20000)
        self.errors, self.foreign, self.sent, self.answer = [], [], [], answer
        p.on('pageerror', lambda e: self.errors.append(str(e)))
        p.on('request', lambda r: None if r.url.startswith((self.base, 'data:', 'blob:')) else self.foreign.append(r.url))
        def reply(route):
            self.sent.append(route.request.post_data_buffer or b'')
            if delay: time.sleep(delay)
            if self.answer is None: return route.abort()
            status, kind, body = self.answer
            route.fulfill(status=status, content_type=kind + '; charset=utf-8', body=body)
        p.route('**/zayavka.php', reply)
        p.route('**/*.mp4', lambda r: r.abort())  # 30 МБ на каждую вкладку ни к чему
        p.goto(self.base + path); p.wait_for_timeout(150)
        return p

    def close(self):
        for c in self.ctxs: c.close()
        self.ctxs = []


def still(p, sel):
    """Ждёт, пока блок перестанет двигаться, и возвращает его отступ от верха экрана."""
    last, same = None, 0
    for _ in range(80):
        now = p.evaluate('s=>document.querySelector(s).getBoundingClientRect().top', sel)
        same = same + 1 if last is not None and abs(now - last) < .5 else 0
        if same >= 4: return now
        last = now; p.wait_for_timeout(50)
    raise AssertionError('не остановился: ' + sel)

def landed(p, sel):
    for _ in range(4):  # на занятом компьютере прокрутка начинается не сразу
        top = still(p, sel); at_end = p.evaluate('innerHeight+scrollY>=document.documentElement.scrollHeight-3')
        if -3 <= top <= 130 or at_end and top < p.viewport_size['height']: return
        p.wait_for_timeout(400)
    raise AssertionError(f'{sel}: остановились на {top}')

def no_overflow(p, where=''):
    w = p.evaluate('[document.documentElement.scrollWidth, innerWidth]')
    assert w[0] <= w[1], f'страница шире экрана {where}: {w}'

def walk(p):
    p.evaluate('''async()=>{document.documentElement.style.scrollBehavior='auto';
      for(let y=0;y<document.documentElement.scrollHeight;y+=innerHeight*.6){scrollTo(0,y);await new Promise(r=>setTimeout(r,60))}}''')
    # Блок, мимо которого проскочили, обязан появиться, когда до него дойдут.
    for _ in range(60):
        if not p.locator('main:not([hidden]) .rise').count(): return
        p.evaluate("document.querySelector('main:not([hidden]) .rise')?.scrollIntoView({block:'center'})"); p.wait_for_timeout(250)

def trace(p, sel, action):
    """Нажимает и возвращает высоту блока в начале, на середине анимации и в конце. От скорости компьютера не зависит."""
    return p.evaluate('''async([sel,act])=>{const e=document.querySelector(sel),from=e.offsetHeight;document.querySelector(act).click();
      const a=e.getAnimations().find(a=>a.effect.getKeyframes().some(k=>'height' in k)); if(!a)return [from,from,e.offsetHeight];
      a.pause();a.currentTime=a.effect.getComputedTiming().duration*.3;const mid=e.offsetHeight;a.finish();await a.finished;
      for(let i=0;i<100&&e.style.overflow;i++)await new Promise(r=>setTimeout(r,20));return [from,mid,e.offsetHeight]}''', [sel, action])

def smooth(h, what):
    lo, hi = sorted((h[0], h[-1])); between = {x for x in h if lo < x < hi}
    assert hi - lo > 10 and len(between) >= 1, f'{what}: рывком, {h[0]} → {h[-1]}, промежуточных {len(between)}'

def fill_order(p):
    p.fill('#oname', 'Мария'); p.fill('#ophone', ''); p.locator('#ophone').press_sequentially('89371112233'); p.locator('#ophone').blur()
    p.fill('#ocompany', 'ООО «Тест»'); p.fill('#omsg', 'Сталь 45'); p.check('#oagree')


@test
def страница_загружается_целиком(s):
    p = s.open(); walk(p)
    assert not s.foreign, s.foreign
    bad = p.evaluate("[...document.images].filter(i=>i.offsetParent&&!(i.complete&&i.naturalWidth)).map(i=>i.src)"); assert not bad, bad
    assert p.locator('.rise').count() == 0, 'блоки не появились после прокрутки'
    fonts = p.evaluate("[...new Set([...document.fonts].filter(f=>f.status==='loaded').map(f=>f.family.replace(/\"/g,'')))].sort()"); assert fonts == ['Manrope', 'Unbounded'], fonts
    no_overflow(p)

@test
def все_ссылки_ведут_куда_надо(s):
    p = s.open()
    links = p.evaluate("[...document.querySelectorAll('a')].map(a=>a.getAttribute('href'))"); assert len(links) > 10
    for h in set(links):
        if h.startswith('#'): assert h[1:] in SLUGS or h == '#top' or p.evaluate('i=>!!document.getElementById(i)', h[1:]), 'нет раздела ' + h
        elif not h.startswith(('tel:', 'mailto:')): assert (ROOT / h).is_file(), 'нет файла ' + h

@test
def ссылки_на_разделы_прокручивают(s):
    p = s.open(); n = p.locator('#home a[href^="#"], #navlinks a, .nav .right a, .mbar a[href^="#"]').count(); went = 0
    for i in range(n):
        p.evaluate("scrollTo({top:0,behavior:'instant'})")
        a = p.locator('#home a[href^="#"], #navlinks a, .nav .right a, .mbar a[href^="#"]').nth(i)
        if not a.is_visible(): continue
        a.click(); landed(p, a.get_attribute('href')); went += 1
    assert went >= 3, went

@test
def мобильное_меню(s):
    if not s.phone: return
    p = s.open(); smooth(trace(p, '#mmenu', '#burger'), 'меню открывается')
    smooth(trace(p, '#mmenu', '#burger'), 'меню закрывается'); assert p.locator('#mmenu').is_hidden()
    for i in range(p.locator('#mmenu a').count()):
        p.click('#burger'); p.wait_for_timeout(550); a = p.locator('#mmenu a').nth(i); h = a.get_attribute('href')
        a.click(); landed(p, h); p.wait_for_timeout(100); assert p.locator('#mmenu').is_hidden(), 'меню осталось открытым'
        assert p.get_attribute('#burger', 'aria-expanded') == 'false'

@test
def частые_вопросы(s):
    p = s.open(); p.evaluate("document.querySelector('#faq').scrollIntoView({behavior:'instant'})"); p.wait_for_timeout(900)
    for i in range(1, p.locator('#faq details').count() + 1):
        d = f'#faq details:nth-of-type({i})'; was = p.evaluate('s=>document.querySelector(s).open', d)
        for step in range(2):
            smooth(trace(p, d, d + ' summary'), f'вопрос {i}'); was = not was
            assert p.evaluate('s=>document.querySelector(s).open', d) == was
    q = p.locator('#faq summary').nth(2); q.focus(); p.keyboard.press('Enter'); p.wait_for_timeout(600)
    assert p.locator('#faq details p').nth(2).is_visible(), 'с клавиатуры не открылся'
    for _ in range(5): q.click(delay=0)
    p.wait_for_timeout(700); assert p.evaluate("(()=>{const d=document.querySelectorAll('#faq details')[2];return !d.open&&!d.className&&!d.style.overflow})()"), 'быстрые нажатия сломали вопрос'

@test
def страницы_услуг(s):
    p = s.open()
    for i, slug in enumerate(SLUGS):
        card = p.locator('.svc').nth(i); name = card.get_attribute('data-svc'); card.click(); p.wait_for_timeout(450)
        assert p.url.endswith('#' + slug) and name in p.title(), (p.url, p.title())
        assert p.evaluate('scrollY') < 2 and p.locator('#home').is_hidden(); no_overflow(p, slug)
        sm = p.locator('#svcpage summary').nth(1); sm.click(); p.wait_for_timeout(600); assert p.locator('#svcpage details p').nth(1).is_visible()
        p.locator('#svcpage .other a').first.click(); p.wait_for_timeout(300); p.go_back(); p.wait_for_timeout(300); assert name in p.title()
        for k in range(2):
            p.locator('#svcpage [data-order]').nth(k).click(); landed(p, '#order'); assert p.input_value('#osvc') == name
            if not k: p.go_back(); p.wait_for_timeout(300)
        p.go_back(); p.wait_for_timeout(200); p.locator('.crumbs a').nth(1).click(); landed(p, '#services')
    p.goto(s.base + '#shlifovka'); p.reload(); assert 'Шлифовка' in p.title(), 'прямая ссылка не открылась'
    walk(p); assert p.locator('#svcpage .rise').count() == 0

@test
def телефон(s):
    p = s.open(); f = p.locator('#ophone')
    for typed, shown in [('89371112233', '+7 (937) 111-22-33'), ('9371112233', '+7 (937) 111-22-33'), ('8452 25-84-27', '+7 (845) 225-84-27'), ('+8 937 111 22 33', '+7 (937) 111-22-33'),
                         ('+375 29 123-45-67', '+375291234567'), ('+86 138 0013 8000', '+8613800138000'), ('+84 912 345 678', '+84912345678'), ('\u202a+375291234567\u202c', '+375291234567'), ('8937111223', '8937111223')]:
        f.fill(''); f.press_sequentially(typed); f.blur(); assert f.input_value() == shown, (typed, f.input_value())
    f.fill('+7 (936) 225-84-27'); f.evaluate('e=>e.setSelectionRange(7,7)'); f.press('Backspace'); f.press_sequentially('7'); f.blur()
    assert f.input_value() == '+7 (937) 225-84-27', 'правка в середине: ' + f.input_value()
    f.press('End')
    for _ in range(20): f.press('Backspace')
    assert f.input_value() == '', 'не стирается: ' + f.input_value()

@test
def исправленная_заявка_уходит_как_новая(s):
    p = s.open(answer=None); fill_order(p); btn = p.locator('#orderForm [type=submit]'); box = p.locator('#orderForm .formerr')
    btn.click(); box.wait_for(); p.wait_for_timeout(150); p.fill('#ophone', '+7 (927) 100-20-30'); s.answer = OK; btn.click(); p.wait_for_selector('#done')
    if s.sent[0]: a, b = [re.search(rb'name="uid"\r\n\r\n(\w+)', x)[1] for x in s.sent]; assert a != b, 'сервер примет её за повтор'

@test
def ошибки_формы(s):
    p = s.open(answer=MAIL); btn = p.locator('#orderForm [type=submit]'); box = p.locator('#orderForm .formerr')
    btn.click(); assert p.locator('#phoneErr').is_visible() and p.evaluate('document.activeElement.id') == 'ophone'
    p.fill('#ophone', '+7 (937) 111'); btn.click(); assert p.locator('#phoneErr').is_visible()
    p.fill('#ophone', '+7 (937) 111-22-33'); assert p.locator('#phoneErr').is_hidden()
    btn.click(); assert 'согласие' in box.inner_text() and not s.sent
    fill_order(p)
    for answer, words in [(MAIL, '225-84-27'), ((500, 'text/html', '<h1>x</h1>'), 'Проверьте интернет'), (None, 'Проверьте интернет')]:
        s.answer = answer; btn.click(); box.wait_for(); p.wait_for_timeout(150)
        assert words in box.inner_text(), box.inner_text()
        assert btn.is_enabled() and btn.inner_text() == 'Отправить заявку' and p.locator('#done').is_hidden() and p.input_value('#omsg') == 'Сталь 45'
    uids = {re.search(rb'name="uid"\r\n\r\n(\w+)', b)[1] for b in s.sent if b}; assert len(uids) <= 1, 'повтор должен идти с тем же ключом'

@test
def заявка_отправляется(s):
    p = s.open(delay=.4); fill_order(p); p.set_input_files('#ofile', dict(name='Вал №12.STEP', mimeType='application/octet-stream', buffer=b'ISO-10303'))
    assert p.inner_text('#fileName') == 'Вал №12.STEP'
    btn = p.locator('#orderForm [type=submit]'); btn.dblclick(force=True)
    p.wait_for_function("document.querySelector('#orderForm .btn').classList.contains('sent')"); assert btn.inner_text().strip() == 'Отправлено'
    p.wait_for_selector('#done'); top = still(p, '#done'); assert len(s.sent) == 1, 'ушло дважды'
    text = p.inner_text('#done'); assert all(x in text for x in ['Ваша заявка отправлена', 'Заявка № 7', 'Мария, спасибо']), text
    assert 0 <= top < p.viewport_size['height'] - 200, 'ответ не на экране'
    p.wait_for_timeout(900); assert p.evaluate("getComputedStyle(document.querySelector('#done .check path')).strokeDashoffset") in ('0', '0px')
    body = s.sent[0].decode('utf8', 'replace')
    if body: assert all(x in body for x in ['+7 (937) 111-22-33', 'ООО «Тест»', 'name="consent"']), body[:600]
    p.click('#again'); p.wait_for_timeout(600); assert p.locator('#orderForm').is_visible() and p.input_value('#ophone') == '' and 'Выберите' in p.inner_text('#fileName') and not p.is_checked('#oagree')

@test
def файлы(s):
    p = s.open(); err = p.locator('#fileErr')
    p.set_input_files('#ofile', dict(name='a.exe', mimeType='x/y', buffer=b'MZ')); assert 'Подходят файлы' in err.inner_text()
    p.evaluate("(()=>{const d=new DataTransfer(),f=document.querySelector('#ofile');d.items.add(new File([new Uint8Array(15*1048576+1)],'a.pdf'));f.files=d.files;f.dispatchEvent(new Event('change'))})()"); assert 'больше 15 МБ' in err.inner_text()
    assert p.evaluate("document.querySelector('#ofile').files.length") == 0
    long = 'Очень' * 40 + '.dxf'; p.set_input_files('#ofile', dict(name=long, mimeType='x/y', buffer=b'0')); assert err.is_hidden(); no_overflow(p, 'длинное имя файла')

@test
def опрос(s):
    p = s.open(answer=MAIL)
    for i in range(4):
        assert p.inner_text('#qStep') == f'Шаг {i + 1} из 5'; p.locator('.q-opt').nth(i % 4).dblclick(force=True); p.wait_for_timeout(650)
    assert p.inner_text('#qStep') == 'Шаг 5 из 5' and p.locator('#qSum span').count() == 4
    p.click('#qBack'); p.wait_for_timeout(450); assert p.locator('.q-opt[aria-pressed=true]').count() == 1; p.locator('.q-opt').nth(0).click(); p.wait_for_timeout(650)
    btn = p.locator('#qContact [type=submit]'); btn.click(); assert p.locator('#qErr').is_visible()
    p.fill('#qname', 'Олег'); p.fill('#qphone', '+7 (937) 111-22-33'); p.locator('#qMethod button').nth(1).click(); p.check('#qagree')
    btn.click(); p.locator('#qContact .formerr').wait_for(); p.wait_for_timeout(150); s.answer = OK; btn.click(); p.evaluate("document.querySelector('#qBack').click()"); p.wait_for_selector('#qDone'); assert p.locator('#qQuestion').is_hidden()
    assert 'Ваша заявка отправлена' in p.inner_text('#qDone') and 'Заявка № 7' in p.inner_text('#qDone')
    assert b'WhatsApp' in s.sent[-1] or not s.sent[-1]
    p.click('#qAgain'); p.wait_for_timeout(500); assert p.inner_text('#qStep') == 'Шаг 1 из 5' and p.locator('.q-opt').count() == 4

@test
def кнопки_копирования_и_видео(s):
    p = s.open()
    for i in range(p.locator('.copy').count()): p.locator('.copy').nth(i).click(); p.wait_for_timeout(100)
    v = p.locator('video'); assert v.get_attribute('controls') is not None
    assert (ROOT / 'video/ceh.mp4').is_file(); poster = v.get_attribute('poster'); assert not poster or (ROOT / poster).is_file()

@test
def политика_и_согласие(s):
    p = s.open()
    for sel in ['label[for=oagree] a', '#orderForm .legal a']:
        with p.context.expect_page() as new: p.locator(sel).click()
        new.value.wait_for_load_state(); assert new.value.locator('h1').is_visible(); new.value.close()
    assert not p.is_checked('#oagree'), 'ссылка не должна ставить согласие'
    for page in ['politika.html', 'soglasie.html']:
        p.goto(s.base + page); no_overflow(p, page); p.locator('header a').first.click(); p.wait_for_selector('.hero')

@test
def любая_ширина_экрана(s):
    p = s.open()
    for w in [320, 360, 414, 600, 768, 1000, 1001, 1180, 1920]:
        p.set_viewport_size(dict(width=w, height=800))
        for h in ['', *SLUGS]: p.evaluate('h=>{location.hash=h}', h); p.wait_for_timeout(40); no_overflow(p, f'{w} {h}')

@test
def без_анимаций_и_без_скриптов(s):
    p = s.open(reduced_motion='reduce'); assert p.locator('.rise').count() == 0
    p.locator('#faq summary').nth(1).click(); assert p.locator('#faq details p').nth(1).is_visible()
    fill_order(p); p.click('#orderForm [type=submit]'); p.wait_for_selector('#done')
    if s.phone: p.click('#burger'); assert p.locator('#mmenu').is_visible(); p.click('#burger'); assert p.locator('#mmenu').is_hidden()
    p = s.open(java_script_enabled=False); assert p.locator('#orderForm [type=submit]').is_visible() and p.locator('#services h2').is_visible()

@test
def формы_выключены(s):
    if 'class="bez-form"' not in (ROOT / 'index.html').read_text('utf-8'): return
    p = s.open('index.html')
    for sel in ['form', '#quiz', '[href="#quiz"]', '.s-formoy', 'input']: assert not p.locator(sel).filter(visible=True).count(), 'видно ' + sel
    p.locator('.hero .btn').first.click(); landed(p, '#order')
    assert p.locator('#order a[href^="mailto:lotos-2010@list.ru"]').is_visible() and p.locator('#order a[href^="tel:"]').is_visible()
    p.locator('.svc').first.click(); p.wait_for_timeout(500); assert not p.locator('[href="#quiz"]').filter(visible=True).count()
    p.locator('#svcpage [data-order]').first.click(); landed(p, '#order'); walk(p); no_overflow(p)
    p.evaluate("document.querySelector('#formBox').scrollIntoView({block:'center'})"); p.wait_for_timeout(300)
    if os.environ.get('SHOT'): p.screenshot(path=os.environ['SHOT'])

@test
def случайные_нажатия(s):
    p = s.open(); rnd = random.Random(2010); sel = 'button:visible, summary:visible, a[href^="#"]:visible, label.drop:visible, input[type=checkbox]:visible'
    p.on('filechooser', lambda c: None)
    for n in range(70):
        c = p.locator(sel).count()
        try: p.locator(sel).nth(rnd.randrange(c)).click(timeout=700, no_wait_after=True)
        except Exception as e:
            if 'Timeout' not in str(e): raise
        if n % 7 == 0: p.keyboard.press('Escape')
    p.wait_for_timeout(900); no_overflow(p, 'после случайных нажатий')
    assert p.locator('#home').is_visible() != p.locator('#svcpage').is_visible()
    left = p.evaluate("[...document.querySelectorAll('details,.quiz,#formBox')].filter(e=>e.style.overflow||e.classList.contains('closing')).length"); assert not left, left


def launch(pw, engine):
    try: return getattr(pw, engine).launch()
    except Exception:  # нужной версии нет: берём ту, что установлена
        found = sorted(Path(os.environ.get('LOCALAPPDATA', ''), 'ms-playwright').glob(engine + '-*/**/Playwright.exe'))
        if not found: raise
        return getattr(pw, engine).launch(executable_path=str(found[-1]))


def run(name, only=''):
    handler = functools.partial(Quiet, directory=str(ROOT)); server = Server(('127.0.0.1', 0), handler)
    threading.Thread(target=server.serve_forever, daemon=True).start(); failed = 0
    engine, options = SETS[name]
    with sync_playwright() as pw:
        browser = launch(pw, engine); site = Site(browser, options, f'http://127.0.0.1:{server.server_port}/')
        tests = [f for f in TESTS if only in f.__name__.replace('_', ' ')]
        for fn in tests:
            t = time.time()
            try:
                fn(site); assert not site.errors, f'ошибки скрипта: {site.errors}'; mark = 'ok  '
            except Exception as e:
                failed += 1; mark = 'СБОЙ'; line = [x for x in traceback.extract_tb(e.__traceback__) if x.filename == __file__][-1].lineno
                print(f'     строка {line}: {str(e)[:500] or type(e).__name__}')
            print(f'{mark} {name}: {fn.__name__.replace("_", " ")} ({time.time() - t:.1f} с)', flush=True); site.close()
        browser.close()
    print(f'{name}: проверок {len(tests)}, сбоев {failed}'); return failed


if __name__ == '__main__':
    sys.stdout.reconfigure(encoding='utf-8')
    if len(sys.argv) > 1: sys.exit(bool(run(*sys.argv[1:3])))
    jobs = [subprocess.Popen([sys.executable, __file__, n], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, env={**os.environ, 'PYTHONIOENCODING': 'utf-8'}) for n in SETS]
    for j in jobs: print(j.communicate()[0].decode('utf-8', 'replace'))
    sys.exit(any(j.returncode for j in jobs))
