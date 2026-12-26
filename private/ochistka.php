<?php

declare(strict_types=1);

/*
 * Уборка: удаляет копии заявок старше срока keep_days и суточные отметки об адресах посетителей.
 * Запускать раз в час через cron (задачу создаёт server/ustanovka.sh). Без этого старое удаляется
 * только вместе с приходом новой заявки, а политика на сайте обещает точный срок.
 */

require __DIR__ . '/lead.php';

lead_log_to(__DIR__);
$cfg = lead_config(__DIR__);
lead_cleanup($cfg['store'], (int) $cfg['keep_days']);
