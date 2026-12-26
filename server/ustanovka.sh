#!/usr/bin/env bash
# Ставит сайт ЛОТОС-2010 на сервер Ubuntu с nginx. Запускать от root, архив lotos2010.zip лежит рядом.
#
#   bash ustanovka.sh           поставить или обновить сайт
#   bash ustanovka.sh pochta    ввести пароль для отправки заявок
#   bash ustanovka.sh https     выпустить сертификат и включить HTTPS, когда домены уже ведут на сервер
#   bash ustanovka.sh zhdat     дождаться доменов и включить HTTPS самому
#
# Трогает только своё: /var/www/lotos2010, пользователя lotos, файлы lotos2010 в nginx, php-fpm и cron.
set -Eeuo pipefail
trap 'echo; echo "ОСТАНОВЛЕНО на строке $LINENO. Другие сайты не изменены. Пришлите этот вывод."' ERR

MAIN=lotos2010.ru
NAMES="lotos2010.ru www.lotos2010.ru lotos-2010.ru www.lotos-2010.ru"
DIR=/var/www/lotos2010
SITE=/etc/nginx/sites-available/lotos2010
LINK=/etc/nginx/sites-enabled/lotos2010
CERT=/etc/letsencrypt/live/lotos2010
HERE=$(cd "$(dirname "$0")" && pwd)

[ "$(id -u)" = 0 ] || { echo "Запустите от root."; exit 1; }
command -v nginx >/dev/null || { echo "На сервере нет nginx."; exit 1; }

