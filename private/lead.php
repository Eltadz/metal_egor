<?php

declare(strict_types=1);

/*
 * Приём заявок с сайта: проверка полей, журнал, письмо, уведомление в Telegram.
 *
 * Папка private лежит рядом с public_html, поэтому из браузера её не открыть.
 * Вызывается из zayavka.php, настройки берёт из config.php.
 * Нужен PHP 7.4 или новее с mbstring и openssl. Сторонних библиотек нет.
 */

const LEAD_FILE_TYPES = ['dxf', 'dwg', 'step', 'stp', 'pdf', 'jpg', 'jpeg', 'png'];
const LEAD_STORE_LIMIT = 500 * 1024 * 1024;
// Дата текста в soglasie.html: по ней видно, с чем именно согласился человек.
const LEAD_CONSENT = '23.12.2026';

/** Ошибка, текст которой можно показать посетителю. */
final class LeadError extends RuntimeException
{
    /** @var string поле формы, рядом с которым показать ошибку */
    public $field;

    public function __construct(string $message, int $status, string $field = '')
    {
        parent::__construct($message, $status);
        $this->field = $field;
    }
}

function lead_run(string $private): void
{
    ini_set('display_errors', '0');
    mb_internal_encoding('UTF-8');
    date_default_timezone_set('Europe/Saratov');

    $cfg = ['phone' => ''];
    try {
        $cfg = lead_config($private);
        $answer = lead_accept($cfg);
    } catch (LeadError $e) {
        lead_answer($e->getCode(), ['ok' => false, 'error' => $e->getMessage(), 'field' => $e->field]);

        return;
    } catch (Throwable $e) {
        lead_log($e);
        lead_answer(500, ['ok' => false, 'error' => lead_call_us($cfg), 'field' => '']);

        return;
    }

    lead_answer(200, $answer['public']);
    try {
        lead_after($cfg, $answer);
    } catch (Throwable $e) {
        lead_log($e); // заявка уже принята, посетителю об этом знать незачем
    }
}

function lead_log(Throwable $e): void
{
    error_log('zayavka: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

function lead_config(string $private): array
{
    $file = $private . '/config.php';
    if (!is_file($file)) {
        throw new RuntimeException('нет файла настроек config.php');
    }
    $cfg = (require $file) + [
        'mail_to' => [],
        'mail_from' => '',
        'mail_from_name' => 'Сайт',
        'smtp' => 'ssl://smtp.timeweb.ru:465',
        'smtp_password' => '',
        'tg_api' => 'https://api.telegram.org',
        'tg_token' => '',
        'tg_chat_id' => '',
        'tg_personal_data' => false,
        'phone' => '',
        'max_file_mb' => 15,
        'keep_days' => 30,
        'store' => $private . '/zayavki',
    ];
    $cfg['mail_to'] = array_values(array_filter((array) $cfg['mail_to']));
    if (!$cfg['mail_to'] || $cfg['mail_from'] === '') {
        throw new RuntimeException('в config.php не заполнены mail_to или mail_from');
    }

    return $cfg;
}

/** Проверяет запрос, сохраняет заявку и отправляет письмо. */
function lead_accept(array $cfg): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new LeadError('Заявки принимает только форма на сайте.', 405);
    }
    lead_check_origin();
    if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // Запрос больше post_max_size: PHP отбросил его целиком вместе с полями.
        throw new LeadError(lead_too_big($cfg), 413, 'file');
    }

    $lead = lead_read($_POST);
    $file = lead_read_file($_FILES, $cfg);
    $trap = $_POST['homepage'] ?? '';
    $isBot = !is_string($trap) || trim($trap) !== '';

    $ticket = lead_ticket($cfg['store'], $lead['uid'], $isBot);
    if ($ticket['repeat']) {
        return ['public' => ['ok' => true, 'number' => $ticket['number']], 'notify' => ''];
    }
    $lead['number'] = $ticket['number'];

    if ($file) {
        $file = lead_keep_file($cfg['store'], $file, (string) $lead['number']);
    }
    lead_journal($cfg['store'], ['event' => $isBot ? 'spam' : 'new'] + $lead + ['file' => $file ? basename($file['path']) : '']);
    if ($isBot) {
        // Скрытое поле заполняют только программы. Отвечаем как обычно, но никого не беспокоим.
        return ['public' => ['ok' => true, 'number' => null], 'notify' => ''];
    }

    $sent = lead_mail($cfg, $lead, $file);
    lead_journal($cfg['store'], ['event' => $sent ? 'mail_ok' : 'mail_failed', 'number' => $lead['number']]);
    if (!$sent) {
        error_log('zayavka: письмо с заявкой № ' . $lead['number'] . ' не отправлено');
        lead_telegram($cfg, 'Заявка № ' . $lead['number'] . ' с сайта не ушла на почту. Она сохранена на сервере в папке private/zayavki. Сообщите тому, кто ведёт сайт.');
        throw new LeadError(lead_call_us($cfg), 502);
    }
    lead_mark_done($cfg['store'], $lead['uid'], $lead['number']);

    return [
        'public' => ['ok' => true, 'number' => $lead['number']],
        'notify' => lead_telegram_text($cfg, $lead, $file),
    ];
}

