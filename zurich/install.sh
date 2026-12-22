#!/usr/bin/env bash
# Ставит на zurich туннель и службу WhatsApp (README.md). Повторный запуск безопасен.
set -euo pipefail
cd "$(dirname "$0")"
PROD=94.228.124.57
[ -f ~/.ssh/xcar_tunnel ] || ssh-keygen -q -t ed25519 -N '' -C xcar-tunnel@zurich -f ~/.ssh/xcar_tunnel
# Служба ходит с BatchMode: без ключа прода в known_hosts она молча падала бы по кругу. Сверьте отпечаток с выводом
# `ssh xcar-next ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`.
if ! ssh-keygen -F "$PROD" >/dev/null; then
    ssh-keyscan -t ed25519 "$PROD" 2>/dev/null >> ~/.ssh/known_hosts
    ssh-keygen -lf <(ssh-keygen -F "$PROD" | grep -v '^#' | cut -d' ' -f2-)
fi

# Второй путь — туннель, который держит прод (`deploy/server-setup.sh tunnel-out`): его ключу здесь можно только два
# проброса — до Telegram (IPv4) и до службы WhatsApp — и с 10.12.2026 слушать 127.0.0.1:18443 и :18080 (вход для VPN,
# путь b, `server-setup.sh edge-out`). Ни оболочки, ни команд, ни агента. Строку ключа пишем заново: права меняются.
OUT="restrict,port-forwarding,command=\"/bin/false\",permitopen=\"149.154.166.110:443\",permitopen=\"127.0.0.1:9480\",permitlisten=\"127.0.0.1:18443\",permitlisten=\"127.0.0.1:18080\" $(cat xcar_out.pub)"
install -d -m 700 ~/.ssh
touch ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys
KEY="$(cut -d' ' -f2 xcar_out.pub)"
{ grep -vF "$KEY" ~/.ssh/authorized_keys || true; echo "$OUT"; } > ~/.ssh/authorized_keys.new
chmod 600 ~/.ssh/authorized_keys.new && mv ~/.ssh/authorized_keys.new ~/.ssh/authorized_keys

# WhatsApp: собрать (Go — ~/.local/go), ключ для прода и пустая группа — один раз.
GO=~/.local/go/bin/go
if [ -x "$GO" ]; then
    mkdir -p ~/.local/bin
    nice -n 10 "$GO" build -C whatsapp -trimpath -ldflags='-s -w' -o ~/.local/bin/xcar-whatsapp .
else
    echo "Go нет в ~/.local/go — xcar-whatsapp не собран" >&2
fi
ENV=~/.config/xcar-whatsapp/env
if [ ! -f "$ENV" ]; then
    install -d -m 700 ~/.config/xcar-whatsapp
    ( umask 077; printf 'TOKEN=%s\nTARGET=\n' "$(openssl rand -hex 24)" > "$ENV" )
fi

mkdir -p ~/.config/systemd/user
cp systemd/*.service systemd/*.timer ~/.config/systemd/user/
systemctl --user daemon-reload
systemctl --user enable xcar-tunnel xcar-whatsapp xcar-edge
systemctl --user enable --now xcar-cert.timer xcar-yandex-alert.timer
systemctl --user restart xcar-tunnel xcar-edge
systemctl --user --no-pager status xcar-tunnel | head -5

# Вход для VPN (README.md): HAProxy на 80 и 443. На 443 до него был telemt — он должен слушать 127.0.0.1:8443.
docker compose -f edge/compose.yaml up -d
# Не привязанной службе подключаться не к чему: сначала `xcar-whatsapp pair <номер>`.
if [ -f ~/.local/share/xcar-whatsapp/session.db ]; then
    systemctl --user restart xcar-whatsapp
    systemctl --user --no-pager status xcar-whatsapp | head -5
else
    echo "WhatsApp не привязан: ~/.local/bin/xcar-whatsapp pair <номер>, потом systemctl --user start xcar-whatsapp"
fi
