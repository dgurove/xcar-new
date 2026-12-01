#!/usr/bin/env python3
"""Наблюдение за доступностью xcar.ru из России и из-за границы (01.12.2026).

Люди жаловались: у одних сайт не открывается без VPN, у других только без него. Замеры Globalping показали, что
из-за рубежа (там выходы VPN) TLS к российским хостингам плавающе зависает после TCP, а из проводных сетей России
всё проходит. Скрипт раз в запуск берёт одни и те же узлы Globalping и сравнивает crm.xcar.ru (Timeweb, СПб)
с dgurov.com (Timeweb, Москва) и ya.ru: так видно, висит ли именно наш сервер или граница в целом.

Запуск — таймер systemd на zurich (xcar-net-watch.timer), строки дописываются в CSV:
время, страна, город, ASN, сеть, цель, итог (ok / tls / tcp / dns / err), tcp мс, tls мс, всего мс.
Лимит Globalping без ключа — 250 проверок в час с адреса; один запуск — 3 цели × PROBES узлов.
"""
import csv
import json
import os
import sys
import time
import urllib.error
import urllib.request

API = "https://api.globalping.io/v1/measurements"
PROBES_RU = 10
PROBES_ABROAD = 10
TARGETS = [
    ("crm.xcar.ru", "/login"),
    ("dgurov.com", "/"),
    ("ya.ru", "/"),
]
# Страны, где чаще всего стоят выходы VPN, которыми пользуются из России.
ABROAD = ["NL", "DE", "FI", "SE", "LV", "EE", "PL", "GB", "CH", "TR"]
OUT = os.environ.get("NET_WATCH_CSV", os.path.expanduser("~/.local/share/xcar-net-watch/net-watch.csv"))


def call(url, body=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, headers={"Content-Type": "application/json", "User-Agent": "net-watch"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.load(r)


def measure(target, path, locations):
    m = call(API, {
        "type": "http",
        "target": target,
        "locations": locations,
        "measurementOptions": {"protocol": "HTTPS", "request": {"method": "GET", "path": path}},
    })
    for _ in range(40):
        time.sleep(3)
        res = call(f"{API}/{m['id']}")
        if res["status"] != "in-progress":
            return m["id"], res["results"]
    return m["id"], res["results"]


def outcome(result):
    if result.get("statusCode"):
        return "ok"
    raw = (result.get("rawOutput") or "").lower()
    if "tls" in raw:
        return "tls"
    if "dns" in raw:
        return "dns"
    if "connect" in raw or "tcp" in raw:
        return "tcp"
    return "err"


def main():
    locations = [{"country": "RU", "limit": PROBES_RU}] + [
        {"country": c, "limit": 1} for c in ABROAD[:PROBES_ABROAD]
    ]
    if os.environ.get("NET_WATCH_SMOKE"):  # проверка самого скрипта: один узел на цель
        locations = [{"country": "RU", "limit": 1}]
    now = time.strftime("%Y-%m-%d %H:%M:%S")
    rows = []
    first_id = None
    for target, path in TARGETS:
        try:
            # Все цели — с тех же узлов, что и первая: сравнение честное.
            mid, results = measure(target, path, first_id or locations)
        except urllib.error.HTTPError as e:
            print(f"{target}: {e.code} {e.read()[:200]!r}", file=sys.stderr)
            return 1
        first_id = first_id or mid
        for r in results:
            p, x = r["probe"], r["result"]
            if "private ip" in (x.get("rawOutput") or "").lower():
                continue  # узел с собственным DNS, отдающим частный адрес — не замер
            t = x.get("timings") or {}
            rows.append([now, p["country"], p["city"], p["asn"], p.get("network") or "", target, outcome(x),
                         t.get("tcp"), t.get("tls"), t.get("total")])
    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    new = not os.path.exists(OUT)
    with open(OUT, "a", newline="") as f:
        w = csv.writer(f)
        if new:
            w.writerow(["time", "country", "city", "asn", "network", "target", "outcome", "tcp_ms", "tls_ms", "total_ms"])
        w.writerows(rows)
    bad = [r for r in rows if r[6] != "ok"]
    print(f"{len(rows)} замеров, не прошло {len(bad)}: " + ", ".join(f"{r[5]} {r[1]} AS{r[3]} {r[6]}" for r in bad))
    return 0


if __name__ == "__main__":
    sys.exit(main())