/** То, чего посетителю ждать не нужно: Telegram и уборка старых копий. */
function lead_after(array $cfg, array $answer): void
{
    if ($answer['notify'] !== '' && lead_telegram($cfg, $answer['notify']) === false) {
        error_log('zayavka: уведомление в Telegram не ушло');
    }
    lead_cleanup($cfg['store'], (int) $cfg['keep_days']);
}

/** Чужой сайт не должен отправлять заявки от имени посетителя. */
function lead_check_origin(): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return;
    }
    $from = strtolower((string) parse_url($origin, PHP_URL_HOST));
    $here = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($from === '' || $from !== $here) {
        throw new LeadError('Откройте форму на нашем сайте и отправьте заявку ещё раз.', 403);
    }
}

function lead_read(array $post): array
{
    $lead = [
        'uid' => preg_match('/^[a-f0-9]{16,64}$/', (string) (is_string($post['uid'] ?? null) ? $post['uid'] : '')) ? $post['uid'] : bin2hex(random_bytes(12)),
        'type' => ($post['type'] ?? '') === 'quiz' ? 'quiz' : 'order',
        'name' => lead_text($post['name'] ?? '', 100),
        'phone' => lead_phone($post['phone'] ?? ''),
    ];
    if (($post['consent'] ?? '') !== '1') {
        throw new LeadError('Отметьте согласие на обработку данных: без него мы не можем принять заявку.', 422, 'consent');
    }
    $lead['consent'] = LEAD_CONSENT;
    if ($lead['type'] === 'quiz') {
        $lead['contact'] = lead_text($post['contact'] ?? '', 40);
        $lead['answers'] = [];
        $questions = is_array($post['question'] ?? null) ? array_values($post['question']) : [];
        $answers = is_array($post['answer'] ?? null) ? array_values($post['answer']) : [];
        foreach (array_slice($questions, 0, 10) as $i => $question) {
            $lead['answers'][] = [lead_text($question, 120), lead_text($answers[$i] ?? '', 120)];
        }
    } else {
        $lead['company'] = lead_text($post['company'] ?? '', 150);
        $lead['service'] = lead_text($post['service'] ?? '', 80);
        $lead['comment'] = lead_text($post['comment'] ?? '', 3000, true);
    }

    return $lead;
}

function lead_text($value, int $max, bool $multiline = false): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = mb_scrub($value, 'UTF-8');
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    // Управляющие и невидимые символы, в том числе меняющие направление текста.
    $value = (string) preg_replace('/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $value);
    $value = $multiline
        ? (string) preg_replace("/\n{3,}/", "\n\n", $value)
        : (string) preg_replace('/\s+/u', ' ', $value);

    return trim(mb_substr(trim($value), 0, $max));
}

/** Возвращает номер в виде +79372258427. */
function lead_phone($value): string
{
    $raw = lead_text($value, 40);
    $digits = (string) preg_replace('/\D+/', '', $raw);
    if (strlen($digits) === 11 && $digits[0] === '8') {
        $digits = '7' . substr($digits, 1);
    } elseif (strlen($digits) === 10 && (strpos($raw, '+') !== 0 || $digits[0] === '9')) {
        // Набрали без семёрки. С плюсом десять цифр на 9 бывает только у такого номера.
        $digits = '7' . $digits;
    }
    $isRussian = $digits !== '' && $digits[0] === '7';
    if ($isRussian ? strlen($digits) !== 11 : (strpos($raw, '+') !== 0 || strlen($digits) < 9 || strlen($digits) > 15)) {
        throw new LeadError('Проверьте номер телефона: в нём не хватает цифр или есть лишние.', 422, 'phone');
    }

    return '+' . $digits;
}

