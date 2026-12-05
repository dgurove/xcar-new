#!/usr/bin/env bash
# Привязка WhatsApp по QR (05.12.2026, владелец: «скидывай qr код»): служба встаёт, `xcar-whatsapp qr` рисует коды, первый уходит
# владельцу в Telegram фото через бота ccgram, каждый новый (раз в 20 с) подменяет его в том же сообщении. Привязали —
# фото убирается, служба снова запущена. Сканировать с другого экрана: WhatsApp → Связанные устройства → Привязка устройства.
set -uo pipefail
set -a; . ~/.ccgram/.env; set +a
api="https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}"
chat="${ALLOWED_USERS%%,*}"
caption="QR для WhatsApp: Настройки → Связанные устройства → Привязка устройства. Код сам обновляется каждые 20 с"

systemctl --user stop xcar-whatsapp
rm -f ~/.local/state/xcar-whatsapp/stopped
msg=""
while read -r png; do
    # Предупреждения whatsmeow тоже идут в stdout — картинка только строкой с путём к ней.
    [[ $png == /*qr.png && -f $png ]] || { echo "$png"; continue; }
    if [ -z "$msg" ]; then
        msg=$(curl -fsS "$api/sendPhoto" -F "chat_id=$chat" -F "caption=$caption" -F "photo=@$png" | sed -n 's/.*"message_id":\([0-9]*\).*/\1/p')
    else
        curl -fsS -o /dev/null "$api/editMessageMedia" -F "chat_id=$chat" -F "message_id=$msg" \
            -F "media={\"type\":\"photo\",\"media\":\"attach://qr\",\"caption\":\"$caption\"}" -F "qr=@$png"
    fi
    echo "QR отправлен ($(date +%T))"
done < <(~/.local/bin/xcar-whatsapp qr; echo "exit $?" >&2)
[ -n "$msg" ] && curl -fsS -o /dev/null "$api/deleteMessage" -d "chat_id=$chat" -d "message_id=$msg"
rm -f ~/.local/state/xcar-whatsapp/qr.png
systemctl --user start xcar-whatsapp
sleep 5
systemctl --user --no-pager status xcar-whatsapp | head -3