php_version() { ls -d /etc/php/*/fpm | sort -V | tail -1 | cut -d/ -f4; }

body() { cat <<CONF
    root $DIR/public_html;
    index index.html;
    client_max_body_size 20m;
    charset utf-8;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;

    location ^~ /.well-known/acme-challenge/ { }
    location ~ /\\. { deny all; }
    location = /zayavka.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $DIR/public_html/zayavka.php;
        fastcgi_pass unix:/run/php/lotos2010.sock;
        fastcgi_read_timeout 200s;
    }
    location ~ \\.php\$ { return 404; }
    location ~ ^/(img|video|fonts)/ { expires 7d; try_files \$uri =404; }
    location / { try_files \$uri \$uri/ =404; }
CONF
}

write_nginx() {
  local old=""; [ -f "$SITE" ] && { old=$(mktemp); cp "$SITE" "$old"; }
  if [ -f "$CERT/fullchain.pem" ]; then
    { cat <<CONF
server {
    listen 80;
    server_name $NAMES;
    location ^~ /.well-known/acme-challenge/ { root $DIR/public_html; }
    location / { return 301 https://$MAIN\$request_uri; }
}
server {
    listen 443 ssl;
    server_name ${NAMES#"$MAIN "};
    ssl_certificate $CERT/fullchain.pem;
    ssl_certificate_key $CERT/privkey.pem;
    return 301 https://$MAIN\$request_uri;
}
server {
    listen 443 ssl;
    server_name $MAIN;
    ssl_certificate $CERT/fullchain.pem;
    ssl_certificate_key $CERT/privkey.pem;
CONF
      body; echo "}"; } > "$SITE"
  else
    { echo "server {"; echo "    listen 80;"; echo "    server_name $NAMES;"; body; echo "}"; } > "$SITE"
  fi
  ln -sfn "$SITE" "$LINK"
  if ! nginx -t; then
    if [ -n "$old" ]; then cp "$old" "$SITE"; else rm -f "$LINK" "$SITE"; fi
    echo "nginx не принял настройку, вернул как было."; exit 1
  fi
  systemctl reload nginx
}

install_site() {
  [ -f "$HERE/lotos2010.zip" ] || { echo "Рядом со скриптом нет lotos2010.zip."; exit 1; }
  if nginx -t >/dev/null 2>&1; then :; else echo "Настройка nginx на сервере уже с ошибкой, сначала исправьте её:"; nginx -t; fi
  local busy; busy=$(grep -RlsE 'lotos-?2010\.ru' /etc/nginx/sites-enabled /etc/nginx/conf.d | grep -vx "$LINK" || true)
  [ -z "$busy" ] || { echo "Домен уже настроен здесь: $busy. Остановился, чтобы ничего не сломать."; exit 1; }
  [ -d /etc/nginx/sites-enabled ] || { echo "Нет папки /etc/nginx/sites-enabled, настройка здесь другая."; exit 1; }

  # Ubuntu после установки сама перезапускает службы. На сервере работают чужие проекты, поэтому запрещаем.
  export NEEDRESTART_SUSPEND=1 NEEDRESTART_MODE=l
  apt-get update -q || echo "Список пакетов не обновился, беру пакеты из прежнего."
  if apt-get install -s --no-install-recommends php-fpm php-cli php-mbstring php-curl unzip curl | grep -E '^(Remv|Inst [^ ]+ \[)'; then
    echo "Установка PHP затронет уже стоящие программы (список выше). Остановился."; exit 1
  fi
  DEBIAN_FRONTEND=noninteractive apt-get install -yq --no-install-recommends php-fpm php-cli php-mbstring php-curl unzip curl
  local v; v=$(php_version)
  "php$v" -m | grep -q mbstring || { echo "У PHP $v нет mbstring."; exit 1; }
  id lotos >/dev/null 2>&1 || useradd --system --home-dir "$DIR" --shell /usr/sbin/nologin lotos

  local new; new=$(mktemp -d)
  unzip -q "$HERE/lotos2010.zip" -d "$new"
  if [ ! -f "$new/public_html/index.html" ] || [ ! -f "$new/private/lead.php" ]; then echo "Архив неполный."; exit 1; fi
  install -d -m 755 "$DIR"
  # Страницы меняем целиком, прежние остаются рядом. В private только обновляем код: пароль и заявки не трогаем.
  rm -rf "$DIR/public_html.old"
  [ -d "$DIR/public_html" ] && mv "$DIR/public_html" "$DIR/public_html.old"
  mv "$new/public_html" "$DIR/public_html"
  install -d "$DIR/private"
  cp "$new"/private/*.php "$DIR/private/"
  rm -rf "$new"
  chown -R root:root "$DIR/public_html"; chmod -R u=rwX,go=rX "$DIR/public_html"
  chown -R lotos:lotos "$DIR/private"; chmod -R u=rwX,go= "$DIR/private"

  cat > "/etc/php/$v/fpm/pool.d/lotos2010.conf" <<CONF
[lotos2010]
user = lotos
group = lotos
listen = /run/php/lotos2010.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 6
pm.process_idle_timeout = 30s
request_terminate_timeout = 200s
php_admin_value[upload_max_filesize] = 18M
php_admin_value[post_max_size] = 20M
php_admin_value[memory_limit] = 128M
; Письма уходят только через почтовый ящик. Без него посетитель увидит телефон, а не ложное «отправлено».
php_admin_value[sendmail_path] = /bin/false
CONF
  "php-fpm$v" -t || { rm -f "/etc/php/$v/fpm/pool.d/lotos2010.conf"; echo "php-fpm не принял настройку, убрал её."; exit 1; }
  systemctl enable -q "php$v-fpm"
  systemctl reload-or-restart "php$v-fpm"

  cat > /etc/cron.d/lotos2010 <<CONF
17 * * * * lotos /usr/bin/php $DIR/private/ochistka.php
CONF
  chmod 644 /etc/cron.d/lotos2010
  write_nginx

  sleep 2
  local code; code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $MAIN" http://127.0.0.1/ || true)
  echo; echo "Сайт установлен, ответ сервера: $code (200 или 301 значит, что всё хорошо)."
  [ -f "$DIR/private/config.php" ] || echo "Дальше: bash ustanovka.sh pochta"
}

set_mail() {
  [ -f "$DIR/private/config.example.php" ] || { echo "Сначала поставьте сайт: bash ustanovka.sh"; exit 1; }
  local pass box; box=$(php -r '$c=require $argv[1]; echo $c["mail_from"];' "$DIR/private/config.example.php")
  echo "Нужен пароль для внешних приложений от ящика $box, не обычный пароль от почты."
  read -rsp "Вставьте пароль и нажмите Enter (символы не видны): " pass; echo
  [ -n "$pass" ] || { echo "Пароль пустой."; exit 1; }
  LOTOS_PASS=$pass php -r '
    $dir = $argv[1]; umask(0077);
    $c = require is_file("$dir/config.php") ? "$dir/config.php" : "$dir/config.example.php";
    $c["smtp_password"] = preg_replace("/\s+/", "", getenv("LOTOS_PASS"));
    file_put_contents("$dir/config.php", "<?php\n\nreturn " . var_export($c, true) . ";\n") or exit(1);' "$DIR/private"
  chown lotos:lotos "$DIR/private/config.php"; chmod 600 "$DIR/private/config.php"

  echo "Проверяю вход в почту..."
  LOTOS=$DIR/private php -r '
    $c = require getenv("LOTOS") . "/config.php";
    $s = @stream_socket_client($c["smtp"], $n, $e, 10) or exit("НЕТ СВЯЗИ с " . $c["smtp"] . ": $e. Скорее всего, хостинг закрыл почтовые порты, попросите поддержку открыть 465.\n");
    stream_set_timeout($s, 15);
    $get = function () use ($s) { do { $l = (string) fgets($s, 2048); } while (isset($l[3]) && $l[3] === "-"); return trim($l); };
    $get();
    foreach (["EHLO lotos2010.ru", "AUTH LOGIN", base64_encode($c["mail_from"]), base64_encode($c["smtp_password"])] as $x) { fwrite($s, $x . "\r\n"); $l = $get(); }
    echo strpos($l, "235") === 0 ? "ПОЧТА РАБОТАЕТ. Отправьте с сайта пробную заявку.\n" : "ПОЧТА НЕ ПРИНЯЛА ПАРОЛЬ: $l\n";
    fwrite($s, "QUIT\r\n");'
}

enable_https() {
  [ -f "$SITE" ] || { echo "Сначала поставьте сайт: bash ustanovka.sh"; exit 1; }
  # Проверяем снаружи не по DNS, а по факту: каждый домен должен открыть файл с этого сервера.
  local token n bad=""; token="lotos-$RANDOM$RANDOM"
  install -d -m 755 "$DIR/public_html/.well-known/acme-challenge"
  echo "$token" > "$DIR/public_html/.well-known/acme-challenge/proverka"
  for n in $NAMES; do
    [ "$(curl -s -m 10 "http://$n/.well-known/acme-challenge/proverka" || true)" = "$token" ] || bad="$bad $n"
  done
  rm -f "$DIR/public_html/.well-known/acme-challenge/proverka"
  [ -z "$bad" ] || { echo "Ещё не ведут на этот сервер:$bad. Проверьте записи A и повторите позже."; exit 1; }

  command -v certbot >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -yq certbot
  local list=(); for n in $NAMES; do list+=(-d "$n"); done
  # На сервере уже есть учётная запись Let's Encrypt: берём ту, на которой больше всего сайтов.
  # Если её нет, условия и почту для уведомлений certbot спросит сам.
  local acc; acc=$(sed -n 's/^account = //p' /etc/letsencrypt/renewal/*.conf 2>&1 | sort | uniq -c | sort -rn | awk 'length($2)==32{print $2; exit}')
  [ -z "$acc" ] || list+=(--account "$acc" --non-interactive)
  certbot certonly --webroot -w "$DIR/public_html" --cert-name lotos2010 "${list[@]}" --deploy-hook "systemctl reload nginx"
  write_nginx
  echo "HTTPS включён: https://$MAIN"
}

# Ждёт, пока домены откроются, включает HTTPS и убирает себя. Не дольше двух суток.
wait_https() {
  systemd-run --unit=lotos2010-https --description="ЛОТОС-2010: ждём домены и включаем HTTPS" \
    --property=RuntimeMaxSec=172800 --collect \
    /bin/bash -c "until /bin/bash '$HERE/ustanovka.sh' https; do sleep 600; done"
  echo "Жду домены. Смотреть: journalctl -u lotos2010-https"
}

case "${1:-}" in
  "") install_site ;;
  pochta) set_mail ;;
  https) enable_https ;;
  zhdat) wait_https ;;
  *) echo "Не знаю команду «$1»."; exit 1 ;;
esac
