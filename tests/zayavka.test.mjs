/*
 * Проверки приёма заявок. Настоящий PHP, почта и Telegram подменены локальными заглушками.
 *
 * Запуск из корня проекта (нужен PHP 7.4+ с mbstring и curl):
 *   PHP=путь/к/php node --test tests/zayavka.test.mjs
 */
import { test, before, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import net from 'node:net';
import http from 'node:http';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PHP = process.env.PHP || 'php';
const FIRST_PORT = Number(process.env.FIRST_PORT || 8771);
const PORTS = [0, 1, 2, 3].map(i => FIRST_PORT + i);
const SMTP_PORT = FIRST_PORT + 4, TG_PORT = FIRST_PORT + 5;
const box = fs.mkdtempSync(path.join(os.tmpdir(), 'lead-'));
const store = path.join(box, 'zayavki');
const php = str => "'" + str.replace(/\\/g, '/').replace(/'/g, "\\'") + "'";
const sha = data => createHash('sha256').update(data).digest('hex');

const PASSWORD = 'секрет-42';
let mails = [], notes = [], smtpMode = 'ok', tgMode = 'ok', log = '';
const servers = [];

function config(extra = '') {
  fs.writeFileSync(path.join(box, 'config.php'), `<?php return [
    'mail_to' => ['lotos@example.test'], 'mail_from' => 'zayavki@example.test', 'mail_from_name' => 'Сайт ЛОТОС-2010',
    'smtp' => 'tcp://127.0.0.1:${SMTP_PORT}', 'smtp_password' => '${PASSWORD}',
    'tg_api' => 'http://127.0.0.1:${TG_PORT}', 'tg_token' => 'TOKEN', 'tg_chat_id' => '42', 'phone' => '+7 (937) 225-84-27', ${extra}];`);
}

before(async () => {
  fs.writeFileSync(path.join(box, 'lead.php'), `<?php require ${php(path.join(ROOT, 'private', 'lead.php'))};`);
  servers.push(net.createServer(socket => {
    let inData = false, chunks = [], buffer = '', auth = 0, mail = { rcpt: [] };
    socket.on('error', () => {});
    socket.write('220 test\r\n');
    socket.on('data', chunk => {
      const piece = chunk.toString('latin1');
      if (inData) {
        chunks.push(piece);
        if (!chunks.slice(-3).join('').endsWith('\r\n.\r\n')) return;
        mail.raw = chunks.join('').slice(0, -5); chunks = []; inData = false;
        mails.push(mail); mail = { rcpt: [] }; socket.write('250 ok\r\n');
        return;
      }
      buffer += piece;
      let at;
      while (!inData && (at = buffer.indexOf('\r\n')) >= 0) {
        const line = buffer.slice(0, at); buffer = buffer.slice(at + 2);
        if (auth === 1) { mail.login = Buffer.from(line, 'base64').toString(); auth = 2; socket.write('334 UGFzc3dvcmQ6\r\n'); }
        else if (auth === 2) {
          auth = 0; mail.password = Buffer.from(line, 'base64').toString();
          socket.write(mail.password === PASSWORD && smtpMode !== 'badpass' ? '235 ok\r\n' : '535 wrong password\r\n');
        } else if (/^EHLO/i.test(line)) socket.write('250-test\r\n250-SIZE 36700160\r\n250 AUTH LOGIN PLAIN\r\n');
        else if (/^AUTH LOGIN/i.test(line)) { auth = 1; socket.write('334 VXNlcm5hbWU6\r\n'); }
        else if (/^MAIL/i.test(line)) { mail.from = line; socket.write(smtpMode === 'reject' ? '550 no\r\n' : '250 ok\r\n'); }
        else if (/^RCPT/i.test(line)) { mail.rcpt.push(line); socket.write('250 ok\r\n'); }
        else if (/^DATA/i.test(line)) { inData = true; socket.write('354 go\r\n'); }
        else if (/^QUIT/i.test(line)) socket.end('221 bye\r\n');
        else socket.write('250 ok\r\n');
      }
    });
  }).listen(SMTP_PORT, '127.0.0.1'));
  servers.push(http.createServer((req, res) => {
    const parts = [];
    req.on('data', d => parts.push(d)).on('end', () => {
      const body = Buffer.concat(parts).toString('utf8');
      const field = name => (body.match(new RegExp(`name="${name}"\\r\\n(?:[^\\r]+\\r\\n)*\\r\\n([\\s\\S]*?)\\r\\n--`)) || [])[1];
      notes.push({ url: req.url, chat: field('chat_id'), text: field('text') });
      setTimeout(() => res.end(JSON.stringify({ ok: tgMode !== 'refuse' })), tgMode === 'slow' ? 9000 : 0);
    });
  }).listen(TG_PORT, '127.0.0.1'));

  const dir = path.dirname(PHP);
  const ini = {
    extension_dir: path.join(dir, 'ext'), extension: null, SMTP: '127.0.0.1', smtp_port: SMTP_PORT, sendmail_from: 'zayavki@example.test',
    upload_max_filesize: '2M', output_buffering: '4096', post_max_size: '3M', memory_limit: '128M', error_reporting: '-1', display_errors: '1', log_errors: '1',
  };
  const args = Object.entries(ini).filter(([, v]) => v !== null).flatMap(([k, v]) => ['-d', `${k}=${v}`]).concat('-d', 'extension=mbstring', '-d', 'extension=curl');
  for (const port of PORTS) {
    const child = spawn(PHP, [...args, '-S', `127.0.0.1:${port}`, '-t', path.join(ROOT, 'site')], { env: { ...process.env, LEAD_PRIVATE: box } });
    child.stderr.on('data', d => { log += d; });
    child.stdout.on('data', d => { log += d; });
    child.on('error', e => { log += e.message; });
    servers.push({ close: () => child.kill() });
  }
  for (const port of PORTS) {
    for (let i = 0; ; i++) {
      try { await fetch(`http://127.0.0.1:${port}/zayavka.php`); break; } catch (e) {
        if (i > 50) throw new Error('PHP не запустился: ' + log);
        await new Promise(r => setTimeout(r, 100));
      }
    }
  }
});

after(() => {
  servers.forEach(s => s.close());
  fs.rmSync(box, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
});

beforeEach(() => {
  mails = []; notes = []; smtpMode = 'ok'; tgMode = 'ok'; log = '';
  fs.rmSync(path.join(box, 'oshibki.log'), { force: true });
  fs.rmSync(store, { recursive: true, force: true });
  config();
});

const good = { type: 'order', name: 'Иван', phone: '+7 (937) 225-84-27', company: 'ООО «Тест»', service: 'Фрезерная обработка', comment: 'Сталь 45,\n10 штук', consent: '1' };

async function send(fields = {}, { file, headers = {}, port = PORTS[0], method = 'POST' } = {}) {
  const form = new FormData();
  for (const [key, value] of Object.entries({ ...good, ...fields })) {
    if (value === null) continue;
    (Array.isArray(value) ? value : [value]).forEach(v => form.append(Array.isArray(value) ? key + '[]' : key, v));
  }
  if (file) form.append('file', new Blob([file.data]), file.name);
  const res = await fetch(`http://127.0.0.1:${port}/zayavka.php`, { method, body: method === 'POST' ? form : undefined, headers: { Accept: 'application/json', ...headers } });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch { /* ответ страницей */ }
  return { status: res.status, json, text };
}

const words = s => s.replace(/\?=\s+=\?/g, '?==?').replace(/=\?UTF-8\?B\?([^?]*)\?=/g, (_, b) => Buffer.from(b, 'base64').toString('latin1'));
const decode = s => Buffer.from(words(s), 'latin1').toString('utf8');
function parse(mail) {
  const [head] = mail.raw.split('\r\n\r\n', 1);
  const header = name => decode((head.match(new RegExp(`^${name}: (.*(?:\\r\\n[ \\t].*)*)`, 'mi')) || [])[1] || '');
  const parts = {};
  for (const m of mail.raw.matchAll(/Content-Type: (text\/plain|text\/html|application\/octet-stream)[^\r]*\r\n([\s\S]*?)\r\n\r\n([A-Za-z0-9+/=\r\n]*)/g)) {
    parts[m[1]] = { head: m[0].slice(0, m[0].indexOf('\r\n\r\n')), data: Buffer.from(m[3], 'base64') };
  }
  return { head, header, text: parts['text/plain']?.data.toString('utf8'), html: parts['text/html']?.data.toString('utf8'), file: parts['application/octet-stream'] };
}
const journal = () => fs.readdirSync(store).filter(f => f.endsWith('.jsonl')).flatMap(f => fs.readFileSync(path.join(store, f), 'utf8').trim().split('\n').map(l => JSON.parse(l)));
const until = async (check, ms = 3000) => { for (let i = 0; i < ms / 50 && !check(); i++) await new Promise(r => setTimeout(r, 50)); };
const errors = () => { try { return fs.readFileSync(path.join(box, 'oshibki.log'), 'utf8'); } catch { return ''; } };
const clean = () => { log += errors(); assert.doesNotMatch(log, /Warning|Notice|Deprecated|Fatal|Parse error|Uncaught/, log); };

test('заявка без файла: письмо и уведомление без личных данных', async () => {
  const { status, json } = await send();
  assert.deepEqual([status, json], [200, { ok: true, number: 1 }]);
  assert.equal(mails.length, 1);
  const mail = parse(mails[0]);
  assert.equal(mail.header('Subject'), 'Заявка № 1: Фрезерная обработка');
  assert.equal(mail.header('From'), 'Сайт ЛОТОС-2010 <zayavki@example.test>');
  assert.equal(mail.header('To'), 'lotos@example.test');
  assert.equal(mails[0].login, 'zayavki@example.test', 'письмо ушло через ящик');
  assert.match(mails[0].from, /<zayavki@example\.test>/);
  for (const part of ['Имя: Иван', 'Телефон: +7 (937) 225-84-27', 'Компания: ООО «Тест»', 'Комментарий: Сталь 45,\n10 штук']) assert.ok(mail.text.includes(part), part);
  assert.ok(mail.html.includes('href="tel:+79372258427"'));
  const consent = fs.readFileSync(path.join(ROOT, 'private', 'lead.php'), 'utf8').match(/LEAD_CONSENT = '([\d.]+)'/)[1];
  assert.ok(mail.text.includes('Согласие на обработку данных отмечено, редакция от ' + consent));
  const months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
  const [day, month, year] = consent.split('.');
  assert.ok(fs.readFileSync(path.join(ROOT, 'site', 'soglasie.html'), 'utf8').includes(`Редакция от ${+day} ${months[month - 1]} ${year} года`), 'дата согласия в коде и на странице одна');
  assert.equal(mail.file, undefined);
  await until(() => notes.length);
  assert.equal(notes[0].url, '/botTOKEN/sendMessage');
  assert.equal(notes[0].chat, '42');
  assert.match(notes[0].text, /^Новая заявка с сайта\n/);
  assert.doesNotMatch(notes[0].text, /Иван|937|Сталь|№/);
  clean();
});

test('чертёж с русским именем доходит без изменений', async () => {
  const data = randomBytes(300_001);
  const { json } = await send({}, { file: { name: 'Кронштейн № 12 (сталь).DXF', data } });
  assert.equal(json.ok, true);
  const mail = parse(mails[0]);
  assert.equal(sha(mail.file.data), sha(data));
  assert.ok(decode(mail.file.head).includes('filename="Кронштейн № 12 (сталь).dxf"'));
  assert.ok(mail.file.head.includes("filename*=UTF-8''" + encodeURIComponent('Кронштейн № 12 (сталь).dxf').replace(/[()]/g, c => '%' + c.charCodeAt(0).toString(16))));
  assert.ok(mail.text.includes('Чертёж: Кронштейн № 12 (сталь).dxf (293 КБ)'));
  await until(() => notes.length);
  assert.match(notes[0].text, /есть чертёж/);
  const kept = fs.readdirSync(path.join(store, 'files'));
  assert.equal(kept.length, 1);
  assert.match(kept[0], /^1-[a-f0-9]{12}\.dxf$/);
  clean();
});

test('чертёж на пределе размера проходит, больше предела нет', async () => {
  // Предел в 1 МБ вместо 15: тестовый сервер PHP принимает большие файлы очень медленно.
  config("'max_file_mb' => 1,");
  const limit = 1024 * 1024;
  const data = randomBytes(limit);
  assert.equal((await send({}, { file: { name: 'a.step', data } })).json.ok, true);
  assert.equal(sha(parse(mails[0]).file.data), sha(data));
  for (const size of [limit + 1, 2.5 * limit, 3.5 * limit]) {
    const { status, json } = await send({}, { file: { name: 'a.step', data: Buffer.alloc(size, 65) } });
    assert.deepEqual([status, json?.field], [413, 'file'], String(size));
    assert.match(json.error, /больше 1 МБ/);
  }
  assert.equal(mails.length, 1);
});

test('посторонние файлы не принимаются', async () => {
  const dxf = Buffer.from('0\nSECTION');
  for (const [name, data] of [['a.exe', dxf], ['a.php', dxf], ['a.dxf.php', dxf], ['a', dxf], ['.htaccess', dxf], ['a.dxf', Buffer.from('MZ\x90\0')], ['a.pdf', Buffer.alloc(0)]]) {
    const { status, json } = await send({}, { file: { name, data } });
    assert.deepEqual([status, json.ok, json.field], [422, false, 'file'], name);
  }
  assert.equal(mails.length, 0);
  clean();
});

test('телефоны', async () => {
  const cases = {
    '8 (8452) 25-84-27': '+7 (845) 225-84-27', '9372258427': '+7 (937) 225-84-27', '+9372258427': '+7 (937) 225-84-27',
    '+375 29 123-45-67': '+375291234567', '+998901234567': '+998901234567', '+84 912 345 678': '+84912345678', '+86 138 0013 8000': '+8613800138000', '8452 25-84-27': '+7 (845) 225-84-27', '8937225842': null,
    '': null, '12345': null, '+7 937 225 84 2': null, '893722584277': null, '+12': null, 'телефон': null,
  };
  let i = 0;
  for (const [phone, expected] of Object.entries(cases)) {
    const { status, json } = await send({ phone }, { headers: { 'X-Forwarded-For': `8.8.8.${++i}` } });
    if (expected === null) assert.deepEqual([status, json.field], [422, 'phone'], phone);
    else { assert.equal(json.ok, true, phone); assert.ok(parse(mails.at(-1)).text.includes('Телефон: ' + expected), phone); }
  }
});

test('без согласия заявку не принимаем', async () => {
  for (const consent of [null, '', '0', 'on']) {
    const { status, json } = await send({ consent });
    assert.deepEqual([status, json.field], [422, 'consent']);
  }
  assert.equal(mails.length, 0);
});

test('опрос: ответы попадают в письмо', async () => {
  const { json } = await send({ type: 'quiz', company: null, service: null, comment: null, contact: 'Telegram', question: ['Что нужно изготовить?', 'Сколько штук нужно?'], answer: ['Корпусные детали', '10–100 шт.'] });
  assert.equal(json.ok, true);
  const mail = parse(mails[0]);
  assert.equal(mail.header('Subject'), 'Заявка № 1: опрос на сайте');
  assert.ok(mail.text.includes('Как связаться: Telegram\nЧто нужно изготовить? Корпусные детали\nСколько штук нужно? 10–100 шт.'));
  clean();
});

test('скрытое поле заполнено: письмо с пометкой, а поток спама не мешает людям', async () => {
  const from = i => ({ headers: { 'X-Forwarded-For': `8.8.${i}.1` } });
  for (let i = 0; i < 65; i++) assert.equal((await send({ homepage: 'http://spam.test' }, from(i))).status, 200);
  assert.equal(mails.length, 5, 'не больше пяти писем о спаме в час');
  assert.match(parse(mails[0]).header('Subject'), /^Похоже на спам\. Заявка № 1/);
  assert.equal((await send({}, from(200))).json.number, 6, 'человек отправляет как обычно');
  assert.equal(parse(mails[5]).header('Subject'), 'Заявка № 6: Фрезерная обработка');
  await until(() => notes.length); assert.equal(notes.length, 1, 'о спаме в Telegram не пишем');
});

test('о заявке, которая не дошла, сообщает следующее письмо', async () => {
  smtpMode = 'reject';
  assert.equal((await send({ name: 'Пётр', phone: '+7 (927) 100-20-30' })).status, 502);
  smtpMode = 'ok';
  await send(); await send();
  assert.match(parse(mails[0]).text, /до вас не дошли[\s\S]*Пётр, \+7 \(927\) 100-20-30 \(письмо не ушло\)/);
  assert.ok(parse(mails[0]).html.includes('Пётр'));
  assert.doesNotMatch(parse(mails[1]).text, /Пётр/, 'второй раз не повторяем');
  const same = { headers: { 'X-Forwarded-For': '8.8.8.8' } };
  for (let i = 0; i < 5; i++) await send({}, same);
  assert.equal((await send({ name: 'Лишний' }, same)).status, 429);
  await send({}, { headers: { 'X-Forwarded-For': '8.8.4.4' } });
  assert.match(parse(mails.at(-1)).text, /Лишний, .*слишком много/);
});

test('настройки: адреса одной строкой, битый config.php не выдаёт пароль', async () => {
  config("'mail_to' => 'a@example.test, b@example.test',");
  assert.equal((await send()).json.ok, true);
  assert.equal(mails[0].rcpt.length, 2);
  fs.writeFileSync(path.join(box, 'config.php'), "<?php return ['smtp_password' => 'abc'hvost-parolya'];");
  assert.equal((await send()).status, 500);
  assert.match(errors(), /config\.php не читается/); assert.doesNotMatch(errors(), /hvost/);
});

test('длинное имя файла не делает длинных строк в письме', async () => {
  await send({}, { file: { name: '漢'.repeat(150) + '.pdf', data: Buffer.from('%PDF') } });
  assert.ok(Math.max(...mails[0].raw.split('\r\n').map(l => l.length)) < 998);
  assert.ok(decode(parse(mails[0]).file.head).includes('漢'.repeat(100) + '.pdf'));
});

test('уборка по расписанию удаляет старое без новых заявок', async () => {
  await send({}, { file: { name: 'a.pdf', data: Buffer.from('%PDF') } });
  const old = new Date(Date.now() - 31 * 86400_000), files = path.join(store, 'files');
  for (const f of [...fs.readdirSync(files).map(f => path.join(files, f)), ...fs.readdirSync(store).filter(f => f.endsWith('.jsonl')).map(f => path.join(store, f))]) fs.utimesSync(f, old, old);
  const file = path.join(store, 'state.json'), state = JSON.parse(fs.readFileSync(file)); state.hits[0][0] -= 90000; fs.writeFileSync(file, JSON.stringify(state));
  fs.copyFileSync(path.join(ROOT, 'private', 'ochistka.php'), path.join(box, 'ochistka.php'));
  assert.equal(execFileSync(PHP, ['-d', 'extension_dir=' + path.join(path.dirname(PHP), 'ext'), '-d', 'extension=mbstring', path.join(box, 'ochistka.php')], { encoding: 'utf8' }), '');
  assert.deepEqual([fs.readdirSync(files).length, fs.readdirSync(store).filter(f => f.endsWith('.jsonl')).length], [0, 0]);
  const now = JSON.parse(fs.readFileSync(file)); assert.deepEqual([now.hits.length, now.number], [0, 1]);
});

test('повторная отправка той же заявки не создаёт вторую', async () => {
  const uid = 'a'.repeat(24);
  assert.equal((await send({ uid })).json.number, 1);
  assert.equal((await send({ uid })).json.number, 1);
  assert.equal(mails.length, 1);
});

test('ограничение по частоте: с одного адреса и общее', async () => {
  const from = ip => ({ headers: { 'X-Forwarded-For': ip } });
  for (let i = 0; i < 5; i++) assert.equal((await send({}, from('8.8.8.8'))).status, 200);
  const sixth = await send({}, from('8.8.8.8'));
  assert.equal(sixth.status, 429);
  assert.equal((await send({}, from('8.8.4.4'))).status, 200, 'другой посетитель не страдает');
  for (let i = 0; i < 54; i++) await send({}, from(`9.9.${i}.1`));
  assert.equal((await send({}, from('7.7.7.7'))).status, 429, 'общий предел');
  assert.equal(mails.length, 60);
});

test('почта не работает: посетитель видит телефон, заявка сохранена, разработчик узнаёт', async () => {
  smtpMode = 'reject';
  const { status, json } = await send({ uid: 'b'.repeat(24) });
  assert.equal(status, 502);
  assert.match(json.error, /\+7 \(937\) 225-84-27/);
  assert.deepEqual(journal().map(r => r.event), ['new', 'mail_failed']);
  assert.equal(journal()[0].phone, '+79372258427');
  await until(() => notes.length);
  assert.match(notes[0].text, /Заявка с сайта не ушла на почту/);
  assert.doesNotMatch(notes[0].text, /Иван|937/);
  smtpMode = 'ok';
  assert.equal((await send({ uid: 'b'.repeat(24) })).json.ok, true, 'повтор проходит');
  assert.equal(mails.length, 1);
});

test('ящик не пускает или пароль не вписан: письмо уходит запасным путём', async () => {
  smtpMode = 'badpass';
  assert.equal((await send()).json.ok, true);
  assert.equal(mails.length, 1);
  assert.equal(mails[0].password, undefined, 'второе соединение уже без пароля');
  assert.equal(parse(mails[0]).header('Subject'), 'Заявка № 1: Фрезерная обработка');
  log += errors();
  assert.match(log, /535 wrong password/);
  assert.match(parse(mails[0]).text, /ушло запасным путём/);
  assert.ok(!log.includes(PASSWORD) && !log.includes(Buffer.from(PASSWORD).toString('base64')), 'пароль не попал в журнал ошибок');
  smtpMode = 'ok'; log = ''; fs.rmSync(path.join(box, 'oshibki.log'), { force: true });
  config(`'smtp_password' => '',`);
  const data = randomBytes(70_000);
  assert.equal((await send({}, { file: { name: 'a.pdf', data } })).json.ok, true);
  assert.equal(mails[1].login, undefined);
  assert.equal(sha(parse(mails[1]).file.data), sha(data));
  clean();
});

test('Telegram недоступен, отказывает или тянет время: посетитель этого не замечает', async () => {
  tgMode = 'refuse';
  assert.equal((await send()).json.ok, true);
  config(`'tg_api' => 'http://127.0.0.1:1',`);
  assert.equal((await send()).json.ok, true);
  config(); tgMode = 'slow';
  const started = Date.now();
  assert.equal((await send({}, { port: PORTS[1] })).json.ok, true);
  assert.ok(Date.now() - started < 2000, 'ответ пришёл до того, как Telegram промолчал: ' + (Date.now() - started) + ' мс');
  assert.equal(mails.length, 3);
});

test('чужой сайт и другие методы', async () => {
  assert.equal((await send({}, { headers: { Origin: 'https://evil.test' } })).status, 403);
  assert.equal((await send({}, { headers: { Origin: 'null' } })).status, 403);
  assert.equal((await send({}, { headers: { Origin: `http://127.0.0.1:${PORTS[0]}` } })).status, 200);
  assert.equal((await send({}, { method: 'GET' })).status, 405);
  assert.equal(mails.length, 1);
});

test('вредный ввод не ломает письмо', async () => {
  const { json } = await send({ name: 'Иван\r\nBcc: evil@example.test', service: 'x\r\nTo: evil@example.test', comment: '<script>alert(1)</script> \u202Eобман\u0000' });
  assert.equal(json.ok, true);
  const mail = parse(mails[0]);
  assert.doesNotMatch(mail.head, /^(Bcc|To: evil)/mi);
  assert.equal(mails[0].rcpt.length, 1);
  assert.ok(mail.html.includes('&lt;script&gt;alert(1)&lt;/script&gt; обман'));
  assert.ok(!mail.html.includes('<script>'));
  clean();
});

test('списки вместо строк и битая кодировка не роняют обработчик', async () => {
  const form = new FormData();
  for (const [k, v] of Object.entries(good)) form.append(k === 'name' || k === 'comment' ? k + '[]' : k, v);
  form.append('homepage[]', '');
  let res = await fetch(`http://127.0.0.1:${PORTS[0]}/zayavka.php`, { method: 'POST', body: form, headers: { Accept: 'application/json' } });
  assert.equal(res.status, 200);
  const raw = Buffer.concat([Buffer.from('phone=%2B79372258427&consent=1&name='), Buffer.from('%C8%E2%E0%ED')]);
  res = await fetch(`http://127.0.0.1:${PORTS[0]}/zayavka.php`, { method: 'POST', body: raw, headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' } });
  assert.equal((await res.json()).ok, true);
  clean();
});

test('папка для записи недоступна: письмо всё равно уходит', async () => {
  const blocked = path.join(box, 'blocked');
  fs.writeFileSync(blocked, '');
  config(`'store' => ${php(blocked)},`);
  const data = randomBytes(5000);
  const { json } = await send({}, { file: { name: 'a.pdf', data } });
  assert.equal(json.ok, true);
  assert.match(String(json.number), /^\d{4}-\d{4}$/);
  assert.equal(sha(parse(mails[0]).file.data), sha(data));
});

test('одновременные заявки получают разные номера', async () => {
  const answers = await Promise.all(Array.from({ length: 16 }, (_, i) => send({}, { port: PORTS[i % PORTS.length], headers: { 'X-Forwarded-For': `8.8.8.${i + 1}` } })));
  assert.deepEqual(answers.map(a => a.json.number).sort((a, b) => a - b), Array.from({ length: 16 }, (_, i) => i + 1));
  assert.equal(mails.length, 16);
  assert.equal(journal().length, 32);
});

test('старые копии удаляются', async () => {
  await send({}, { file: { name: 'a.pdf', data: Buffer.from('%PDF-1.4') } });
  const old = new Date(Date.now() - 31 * 86400_000);
  fs.utimesSync(path.join(store, 'files', fs.readdirSync(path.join(store, 'files'))[0]), old, old);
  fs.writeFileSync(path.join(store, '2020-01-01.jsonl'), '{}\n');
  fs.utimesSync(path.join(store, '2020-01-01.jsonl'), old, old);
  await send();
  await until(() => !fs.existsSync(path.join(store, '2020-01-01.jsonl')));
  assert.equal(fs.existsSync(path.join(store, '2020-01-01.jsonl')), false);
  assert.equal(fs.readdirSync(path.join(store, 'files')).length, 0);
});

test('без скриптов в браузере посетитель видит обычную страницу', async () => {
  const yes = await send({}, { headers: { Accept: 'text/html' } });
  assert.match(yes.text, /<h1[^>]*>Заявка отправлена/);
  const no = await send({ phone: '1' }, { headers: { Accept: 'text/html' } });
  assert.equal(no.status, 422);
  assert.match(no.text, /Проверьте номер телефона/);
});

test('личные данные в Telegram уходят, только если это включили', async () => {
  config(`'tg_personal_data' => true,`);
  await send();
  await until(() => notes.length);
  assert.match(notes[0].text, /Имя: Иван\nТелефон: \+7 \(937\) 225-84-27/);
});

test('нет настроек: понятная ошибка вместо пустой страницы', async () => {
  fs.rmSync(path.join(box, 'config.php'));
  const { status, json } = await send();
  assert.equal(status, 500);
  assert.match(json.error, /не отправилась/);
});
