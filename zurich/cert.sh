#!/usr/bin/env bash
# Один сертификат на все имена сайта (22.12.2026, notes/vpn-dostup-2026-12-01.md). У каждого имени был свой, и чат со сделкой
# CRM в шторке открывал второе соединение; с общим сертификатом и общим адресом браузер вправе ехать по первому. Лишние
# соединения замораживают iPhone в мобильных сетях. Выпуск — через DNS (Route 53): Caddy здесь ни при чём, ключ зоны на прод не
# едет. Цепочка — до ISRG Root X1: Root YE нет у Apple. probe.xcar.ru в список не входит: замеру нужно своё соединение.
#
#   ./zurich/cert.sh        # выпустить или продлить (само решает, пора ли) и отдать проду
#
# Таймер — xcar-cert.timer (`install.sh`), раз в сутки. Caddy читает файл при запуске, то есть при ближайшей выкладке:
# продлеваем за месяц до срока, а срок того, что отдаёт сайт, сторожит `deploy/check.sh`.
set -euo pipefail
NAMES=xcar.ru,crm.xcar.ru,park.xcar.ru,logistics.xcar.ru,garage.xcar.ru,log.xcar.ru,l.xcar.ru,go.xcar.ru,partner.xcar.ru,b2b.xcar.ru,chat.xcar.ru,mail.xcar.ru,pay.xcar.ru,tasks.xcar.ru
HOME_DIR=~/.config/xcar-edge/lego
export AWS_SHARED_CREDENTIALS_FILE=~/.config/xcar-edge/aws AWS_REGION=us-east-1
AWS_HOSTED_ZONE_ID="$(cut -d' ' -f1 ~/.config/xcar-edge/ids)"; AWS_HOSTED_ZONE_ID="${AWS_HOSTED_ZONE_ID##*/}"; export AWS_HOSTED_ZONE_ID
umask 077
~/bin/lego run --path "$HOME_DIR" --accept-tos --email proverka@xcar.ru --key-type EC256 --dns route53 \
    --preferred-chain 'ISRG Root X1' --renew-days 30 --no-random-sleep --force-cert-domains -d "$NAMES"
crt="$HOME_DIR/certificates/xcar.ru.crt" key="$HOME_DIR/certificates/xcar.ru.key"
# Проду — только годное: ключ от этого сертификата, все имена на месте, цепочка до ISRG Root X1.
[ "$(openssl x509 -in "$crt" -noout -pubkey)" = "$(openssl pkey -in "$key" -pubout)" ]
for n in ${NAMES//,/ }; do openssl x509 -in "$crt" -noout -ext subjectAltName | tr ', ' '\n\n' | grep -qx "DNS:$n"; done
openssl crl2pkcs7 -nocrl -certfile "$crt" | openssl pkcs7 -print_certs -noout | grep '^issuer' | tail -1 | grep -q 'ISRG Root X1'
tar -C "$HOME_DIR/certificates" -c xcar.ru.crt xcar.ru.key | ssh "${SSH_HOST:-xcar-next}" 'set -e
    d=/srv/xcar/env/tls; mkdir -p -m 700 $d/new; tar -x --no-same-owner -C $d/new
    cmp -s $d/new/xcar.ru.crt $d/site.crt && { rm -r $d/new; echo "на проде тот же"; exit 0; }
    mv $d/new/xcar.ru.key $d/site.key; mv $d/new/xcar.ru.crt $d/site.crt; rmdir $d/new
    # Caddy в контейнере — www-data (33): ключ, доступный только root, он не прочтёт и не стартует.
    chown -R 33:33 $d; chmod 700 $d; chmod 400 $d/site.key $d/site.crt; echo "на прод положен, встанет с выкладкой"'
