#!/usr/bin/env python3
"""Зона xcar.ru в Route 53 (10.12.2026, README.md «Вход сайта для людей с VPN»): печатает ChangeBatch для
`aws route53 change-resource-record-sets` (UPSERT — повтор безопасен).

Сайт: все имена — алиасом на `edge.xcar.ru`. С 11.12.2026 (откат: МегаФон и Ловител резали Цюрих) `edge` везде отдаёт
прод (СПб), с 22.12.2026 — доли `ru` (прод или ВМ Яндекса). С `--zurich` — по стране: Россия → `ru`, остальные → `front.xcar.ru`, а тот — Цюрих, пока проходит проверка
Route 53 (HTTPS /up через Цюрих), иначе прод. Почта (VK WorkSpace) — как была на mail.ru.

ОАЭ — всегда через Цюрих (18.12.2026): у владельца на du (AS15802) путь Петербург → du шёл через сторонний транзит с потерями
25–30 % (стили 87 КБ — 34 с), а из Цюриха до du прямой стык во Франкфурте. Одна страна почти не задевает людей из России с VPN,
из-за которых Цюрих откатили для всех. Откат — удалить запись `uae`.

Польша — тоже через Цюрих (21.12.2026): владелец в Дубае ходит через польскую eSIM Orange (выход в Польше), и Route 53 видит
его Европой. Путь Польша → Петербург отдавал стили 90 КБ за 20–36 с, часть обрывалась, и страница вставала без стилей; из
Цюриха — доли секунды. Всю Европу не берём: русские на 1.1.1.1 попадают туда же, а их операторы Цюрих режут. Откат — `poland`.

Остальные страны — туда же, куда Россия (`ru`, 23.12.2026): DNS Google, Cloudflare и Quad9 не говорят, откуда человек, и Route 53
считал русских с ними иностранцами и вёл на прод, где их соединения застревали (утро 23.12). Откат вместе с Россией — `russia.sh prod`.

TTL у `edge` и `front` — 300 (16.12.2026): 60 с было ради быстрого переключения на Цюрих, а без него резолверы зря
спрашивали Amazon каждую минуту (до 0,3 с к первой загрузке у части узлов). Откат за пять минут.

    python3 route53.py <ID зоны> <ID проверки> --russia=prod|half|yandex [--zurich] > batch.json

`--russia` обязателен: без него скрипт молча вернул бы Россию на прод (так 16.12.2026 чуть не вернулся Цюрих). Россию и остальные
страны переключает `russia.sh`.
"""
import json
import os
import sys

ZONE, CHECK = sys.argv[1].split('/')[-1], sys.argv[2]
ZURICH_ON = '--zurich' in sys.argv[3:]
# Россия: доли «прод, Яндекс» (`yandex/README.md`). Проверка ВМ Яндекса не проходит — Route 53 сам отдаёт прод, и при доле 0.
SHARES = {'prod': (100, 0), 'half': (50, 50), 'yandex': (0, 100)}
RUSSIA = next((a.split('=', 1)[1] for a in sys.argv[3:] if a.startswith('--russia=')), None)
if RUSSIA not in SHARES:
    sys.exit('куда вести Россию: --russia=prod|half|yandex (сейчас — russia.sh)')
YANDEX = '84.201.172.181'
YANDEX_CHECK = open(os.path.expanduser('~/.config/xcar-edge/ids-yandex')).read().strip()
TTL = 300
# Прод — российский адрес 94.228.124.57 (21.12.2026). Прежний 200.169.180.17 из латиноамериканского блока числится в реестре
# за США, и МегаФон резал к нему подключения как к зарубежному серверу: второй пакет приветствия TLS (с постквантовым ключом
# оно больше пакета) не доходил. Прежний адрес остаётся на сервере: на него ходит вход через Цюрих (`haproxy.cfg`, `direct`).
SPB, ZURICH = '94.228.124.57', '188.190.4.62'
# Адрес для России отдельно от остальных стран. 21.12.2026 пробовали чистый 94.228.121.160 (без SSH и туннелей; гипотеза — фильтр
# считает 94.228.124.57 узлом VPN из-за туннелей в Цюрих). Через час откатили: на нём хвост приветствия TLS резали всем — офису
# МегаФона 29 из 29, остальным россиянам 6 из 6, а на 94.228.124.57 в те же минуты у остальных 13 из 13 целиком; из части
# зарубежных сетей к нему не доходили даже данные. Адрес, видимо, уже был помечен до нас. Следующий опыт — вход в другой сети.
D = 'xcar.ru.'
# Имена из панели mail.ru на 10.12.2026; `*` закрывает остальные.
NAMES = ['@', '*', 'b2b', 'mail', 'chat', 'pay', 'oplata', 'tasks', 'api', 'storage', 'parking', 'park', 'crm',
         'garage', 'logistics', 'vozi', 'evacuate', 'log', 'go', 'l', 'partner']
