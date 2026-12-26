#!/usr/bin/env bash
# Проверка живости: страницы, контейнеры, оба диска, бэкап, очередь, DNS зоны из России.
# С --telegram шлёт сообщение при сбое (TELEGRAM_BOT_TOKEN и TELEGRAM_CHAT_ID в
# /srv/xcar/env/.env); без него ещё печатает, чем заняты диски.
set -uo pipefail
ROOT=/srv/xcar
DATA="${XCAR_DATA:-/srv/xcar/data}"
env_value() { sed -nE "s/^$1=\"?([^\"]*)\"?\r?$/\1/p" "$ROOT/env/.env" | tail -1; }
ADDRESSES="$(env_value SITE_ADDRESSES)"; ADDRESSES="${ADDRESSES:-http://127.0.0.1}"
problems=()
# Один из двух путей лёг, второй работает (zurich/README.md) — не беда, а заметка: владельцу не чаще раза в 6 часов.
degraded=()

# Каждое имя: сайт отдаёт страницы, CRM и стоянка гостю — вход. По https на себя: на :80 Caddy отвечает 308,
# а прежние хосты (garage) — 301 на сайт; редиректы проходим, ждём итоговый 200.
resolve=()
for addr in ${ADDRESSES//,/ }; do resolve+=(--resolve "${addr#*://}:443:127.0.0.1"); done
# Одна сессия на все проверки (куки в файле): без неё каждый запрос заводил свою строку `sessions` на 30 дней —
# 138 тыс. из 167 тыс. строк на 10.11.2026.
JAR=/var/tmp/xcar-check.cookies
code() { curl -sS -L --max-redirs 3 -m 10 -b "$JAR" -c "$JAR" "${resolve[@]}" -o /dev/null -w '%{http_code}' "https://$1$2" 2>/dev/null || echo 000; }
# Страницы и контейнеры — дважды: выкладка пересоздаёт контейнеры секунд двадцать, а под нагрузкой одна страница может
# не уложиться в 10 с. Тревога — только если и через 45 с не так (16.10.2026: «всё 000000» прилетало посреди выкладки).
probe() {
    problems=()
    local first=1 host c state
    for addr in ${ADDRESSES//,/ }; do
        host="${addr#*://}"
        for path in /up /login /manifest.webmanifest; do
            c="$(code "$host" "$path")"
            [ "$c" = 200 ] || problems+=("$host$path → $c")
        done
        if [ $first = 1 ]; then
            c="$(code "$host" /)"; [ "$c" = 200 ] || problems+=("$host/ → $c")
        fi
        first=0
    done
    for name in app queue queue-scan queue-long queue-mail queue-files scheduler mail-watch offers-bot postgres; do
        state="$(docker inspect -f '{{.State.Status}}' "xcar-$name-1" 2>/dev/null || echo missing)"
        [ "$state" = running ] || problems+=("контейнер $name: $state")
    done
    # Пути к Telegram (zurich/README.md): туннель Цюриха (9443), туннель прода (9445) и прямой на второй адрес Telegram, который
    # с прода не режут; приложение переключается само
    # (`Support\Routes`). Проверка — из контейнера, до самого Telegram: открытый порт ещё ничего не значит — его держит sshd,
    # даже когда дальше не дойти. Беда — только когда не отвечает ни один путь.
    degraded=()
    local tg_ok=0 route
    for route in zurich:9443 zurich:9445 149.154.167.220:443; do
        c="$(docker exec xcar-app-1 curl -sS -m 8 -o /dev/null -w '%{http_code}' --connect-to "api.telegram.org:443:$route" https://api.telegram.org/ 2>/dev/null)"
        if [ -n "$c" ] && [ "$c" != 000 ]; then tg_ok=1; else degraded+=("путь $route до Telegram не отвечает"); fi
    done
    [ $tg_ok = 1 ] || problems+=("Telegram недоступен: не отвечают оба туннеля и прямой путь")
    # WhatsApp — служба в Цюрихе теми же туннелями (9444, 9446): на связи, вошла, в группе. Без WHATSAPP_VIA молчит.
    for route in zurich:9444 zurich:9446; do
        c="$(docker exec xcar-app-1 curl -sS -m 8 -o /dev/null -w '%{http_code}' "http://$route/status" 2>/dev/null)"
        [ -n "$c" ] && [ "$c" != 000 ] || degraded+=("путь $route до WhatsApp не отвечает")
    done
    local w
    w="$(docker exec xcar-app-1 php artisan whatsapp:status 2>&1)" || problems+=("WhatsApp: ${w:-не отвечает}")
    # Зона xcar.ru — у Amazon Route 53 (zurich/edge/route53.py). 21.12.2026 владелец спрашивал, не режут ли нас операторы
    # за Амазон: нет, телефон спрашивает DNS своего оператора, и запросы с мобильного МегаФона доходили. Если РКН закроет
    # Амазон, xcar.ru перестанут находить по всей России, с Wi-Fi тоже. Поэтому спрашиваем серверы зоны отсюда, из СПб:
    # не ответил ни один — беда (план Б в памяти проекта, xcar-vpn-network: NS на DNS RU-CENTER). Яндекс DNS должен
    # вести Россию туда же, куда зона: чужой адрес значит, что русских увело на вход за границей, а его операторы режут.
    # Россия и заграница могут получать разные адреса (`SPB_RU` в route53.py, опыт 21.12.2026). Зону спрашиваем от имени сети Яндекса
    # (`+subnet`): иначе ответ зависел бы от того, где Амазон числит исходящий адрес прода (200.169.180.17 по реестру — США),
    # и сторож звал бы владельца каждые 5 минут из-за своей же географии.
    local ns zone_ip='' ya_ip
    for ns in ns-1470.awsdns-55.org ns-2036.awsdns-62.co.uk ns-441.awsdns-55.com ns-678.awsdns-20.net; do
        zone_ip="$(dig +short +time=3 +tries=1 +subnet=77.88.8.0/24 "@$ns" xcar.ru A 2>/dev/null | grep -m1 -E '^[0-9.]+$')"
        [ -n "$zone_ip" ] && break
    done
    if [ -z "$zone_ip" ]; then
        problems+=("DNS Амазона не отвечает из России, xcar.ru не найти")
    else
        ya_ip="$(dig +short +time=3 +tries=1 @77.88.8.8 xcar.ru A 2>/dev/null | grep -m1 -E '^[0-9.]+$')"
        # Входов для России два (`zurich/edge/russia.sh`): прод и ВМ Яндекса. В режиме `half` ответы разные, и это не беда.
        local known=" 94.228.124.57 84.201.172.181 51.250.40.78 "
        [ -z "$ya_ip" ] || [[ "$known" == *" $ya_ip "* ]] || problems+=("Яндекс DNS ведёт Россию на $ya_ip, а зона на $zone_ip")
    fi
}
probe
if [ ${#problems[@]} -gt 0 ]; then sleep 45; probe; fi

# Общий сертификат (`SITE_TLS=cert`) продлевает zurich за месяц до срока (xcar-cert.timer), Caddy берёт его при выкладке. Осталось
# меньше двух недель — что-то из этого не сработало.
if ! echo | openssl s_client -connect 127.0.0.1:443 -servername crm.xcar.ru 2>/dev/null | openssl x509 -noout -checkend $((14 * 86400)) >/dev/null 2>&1; then
    problems+=("сертификату сайта меньше двух недель (zurich/cert.sh, потом выкладка)")
fi

use="$(df --output=pcent / | tail -1 | tr -dc 0-9)"
[ "${use:-0}" -lt 80 ] || problems+=("корневой диск занят на ${use}%")
if mountpoint -q "$DATA"; then
    use="$(df --output=pcent "$DATA" | tail -1 | tr -dc 0-9)"
    [ "${use:-0}" -lt 80 ] || problems+=("диск данных занят на ${use}%")
else
    problems+=("диск данных $DATA не смонтирован")
fi

# Ночной бэкап ставит отметку после снимка файлов в S3.
last="$(cat "$DATA/backups/last-ok" 2>/dev/null || echo 0)"
[ $(( $(date +%s) - last )) -lt $((26 * 3600)) ] || problems+=("бэкап в S3 старше суток")
# Отметка ставится до ротации и журналов: с 02.12 по 21.12.2026 ротация падала каждую ночь, а сторож молчал.
systemctl is-failed --quiet xcar-backup.service && problems+=("ночной бэкап упал, journalctl -u xcar-backup")

sql() { docker exec xcar-postgres-1 psql -U "$(sed -nE 's/^DB_USERNAME=(.*)$/\1/p' "$ROOT/env/.env.app")" -d "$(sed -nE 's/^DB_DATABASE=(.*)$/\1/p' "$ROOT/env/.env.app")" -tAc "$1" 2>/dev/null; }
# Упавшая задача — событие, а не состояние сайта: о каждой новой — одно сообщение с её именем, без «снова всё в
# порядке» следом. Прежде считалось «упавших задач: N», и одна упавшая напоминала о себе каждый час неделю, пока
# её не убирала уборка (storage:gc, 7 дней). Последний виденный номер — на диске: /run чистится перезагрузкой.
failed_seen=/var/lib/xcar-check.failed-id
failed_max="$(sql 'select coalesce(max(id), 0) from failed_jobs')"
failed_new=''
if [ -n "$failed_max" ]; then
    failed_prev="$(cat $failed_seen 2>/dev/null || echo "$failed_max")"
    if [ "$failed_max" -gt "$failed_prev" ] 2>/dev/null; then
        failed_new="$(sql "select string_agg(distinct reverse(split_part(reverse(payload::json->>'displayName'), chr(92), 1)), ', ') from failed_jobs where id > $failed_prev")"
    fi
fi

report() {
    echo "корень: $(df -h / | awk 'NR==2{print $3 " из " $2}'); docker — $(docker system df --format '{{.Type}} {{.Size}}' 2>/dev/null | paste -sd, - | sed 's/,/, /g')"
    echo "данные: $(df -h "$DATA" | awk 'NR==2{print $3 " из " $2}'); hot: $(du -sh /srv/xcar/hot 2>/dev/null | cut -f1); база: $(du -sh /srv/xcar/pg 2>/dev/null | cut -f1)"
    (cd "$DATA" && du -sh media private cache backups storage 2>/dev/null | awk '{printf "    %-9s %s\n", $2, $1}')
    (cd "$ROOT/current/deploy" && docker compose exec -T app php artisan storage:report 2>/dev/null)
}

# Тревоги — только главному администратору (TELEGRAM_CHAT_ID — чат Дмитрия; 03.11.2026, владелец: «все ошибки только мне»).
# К Telegram — первым живым путём: туннель Цюриха, туннель прода, напрямую на второй адрес Telegram, по IPv6 и IPv4 (блокировка неполная) — лёгший
# путь не мешает сказать о себе.
telegram() {
    local token chat args via
    token="$(env_value TELEGRAM_BOT_TOKEN)"; chat="$(env_value TELEGRAM_CHAT_ID)"
    [ -n "$token" ] && [ -n "$chat" ] || return 1
    args=(-sS -m 10 -o /dev/null "https://api.telegram.org/bot$token/sendMessage" --data-urlencode "chat_id=$chat" --data-urlencode "text=$1")
    for via in 172.18.0.1:9443 172.18.0.1:9445 149.154.167.220:443; do curl --connect-to "api.telegram.org:443:$via" "${args[@]}" 2>/dev/null && return 0; done
    curl -6 "${args[@]}" 2>/dev/null || curl -4 "${args[@]}"
}
stamp=/run/xcar-check.last

if [ -n "$failed_new" ]; then
    echo "xcar: упала задача $failed_new"
    if [ "${1:-}" = "--telegram" ]; then
        telegram "xcar: упала задача $failed_new (php artisan queue:failed)" && echo "$failed_max" > $failed_seen
    fi
elif [ -n "$failed_max" ] && [ "${1:-}" = "--telegram" ]; then
    echo "$failed_max" > $failed_seen
fi

# Один путь лёг, второй работает — заметка не чаще раза в 6 часов (на одну и ту же), без «снова в порядке».
if [ ${#degraded[@]} -gt 0 ]; then
    note="xcar: $(printf '%s; ' "${degraded[@]}")работает запасной"
    echo "$note"
    notestamp=/run/xcar-check.degraded
    if [ "${1:-}" = "--telegram" ] && [ ${#problems[@]} -eq 0 ] && { [ "$(cat $notestamp 2>/dev/null)" != "$note" ] || [ -n "$(find $notestamp -mmin +360 2>/dev/null)" ]; }; then
        telegram "$note" && echo "$note" > $notestamp
    fi
fi

# У оператора застревают ответы сервера (16.12.2026, МегаФон: соединение встаёт, а наш ответ не доходит, у людей «время
# ожидания истекло»; в журнал запросов это не попадает). Сторож `tcp-watch.py` снимает соединения раз в минуту; заметка —
# не чаще раза в 6 часов на тех же операторов. С 21.12.2026 сторож видит и обрезанное приветствие клиента (виды `hello`, `silent`),
# поэтому заголовок — «застревают подключения», а не «не доходят ответы»: что именно, пишет скобка.
# С 23.12.2026 люди идут через ВМ Яндекса (о ней — `yandex/alert.sh`), здесь — только кто попал на наш сервер напрямую; замер вычтен.
netraw="$(python3 "$(dirname "$0")/tcp-watch.py" --alert 2>/dev/null)"
netnote="$(printf '%s' "$netraw" | paste -sd ';' | sed 's/;/; /g')"
if [ -n "$netnote" ]; then
    echo "xcar, вход на нашем сервере: у оператора застревают подключения. $netnote"
    netkey="$(printf '%s\n' "$netraw" | cut -d, -f1 | sort | paste -sd ' ')"
    netstamp=/run/xcar-check.net
    if [ "${1:-}" = "--telegram" ] && { [ "$(cat $netstamp 2>/dev/null)" != "$netkey" ] || [ -n "$(find $netstamp -mmin +360 2>/dev/null)" ]; }; then
        telegram "xcar, вход на нашем сервере: у оператора застревают подключения. $netnote. Подробно покажет python3 /srv/xcar/current/deploy/tcp-watch.py --now" \
            && echo "$netkey" > $netstamp
    fi
fi

if [ ${#problems[@]} -eq 0 ]; then
    echo "xcar: всё в порядке"
    if [ "${1:-}" = "--telegram" ]; then
        # Беда прошла — сказать об этом один раз.
        [ -s $stamp ] && telegram "xcar: снова всё в порядке" && rm -f $stamp
    else
        report
    fi
    exit 0
fi
msg="xcar: $(printf '%s; ' "${problems[@]}")"
echo "$msg"
if [ "${1:-}" = "--telegram" ]; then
    # Не чаще раза в час на одну и ту же беду.
    last="$(cat $stamp 2>/dev/null || echo)"
    if [ "$last" != "$msg" ] || [ "$(find $stamp -mmin +60 2>/dev/null)" ]; then
        telegram "$msg" && echo "$msg" > $stamp
    fi
fi
exit 1
