#!/usr/bin/env bash
# Ставит вход на ВМ Яндекса (README.md): `./yandex/install.sh` — основная, `./yandex/install.sh spare` — запасная.
# Повторный запуск безопасен: HAProxy перечитывает настройки, открытые соединения людей доживают в прежнем процессе.
set -euo pipefail
cd "$(dirname "$0")"
# Имена замера ведут на запасную ВМ: Caddy (сертификаты для них) нужен только там. Роль — одним словом, а не отдельной переменной:
# забытая `PROBE=1` молча гасила бы на запасной замер.
case "${1:-main}" in
    main) VM=claude@84.201.172.181 PROBE=0 ;;
    spare) VM=claude@51.250.40.78 PROBE=1 ;;
    *) echo "какая ВМ: main (основная) или spare (запасная)" >&2; exit 2 ;;
esac
tar -c edge systemd -C ../deploy tcp-watch.py | ssh "$VM" "PROBE=$PROBE"' ; set -e
    d=$(mktemp -d); tar -x -C "$d"
    sudo apt-get install -y -qq haproxy >/dev/null
    sudo install -d /opt/xcar /var/log/xcar /var/lib/xcar
    sudo install -m 644 "$d/tcp-watch.py" /opt/xcar/tcp-watch.py
    sudo install -m 644 "$d"/systemd/* /etc/systemd/system/
    sudo caddy validate --config "$d/edge/Caddyfile" --adapter caddyfile >/dev/null 2>&1
    sudo haproxy -c -q -f "$d/edge/haproxy.cfg"
    sudo install -m 644 "$d/edge/Caddyfile" /etc/caddy/Caddyfile
    sudo install -m 644 "$d/edge/haproxy.cfg" /etc/haproxy/haproxy.cfg
    # Как у прода (`deploy/compose.yaml`): проба MTU с полом 1024.
    printf "net.ipv4.tcp_mtu_probing=1\nnet.ipv4.tcp_mtu_probe_floor=1024\n" | sudo tee /etc/sysctl.d/60-xcar.conf >/dev/null
    sudo sysctl -q -p /etc/sysctl.d/60-xcar.conf
    for p in 22 80 443; do sudo ufw allow $p/tcp >/dev/null; done; sudo ufw --force enable >/dev/null
    sudo systemctl daemon-reload
    # Сначала Caddy освобождает 80 и 443, потом их занимает HAProxy.
    if [ "$PROBE" = 1 ]; then sudo systemctl enable -q caddy; sudo systemctl restart caddy; else sudo systemctl disable -q --now caddy; fi
    sudo systemctl enable -q haproxy; sudo systemctl reload-or-restart haproxy
    sudo systemctl enable -q --now xcar-tcp-watch.timer
    rm -r "$d"; sleep 2; systemctl is-active haproxy xcar-tcp-watch.timer; sudo ss -ltnp | grep -E ":(80|443|8080|8443) " | awk "{print \$4, \$6}"'
