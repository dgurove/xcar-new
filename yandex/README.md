# Вход xcar через ВМ в Яндекс Облаке (22.12.2026)

Мобильные сети (МегаФон, Билайн) и Ловител по временам замораживают новые соединения iPhone с адресом прода, а к Яндексу в ту же
минуту пускают (`notes/vpn-dostup-2026-12-01.md`). **С 22.12.2026 22:07 МСК через него идёт вся Россия** (`russia.sh yandex`).
С 23.12.2026 09:10 МСК — и все остальные страны, кроме ОАЭ и Польши (они через Цюрих): русских с DNS Google, Cloudflare и Quad9
Route 53 считал иностранцами и вёл на прод.
**С 23.12.2026 это постоянный вход, решение владельца: ВМ не удалять и не останавливать, облако вовремя оплачивать.** Запасной теперь —
прод: ВМ не отвечает — Route 53 сам ведёт туда, но часть операторов там режет.
Тревога — `alert.sh`, таймер `xcar-yandex-alert.timer` на zurich.

    телефон ──TLS──▶ 84.201.172.181:443 (HAProxy) ── PROXY v2 ──▶ прод 94.228.124.57:443 (Caddy)
                      имена замера (vmw-probe, w1…w5) ──▶ Caddy на самой ВМ, 127.0.0.1:8443 (замер выключен 23.12.2026)

- TLS на ВМ не расшифровывается, ключей и данных там нет. Адрес человека прод берёт из PROXY (`deploy/Caddyfile`, `allow`).
- ВМ `vmw-probe` (каталог `xcar`, `yc --profile xcar-edge`), адрес статический (`vm-try`), вход `ssh claude@84.201.172.181`.
- Поставить или обновить: `./yandex/install.sh`.

## Переключить Россию

    ./zurich/edge/russia.sh          # как сейчас
    ./zurich/edge/russia.sh half     # половина на Яндекс: честное сравнение двух входов в одно время
    ./zurich/edge/russia.sh yandex   # вся Россия
    ./zurich/edge/russia.sh prod     # откат

Остальные страны переключаются вместе с Россией. Расходится за 5 минут. ВМ не отвечает на проверку Route 53 (ID — `~/.config/xcar-edge/ids-yandex`) — все сами уходят на прод.

## Проверить и сравнить

    curl -s -o /dev/null -w '%{http_code}\n' --resolve crm.xcar.ru:443:84.201.172.181 https://crm.xcar.ru/up
    ssh claude@84.201.172.181 'sudo XCAR_CONTAINER= XCAR_LOGS=/var/log/xcar python3 /opt/xcar/tcp-watch.py --report --hours 8'
    ssh xcar-next 'python3 /srv/xcar/current/deploy/tcp-watch.py --report --hours 8'
    ssh claude@84.201.172.181 'sudo journalctl -u haproxy --since -1h | grep NOSRV'   # приветствие не дошло целиком

Соединения через ВМ в сводке прода идут как «прочие» (адрес ВМ), застревания у людей видны только в сводке самой ВМ.
