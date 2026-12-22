#!/usr/bin/env bash
# Тревога о запасном входе (22.12.2026): у оператора застревают подключения к ВМ Яндекса или она не отвечает — владельцу в Telegram, не
# чаще раза в 6 часов на то же самое. Прод о людях, что идут через ВМ, не знает: застревают они на ней. Таймер на zurich — раз в 10 минут.
set -euo pipefail
VM="${VM:-claude@84.201.172.181}"
state=~/.local/state/xcar-yandex; mkdir -p "$state"
say() { # ключ, текст
    [ "$(cat "$state/$1" 2>/dev/null)" = "$2" ] && [ -z "$(find "$state/$1" -mmin +360)" ] && return
    printf '%s\n' "$3" | ~/bin/tg-send && printf '%s' "$2" > "$state/$1"
}
if raw=$(ssh -o BatchMode=yes -o ConnectTimeout=15 "$VM" 'sudo XCAR_CONTAINER= XCAR_LOGS=/var/log/xcar python3 /opt/xcar/tcp-watch.py --alert'); then
    [ -z "$raw" ] || say net "$(printf '%s\n' "$raw" | cut -d, -f1 | sort | paste -sd ' ')" "xcar, вход через Яндекс: у оператора застревают подключения. $(printf '%s' "$raw" | paste -sd ';' | sed 's/;/; /g')"
fi
# Дважды с паузой: выкладка прода — двадцать секунд, это не беда входа.
up() { curl -fsS -o /dev/null -m 15 --connect-to ::84.201.172.181:443 https://crm.xcar.ru/up 2>/dev/null; }
up || { sleep 60; up; } || { curl -fsS -o /dev/null -m 15 --connect-to ::94.228.124.57:443 https://crm.xcar.ru/up 2>/dev/null \
    && say down down 'xcar: вход через Яндекс не отвечает, прод живой. DNS сам вернёт Россию на прод, проверить — zurich/edge/russia.sh'; }
exit 0
