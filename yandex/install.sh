#!/usr/bin/env bash
# Ставит запасной вход на ВМ Яндекса (README.md). Повторный запуск безопасен. Живых людей не трогает, пока Россия на проде.
set -euo pipefail
cd "$(dirname "$0")"
VM="${VM:-claude@84.201.172.181}"
tar -c edge systemd -C ../deploy tcp-watch.py | ssh "$VM" 'set -e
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
    sudo systemctl restart caddy; sudo systemctl enable -q haproxy; sudo systemctl restart haproxy
    sudo systemctl enable -q --now xcar-tcp-watch.timer
    rm -r "$d"; sleep 2; systemctl is-active caddy haproxy xcar-tcp-watch.timer; sudo ss -ltnp | grep -E ":(80|443|8080|8443) " | awk "{print \$4, \$6}"'