function lead_phone_pretty(string $phone): string
{
    return preg_match('/^\+7(\d{3})(\d{3})(\d{2})(\d{2})$/', $phone, $m)
        ? "+7 ($m[1]) $m[2]-$m[3]-$m[4]"
        : $phone;
}

function lead_read_file(array $files, array $cfg): ?array
{
    $file = $files['file'] ?? null;
    if (!is_array($file)) {
        return null;
    }
    if (is_array($file['error'])) {
        throw new LeadError('Приложите один файл.', 422, 'file');
    }
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $max = (int) $cfg['max_file_mb'] * 1024 * 1024;
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $max) {
        throw new LeadError(lead_too_big($cfg), 413, 'file');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        error_log('zayavka: файл не загрузился, код ' . $file['error']);
        throw new LeadError('Файл не загрузился. Попробуйте ещё раз или отправьте заявку без него.', 422, 'file');
    }

    $name = (string) preg_replace('~^.*[/\\\\]~su', '', mb_scrub((string) $file['name'], 'UTF-8'));
    $name = (string) preg_replace('/["*:<>?|]+/u', '_', lead_text($name, 500));
    if (!preg_match('/^(.*)\.([a-z0-9]{2,5})$/isu', $name, $m) || !in_array(strtolower($m[2]), LEAD_FILE_TYPES, true)) {
        throw new LeadError('Подходят файлы DXF, DWG, STEP, PDF, JPG и PNG.', 422, 'file');
    }
    $type = strtolower($m[2]);
    $name = (trim(mb_substr($m[1], 0, 100)) ?: 'чертёж') . '.' . $type;
    if ($file['size'] === 0) {
        throw new LeadError('Файл пустой. Выберите другой или отправьте заявку без него.', 422, 'file');
    }
    $start = (string) file_get_contents($file['tmp_name'], false, null, 0, 4);
    if (strncmp($start, 'MZ', 2) === 0 || $start === "\x7FELF") {
        throw new LeadError('Это программа, а не чертёж. Подходят файлы DXF, DWG, STEP, PDF, JPG и PNG.', 422, 'file');
    }

    return ['path' => $file['tmp_name'], 'name' => $name, 'type' => $type, 'size' => $file['size']];
}

/**
 * Выдаёт номер заявки и следит за частотой.
 * Если папка для записи недоступна, заявка всё равно уйдёт: номером станет время.
 */
function lead_ticket(string $store, string $uid, bool $isBot): array
{
    try {
        return lead_state($store, function (array &$state) use ($uid, $isBot): array {
            $now = time();
            $state += ['number' => 0, 'salt' => bin2hex(random_bytes(16)), 'hits' => [], 'done' => []];
            $state['hits'] = array_values(array_filter($state['hits'], fn($hit) => $hit[0] > $now - 86400));
            $state['done'] = array_filter($state['done'], fn($done) => $done[1] > $now - 86400);
            if (isset($state['done'][$uid])) {
                return ['number' => $state['done'][$uid][0], 'repeat' => true];
            }

            $ip = lead_ip();
            $who = $ip === '' ? '' : substr(hash_hmac('sha256', $ip, $state['salt']), 0, 16);
            $mine = array_filter($state['hits'], fn($hit) => $who !== '' && $hit[1] === $who);
            $mineNow = array_filter($mine, fn($hit) => $hit[0] > $now - 600);
            $allNow = array_filter($state['hits'], fn($hit) => $hit[0] > $now - 3600);
            if (count($mineNow) >= 5 || count($mine) >= 30 || count($allNow) >= 60) {
                throw new LeadError('Слишком много заявок подряд. Подождите 10 минут или позвоните нам.', 429);
            }
            $state['hits'][] = [$now, $who];

            return ['number' => $isBot ? null : ++$state['number'], 'repeat' => false];
        });
    } catch (LeadError $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('zayavka: ' . $e->getMessage());

        return ['number' => $isBot ? null : date('dm-Hi'), 'repeat' => false];
    }
}

function lead_mark_done(string $store, string $uid, $number): void
{
    try {
        lead_state($store, function (array &$state) use ($uid, $number): void {
            $state['done'][$uid] = [$number, time()];
        });
    } catch (Throwable $e) {
        error_log('zayavka: ' . $e->getMessage());
    }
}

