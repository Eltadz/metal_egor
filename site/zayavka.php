<?php

declare(strict_types=1);

/*
 * Сюда отправляют данные обе формы сайта.
 * Весь код и настройки лежат в папке private рядом с public_html.
 */

$private = getenv('LEAD_PRIVATE') ?: dirname(__DIR__) . '/private';

if (!is_file($private . '/lead.php')) {
    error_log('zayavka: нет папки private рядом с папкой сайта');
    http_response_code(500);
    exit;
}

require $private . '/lead.php';
lead_run($private);
