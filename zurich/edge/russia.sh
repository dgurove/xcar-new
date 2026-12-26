#!/usr/bin/env bash
# Куда вести Россию и остальные страны, кроме ОАЭ и Польши: прод, пополам или ВМ Яндекса (`yandex/README.md`). Расходится за 5 минут
# (TTL 300). Остальные — вместе с Россией с 23.12.2026: русский с DNS Google или Cloudflare для Route 53 иностранец.
#   ./zurich/edge/russia.sh                    # как сейчас
#   ./zurich/edge/russia.sh prod|half|yandex   # переключить; откат — prod
set -euo pipefail
cd "$(dirname "$0")"
export AWS_SHARED_CREDENTIALS_FILE=~/.config/xcar-edge/aws AWS_REGION=us-east-1
aws=~/.local/bin/aws
read -r Z HC < ~/.config/xcar-edge/ids
show() { $aws route53 list-resource-record-sets --hosted-zone-id "$Z" --query "ResourceRecordSets[?Name=='ru.xcar.ru.' || Name=='ya.xcar.ru.'].[Name,SetIdentifier,ResourceRecords[0].Value || AliasTarget.DNSName,Weight || Failover]" --output text; }
[ $# = 0 ] && { show; exit; }
if [ "$1" != prod ]; then
    # Людей ведём только на живой вход — хватит одной ВМ из двух: на какую, решает пара `ya` по проверкам Route 53. Требовать обе нельзя:
    # переключают как раз в аварию (ревью 26.12.2026).
    alive=0
    for ip in 84.201.172.181 51.250.40.78; do
        if curl -fsS -m 15 -o /dev/null --resolve crm.xcar.ru:443:$ip https://crm.xcar.ru/up; then alive=$((alive + 1)); else echo "внимание: вход $ip не отвечает" >&2; fi
    done
    [ $alive -gt 0 ] || { echo 'стоп: не отвечает ни одна ВМ Яндекса' >&2; exit 1; }
fi
b=$(mktemp); trap 'rm -f "$b"' EXIT
python3 route53.py "$Z" "$HC" --russia="$1" | python3 -c "
import json, sys
b = json.load(sys.stdin); b['Comment'] = 'xcar.ru: Russia $1'
# Доли (ru), пара ВМ (ya) и те, кто на них смотрит (edge: Россия и остальные): первый запуск заводит записи, дальше меняются только доли.
b['Changes'] = [c for c in b['Changes'] if c['ResourceRecordSet']['Name'] in ('ru.xcar.ru.', 'ya.xcar.ru.') or c['ResourceRecordSet'].get('SetIdentifier') in ('russia', 'others')]
json.dump(b, sys.stdout)" > "$b"
$aws route53 change-resource-record-sets --hosted-zone-id "$Z" --change-batch "file://$b" --query ChangeInfo.Status --output text
show