/** Читает и меняет общий файл состояния так, чтобы одновременные заявки не мешали друг другу. */
function lead_state(string $store, callable $change)
{
    if (!is_dir($store) && !@mkdir($store, 0700, true) && !is_dir($store)) {
        throw new RuntimeException('не создать папку для заявок');
    }
    $handle = @fopen($store . '/state.json', 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) {
        throw new RuntimeException('не открыть state.json');
    }
    try {
        $state = json_decode((string) stream_get_contents($handle), true);
        $state = is_array($state) ? $state : [];
        $result = $change($state);
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, (string) json_encode($state));
        fflush($handle);

        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Адрес посетителя. За прокси хостинга настоящий адрес приходит в заголовке. */
function lead_ip(): string
{
    $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP, $public)) {
        return $ip;
    }
    $chain = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? ''));
    $ip = trim((string) end($chain));

    return filter_var($ip, FILTER_VALIDATE_IP, $public) ? $ip : '';
}

function lead_keep_file(string $store, array $file, string $number): array
{
    $dir = $store . '/files';
    $path = $dir . '/' . $number . '-' . bin2hex(random_bytes(6)) . '.' . $file['type'];
    if ((is_dir($dir) || @mkdir($dir, 0700, true)) && @move_uploaded_file($file['path'], $path)) {
        @chmod($path, 0600);
        $file['path'] = $path;
    } else {
        error_log('zayavka: копия чертежа не сохранена, отправляем только письмом');
    }

    return $file;
}

function lead_journal(string $store, array $row): void
{
    $line = json_encode(['time' => date('c')] + $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($store . '/' . date('Y-m-d') . '.jsonl', $line, FILE_APPEND | LOCK_EX) === false) {
        error_log('zayavka: не записать журнал заявок');
    }
}

/** Удаляет старые копии и не даёт папке с чертежами занять весь диск. */
function lead_cleanup(string $store, int $days): void
{
    $edge = time() - $days * 86400;
    foreach (glob($store . '/*.jsonl') ?: [] as $path) {
        if (filemtime($path) < $edge) {
            @unlink($path);
        }
    }
    $files = [];
    foreach (glob($store . '/files/*') ?: [] as $path) {
        $files[$path] = filemtime($path);
    }
    arsort($files);
    $total = 0;
    foreach ($files as $path => $time) {
        $total += filesize($path);
        if ($time < $edge || $total > LEAD_STORE_LIMIT) {
            @unlink($path);
        }
    }
}

/** Строки письма: название и значение. */
function lead_rows(array $lead, ?array $file): array
{
    $rows = [['Имя', $lead['name']], ['Телефон', lead_phone_pretty($lead['phone'])]];
    if ($lead['type'] === 'quiz') {
        $rows[] = ['Как связаться', $lead['contact']];
        $rows = array_merge($rows, $lead['answers']);
    } else {
        $rows[] = ['Компания', $lead['company']];
        $rows[] = ['Услуга', $lead['service']];
        $rows[] = ['Комментарий', $lead['comment']];
    }
    if ($file) {
        $rows[] = ['Чертёж', $file['name'] . ' (' . lead_size($file['size']) . '), во вложении'];
    }

    return array_values(array_filter($rows, fn($row) => $row[1] !== ''));
}

function lead_size(int $bytes): string
{
    return $bytes < 1024 * 1024
        ? max(1, (int) round($bytes / 1024)) . ' КБ'
        : str_replace('.', ',', (string) round($bytes / 1024 / 1024, 1)) . ' МБ';
}

function lead_title(array $lead): string
{
    return 'Заявка № ' . $lead['number'] . ': ' . ($lead['type'] === 'quiz' ? 'опрос на сайте' : ($lead['service'] ?: 'без услуги'));
}

/**
 * Отправляет письмо через ящик на домене сайта: такие письма хостинг подписывает (DKIM),
 * и почта получателя им доверяет. Если ящик не отвечает, пробует обычную mail().
 */
function lead_mail(array $cfg, array $lead, ?array $file): bool
{
    [$subject, $headers, $body] = lead_message($cfg, $lead, $file);
    $to = implode(', ', $cfg['mail_to']);
    if ($cfg['smtp_password'] !== '') {
        try {
            $head = '';
            foreach (['To' => $to, 'Subject' => $subject] + $headers as $name => $value) {
                $head .= $name . ': ' . $value . "\r\n";
            }
            lead_smtp($cfg, $head . "\r\n", $body);

            return true;
        } catch (Throwable $e) {
            lead_log($e);
        }
    }

    return @mail($to, $subject, $body, $headers, '-f' . $cfg['mail_from']);
}