DKIM = ('v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDgg+/XbElQa9MUBhjs2HsF7t1b9OBhq1wgigN8sUa1dRRsDY1U6Qys'
        'PM6CR94MrqJGNp2wB20urCnuzv8dhx/dp5cIwqKsGn8oq1/lJXZwOaFwmKjQq7XaBAGJhu0pL+J7LMVjJ8jwRKK+Y3PAMjRjqpAm/gUy4SCyYRrpCO9NYwIDAQAB')


def fq(n):
    return D if n == '@' else f'{n}.{D}'


def rr(name, typ, values, ttl=3600, **extra):
    return {'Name': fq(name), 'Type': typ, 'TTL': ttl, 'ResourceRecords': [{'Value': v} for v in values], **extra}


def alias(name, target, health=False, **extra):
    return {'Name': fq(name), 'Type': 'A', 'AliasTarget': {'HostedZoneId': ZONE, 'DNSName': fq(target),
            'EvaluateTargetHealth': health}, **extra}


sets = [
    rr('front', 'A', [ZURICH], TTL, SetIdentifier='zurich', Failover='PRIMARY', HealthCheckId=CHECK),
    rr('front', 'A', [SPB], TTL, SetIdentifier='spb', Failover='SECONDARY'),
    rr('ru', 'A', [SPB], TTL, SetIdentifier='prod', Weight=SHARES[RUSSIA][0]),
    rr('ru', 'A', [YANDEX], TTL, SetIdentifier='yandex', Weight=SHARES[RUSSIA][1], HealthCheckId=YANDEX_CHECK),
    {'Name': fq('edge'), 'Type': 'A', 'SetIdentifier': 'russia', 'GeoLocation': {'CountryCode': 'RU'},
     'AliasTarget': {'HostedZoneId': ZONE, 'DNSName': fq('ru'), 'EvaluateTargetHealth': True}},
    alias('edge', 'front', True, SetIdentifier='uae', GeoLocation={'CountryCode': 'AE'}),
    alias('edge', 'front', True, SetIdentifier='poland', GeoLocation={'CountryCode': 'PL'}),
    alias('edge', 'front', True, SetIdentifier='others', GeoLocation={'CountryCode': '*'}) if ZURICH_ON
    else alias('edge', 'ru', True, SetIdentifier='others', GeoLocation={'CountryCode': '*'}),
    *[alias(n, 'edge', True) for n in NAMES],
    rr('@', 'MX', ['10 emx.mail.ru.']),
    rr('@', 'TXT', ['"v=spf1 redirect=_spf.mail.ru"', '"v=DMARC1; p=none; rua=mailto:no_reply@xcar.ru"']),
    rr('mailru._domainkey', 'TXT', [json.dumps(DKIM)]),
    # Замер старого входа — всегда на прод (22.12.2026, вечер): без своих записей эти имена ведёт `*`, и после `russia.sh yandex` пачка
    # `b1…b5` ушла бы через Яндекс, а сравнить нужно именно с продом.
    *[rr(n, 'A', [SPB], TTL) for n in ('probe', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6')],
    # Замер связи (22.12.2026, `resources/js/lib/net-probe.js`): пробные входы в Яндекс Облаке, каталог `xcar` (профиль `yc`
    # `xcar-edge`). cdn — Cloud CDN (ресурс bc8rgsavdje4hye4klz2, источник — бакет xcar-net-probe, сертификат Certificate Manager
    # fpq8bcv3kclaqlhe8v1u с проверкой CNAME ниже); vmw — ВМ на адресе из подсети, что в скане
    # белого списка twl. После замера лишнее снять вместе с записями.
    rr('cdn-probe', 'CNAME', ['8b455a93ad6cb0b6.topology.gslb.yccdn.ru.'], TTL),
    rr('_acme-challenge.cdn-probe', 'CNAME', ['fpq8bcv3kclaqlhe8v1u.cm.yandexcloud.net.'], TTL),
    rr('vmw-probe', 'A', ['84.201.172.181'], TTL),
    # Залп: пять имён — пять соединений разом (`{n}` в `net-probe.js`); b1…b5 на прод — только со страницы /net-check.
    *[rr(f'w{n}', 'A', ['84.201.172.181'], TTL) for n in range(1, 6)],
]
print(json.dumps({'Comment': f'xcar.ru: RU to {RUSSIA}, AE and PL to Zurich, others to ' + ('Zurich' if ZURICH_ON else RUSSIA),
                  'Changes': [{'Action': 'UPSERT', 'ResourceRecordSet': s} for s in sets]}, ensure_ascii=False, indent=1))
