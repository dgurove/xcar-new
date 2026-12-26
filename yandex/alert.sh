#!/usr/bin/env bash
# Тревога о входах через Яндекс (22.12.2026; две ВМ — 26.12.2026): ВМ не отвечает или у оператора застревают подключения — владельцу в
# Telegram, не чаще раза в 6 часов на то же самое, и один раз — что снова в порядке. Прод о людях, что идут через ВМ, не знает:
# застревают они на ней. Таймер на zurich — раз в 10 минут. О лёгшей запасной говорим тоже: без неё основная снова одна.
set -uo pipefail
MAIN=84.201.172.181 SPARE=51.250.40.78 PROD=94.228.124.57
state=~/.local/state/xcar-yandex; mkdir -p "$state"
say() { # ключ, что (повтор того же — не чаще раза в 6 часов), текст
    if [ "$(cat "$state/$1" 2>/dev/null)" = "$2" ] && [ -z "$(find "$state/$1" -mmin +360)" ]; then return; fi
    printf '%s\n' "$3" | ~/bin/tg-send && printf '%s' "$2" > "$state/$1"
}
up() { curl -fsS -o /dev/null -m 15 --connect-to "::$1:443" https://crm.xcar.ru/up 2>/dev/null; }
# Куда людей ведёт DNS прямо сейчас — спрашиваем у зоны, а не выводим из того, кто лежит: Россию могли переключить руками (`russia.sh`).
leads() {
    case "$(dig +short +time=3 +tries=2 +subnet=77.88.8.0/24 @ns-1470.awsdns-55.org crm.xcar.ru A 2>/dev/null | grep -m1 -E '^[0-9.]+$')" in
        "$MAIN") echo 'людей DNS ведёт на основной' ;;
        "$SPARE") echo 'людей DNS ведёт на запасной' ;;
        "$PROD") echo 'людей DNS ведёт на прежний вход, там часть операторов режет' ;;
        *) echo 'куда ведёт DNS, узнать не вышло' ;;
    esac
}

# Сначала — отвечают ли входы: зависшая ВМ не должна съесть время до этого вопроса (ревью 26.12.2026). Дважды с паузой: выкладка прода —
# двадцать секунд, это не беда входа. Прод лежит сам — о нём скажет `check.sh`, метку прежней аварии тогда не трогаем.
down=()
for ip in $MAIN $SPARE; do up "$ip" || down+=("$ip"); done
if [ ${#down[@]} -gt 0 ]; then
    sleep 60
    still=()
    for ip in "${down[@]}"; do up "$ip" || still+=("$ip"); done
    down=(${still[@]+"${still[@]}"})
fi
if [ ${#down[@]} -eq 0 ]; then
    if [ -s "$state/down" ]; then printf 'xcar: входы через Яндекс снова отвечают, %s\n' "$(leads)" | ~/bin/tg-send && rm -f "$state/down"; fi
elif up $PROD; then
    case "${down[*]}" in
        "$MAIN") text="основной вход через Яндекс ($MAIN) не отвечает" ;;
        "$SPARE") text="запасной вход через Яндекс ($SPARE) не отвечает" ;;
        *) text='не отвечают оба входа через Яндекс' ;;
    esac
    say down "${down[*]}" "xcar: $text, $(leads)"
fi

for ip in $MAIN $SPARE; do
    # Свой срок на всю команду: подключение есть, а команда на ВМ висит — `ConnectTimeout` тут не поможет.
    raw=$(timeout 25 ssh -o BatchMode=yes -o ConnectTimeout=10 "claude@$ip" 'sudo XCAR_CONTAINER= XCAR_LOGS=/var/log/xcar python3 /opt/xcar/tcp-watch.py --alert') || continue
    [ -n "$raw" ] || continue
    say "net-$ip" "$(printf '%s\n' "$raw" | cut -d, -f1 | sort | paste -sd ' ')" "xcar, вход через Яндекс $ip: у оператора застревают подключения. $(printf '%s' "$raw" | paste -sd ';' | sed 's/;/; /g')"
done
exit 0