function lead_smtp(array $cfg, string $head, string $body): void
{
    $socket = @stream_socket_client($cfg['smtp'], $code, $error, 10);
    if (!$socket) {
        throw new RuntimeException('почтовый сервер не отвечает: ' . $error);
    }
    stream_set_timeout($socket, 20);
    $send = function (string $data) use ($socket): void {
        for ($at = 0; $at < strlen($data); $at += $done) {
            $done = (int) @fwrite($socket, substr($data, $at, 65536));
            if ($done === 0) {
                throw new RuntimeException('почтовый сервер оборвал соединение');
            }
        }
    };
    $expect = function (string $code) use ($socket): void {
        do {
            $line = (string) fgets($socket, 2048);
        } while (isset($line[3]) && $line[3] === '-');
        if (strncmp($line, $code, strlen($code)) !== 0) {
            throw new RuntimeException('ответ почтового сервера: ' . (trim($line) ?: 'пусто'));
        }
    };

    $expect('220');
    $dialog = [
        ['EHLO ' . lead_domain($cfg), '250'],
        ['AUTH LOGIN', '334'],
        [base64_encode($cfg['mail_from']), '334'],
        [base64_encode($cfg['smtp_password']), '235'],
        ['MAIL FROM:<' . $cfg['mail_from'] . '>', '250'],
    ];
    foreach ($cfg['mail_to'] as $address) {
        $dialog[] = ['RCPT TO:<' . $address . '>', '25'];
    }
    $dialog[] = ['DATA', '354'];
    foreach ($dialog as [$line, $code]) {
        $send($line . "\r\n");
        $expect($code);
    }
    // Строк, которые начинаются с точки, здесь не бывает: тело письма закодировано в base64.
    $send($head);
    $send($body);
    $send("\r\n.\r\n");
    $expect('250');
    @fwrite($socket, "QUIT\r\n");
    fclose($socket);
}

function lead_domain(array $cfg): string
{
    return substr((string) strrchr($cfg['mail_from'], '@'), 1);
}

/** Собирает письмо: тема, заголовки, тело с чертежом. */
function lead_message(array $cfg, array $lead, ?array $file): array
{
    $title = lead_title($lead);
    $isDoubtful = preg_match_all('~https?://|\[url~i', $lead['comment'] ?? '') >= 2;
    $text = $title . "\n\n";
    $html = '';
    foreach (lead_rows($lead, $file) as [$label, $value]) {
        $text .= $label . (substr($label, -1) === '?' ? ' ' : ': ') . $value . "\n";
        $cell = nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));
        if ($label === 'Телефон') {
            $cell = '<a href="tel:' . $lead['phone'] . '" style="color:#c4500c;font-size:20px;font-weight:bold;text-decoration:none">' . $cell . '</a>';
        }
        $html .= '<tr><td style="padding:8px 16px 8px 0;color:#5b6878;vertical-align:top;white-space:nowrap">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . '</td><td style="padding:8px 0;vertical-align:top">' . $cell . '</td></tr>';
    }
    $when = 'Отправлена с сайта ' . date('d.m.Y в H:i') . ' по саратовскому времени. Согласие на обработку данных отмечено, редакция от ' . $lead['consent'] . '.';
    $text .= "\n" . $when . "\n";
    $html = '<!doctype html><html lang="ru"><body style="margin:0;padding:24px;font:16px/1.5 Arial,sans-serif;color:#0f1f33">'
        . '<h1 style="margin:0 0 12px;font-size:22px">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>'
        . '<table style="border-collapse:collapse;font-size:16px">' . $html . '</table>'
        . '<p style="color:#5b6878;font-size:14px">' . $when . '</p></body></html>';

    $mixed = 'mixed-' . bin2hex(random_bytes(12));
    $alt = 'alt-' . bin2hex(random_bytes(12));
    $body = "--$mixed\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n";
    foreach (['text/plain' => $text, 'text/html' => $html] as $mime => $part) {
        $body .= "--$alt\r\nContent-Type: $mime; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($part)) . "\r\n";
    }
    $body .= "--$alt--\r\n\r\n";
    if ($file) {
        $name = lead_mime($file['name']);
        $body .= "--$mixed\r\nContent-Type: application/octet-stream; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"$name\"; filename*=UTF-8''" . rawurlencode($file['name']) . "\r\n\r\n";
        // Читаем по частям, чтобы большой чертёж не занял всю память.
        $handle = fopen($file['path'], 'rb');
        if (!$handle) {
            throw new RuntimeException('не прочитать чертёж');
        }
        while (($part = (string) fread($handle, 57 * 1024)) !== '') {
            $body .= chunk_split(base64_encode($part));
        }
        fclose($handle);
        $body .= "\r\n";
    }
    $body .= "--$mixed--\r\n";

    $headers = [
        'From' => lead_mime($cfg['mail_from_name']) . ' <' . $cfg['mail_from'] . '>',
        'Date' => date('r'),
        'Message-ID' => '<' . $lead['uid'] . '.' . time() . '@' . lead_domain($cfg) . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => "multipart/mixed; boundary=\"$mixed\"",
    ];

    return [lead_mime(($isDoubtful ? 'Похоже на спам. ' : '') . $title), $headers, $body];
}

