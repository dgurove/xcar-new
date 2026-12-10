#!/bin/sh
# Вход для VPN на Цюрихе (README.md): то, что требует root. Запускать один раз: sudo sh ~/projects/xcar-new/zurich/edge/setup-root.sh
set -e
# :80 — переадресация на https и проверки Let's Encrypt для xcar (443 уже открыт для telemt).
ufw allow 80/tcp comment 'xcar edge http'
# Туннель b держит прод (ssh -R): оборванная без прощания сессия держала бы 18443, и новая не встала бы. Через 45 с тишины
# sshd её закрывает. Живым сессиям это ничего не меняет.
cat > /etc/ssh/sshd_config.d/30-xcar-edge.conf <<'CONF'
ClientAliveInterval 15
ClientAliveCountMax 3
CONF
sshd -t && systemctl reload ssh
ufw status | grep -E '^(80|443)/tcp'
echo OK
