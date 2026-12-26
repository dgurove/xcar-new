#!/usr/bin/env bash
# Тревога о входах через Яндекс (22.12.2026; две ВМ — 26.12.2026): у оператора застревают подключения или ВМ не отвечает — владельцу в
# Telegram, не чаще раза в 6 часов на то же самое. Прод о людях, что идут через ВМ, не знает: застревают они на ней. Таймер на zurich —
# раз в 10 минут. О лёгшей запасной говорим тоже: без неё основная снова одна.
set -euo pipefail
MAIN=84.201.172.181 SPARE=51.250.40.78
state=~/.local/state/xcar-yandex; mkdir -p "$state"
say() { # ключ, что (повтор того же — не чаще раза в 6 часов), текст
    [ "$(cat "$state/$1" 2>/dev/null)" = "$2" ] && [ -z "$(find "$state/$1" -mmin +360)" ] && return
    printf '%s\n' "$3" | ~/bin/tg-send && printf '%s' "$2" > "$state/$1"
}
up() { curl -fsS -o /dev/null -m 15 --connect-to "::$1:443" https://crm.xcar.ru/up 2>/dev/null; }
for ip in $MAIN $SPARE; do
    if raw=$(ssh -o BatchMode=yes -o ConnectTimeout=15 "claude@$ip" 'sudo XCAR_CONTAINER= XCAR_LOGS=/var/log/xcar python3 /opt/xcar/tcp-watch.py --alert') && [ -n "$raw" ]; then
        say "net-$ip" "$(printf '%s\n' "$raw" | cut -d, -f1 | sort | paste -sd ' ')" "xcar, вход через Яндекс $ip: у оператора застревают подключения. $(printf '%s' "$raw" | paste -sd ';' | sed 's/;/; /g')"
    fi
done
# Дважды с паузой: выкладка прода — двадцать секунд, это не беда входа. Прод лежит сам — о нём скажет `check.sh`.
down=(); for ip in $MAIN $SPARE; do up $ip || down+=("$ip"); done
if [ ${#down[@]} -gt 0 ]; then
    sleep 60; still=(); for ip in "${down[@]}"; do up "$ip" || still+=("$ip"); done
    if [ ${#still[@]} -gt 0 ] && up 94.228.124.57; then
        case "${still[*]}" in
            "$MAIN") text="основной вход через Яндекс ($MAIN) не отвечает, DNS ведёт людей на запасной $SPARE" ;;
            "$SPARE") text="запасной вход через Яндекс ($SPARE) не отвечает, люди идут через основной" ;;
            *) text='не отвечают оба входа через Яндекс, DNS ведёт людей на прод, там часть операторов режет' ;;
        esac
        say down "${still[*]}" "xcar: $text"
    fi
fi
exit 0