/** Кодирует русский текст для заголовка письма кусками, которые принимает любая почта. */
function lead_mime(string $text): string
{
    if (preg_match('/^[\x20-\x7E]*$/', $text) && strpbrk($text, '"\\=?') === false) {
        return $text;
    }
    $words = [];
    for ($at = 0; $at < strlen($text); $at += strlen($part)) {
        $part = mb_strcut($text, $at, 42, 'UTF-8');
        $words[] = '=?UTF-8?B?' . base64_encode($part) . '?=';
    }

    return implode(' ', $words);
}

function lead_telegram_text(array $cfg, array $lead, ?array $file): string
{
    $what = $lead['type'] === 'quiz' ? 'Опрос на сайте' : ($lead['service'] ?: 'Услуга не указана');
    $text = 'Новая заявка № ' . $lead['number'] . " с сайта\n" . $what . ($file ? ', есть чертёж' : '');
    if (!$cfg['tg_personal_data']) {
        return $text . "\nИмя и телефон в письме на " . implode(', ', $cfg['mail_to']);
    }
    foreach (lead_rows($lead, null) as [$label, $value]) {
        if ($label !== 'Услуга') {
            $text .= "\n" . $label . ': ' . $value;
        }
    }

    return $text;
}

/** null: уведомления выключены, false: не ушло. */
function lead_telegram(array $cfg, string $text): ?bool
{
    if ($cfg['tg_token'] === '' || !$cfg['tg_chat_id']) {
        return null;
    }
    $ok = true;
    foreach ((array) $cfg['tg_chat_id'] as $chat) {
        $curl = curl_init(rtrim($cfg['tg_api'], '/') . '/bot' . $cfg['tg_token'] . '/sendMessage');
        curl_setopt_array($curl, [
            CURLOPT_POSTFIELDS => ['chat_id' => (string) $chat, 'text' => mb_substr($text, 0, 4000)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
        ]);
        $answer = json_decode((string) curl_exec($curl), true);
        $ok = $ok && !empty($answer['ok']);
    }

    return $ok;
}

function lead_too_big(array $cfg): string
{
    return 'Файл больше ' . $cfg['max_file_mb'] . ' МБ. Отправьте заявку без него, а чертёж пришлите на ' . ($cfg['mail_to'][0] ?? 'нашу почту') . '.';
}

function lead_call_us(array $cfg): string
{
    return 'Заявка не отправилась. Попробуйте ещё раз' . ($cfg['phone'] ? ' или позвоните: ' . $cfg['phone'] : '') . '.';
}

/**
 * Отвечает данными для скрипта сайта или простой страницей, если скрипты в браузере не работают.
 * Длина ответа указана, поэтому браузер получает его сразу, а PHP может ещё поработать.
 */
function lead_answer(int $status, array $data): void
{
    $isJson = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $answer = $isJson ? (string) json_encode($data, JSON_UNESCAPED_UNICODE) : lead_page($data);
    ignore_user_abort(true);
    http_response_code($status);
    header('Content-Type: ' . ($isJson ? 'application/json' : 'text/html') . '; charset=utf-8');
    header('Content-Length: ' . strlen($answer));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    echo $answer;
    flush();
}

function lead_page(array $data): string
{
    $title = $data['ok'] ? 'Заявка отправлена' : 'Заявка не отправлена';
    $text = $data['ok'] ? 'Мы свяжемся с вами в ближайшее рабочее время.' : $data['error'];

    return '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title></head>'
        . '<body style="margin:0;padding:48px 20px;font:18px/1.5 Arial,sans-serif;color:#0f1f33;text-align:center"><h1 style="font-size:26px">' . $title . '</h1>'
        . '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p><p><a href="./#order" style="color:#c4500c">Вернуться на сайт</a></p></body></html>';
}
