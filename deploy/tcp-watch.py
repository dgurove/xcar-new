#!/usr/bin/env python3
"""Сторож застрявших соединений: кому сервер отвечает, а ответ не доходит (16.12.2026).

Сергей Николаев (парковка) сидит на мобильном МегаФоне: соединение устанавливается, ClientHello до Caddy доходит, Caddy
отвечает, а до человека ответ не доходит. Сервер шлёт его снова и снова (`bytes_acked` 0 или 1348, повторы), у человека
«время ожидания истекло». В журнал запросов такие соединения не попадают вовсе: запроса не было. В ту же минуту другие
операторы ходят нормально. Чтобы видеть это без жалоб и сравнивать до и после правок, раз в минуту снимаем `ss` в сети
контейнера сайта и раскладываем соединения :443 по операторам.

Застрявшее соединение: клиент подтвердил не больше первого пакета (1400 байт), что-то висит неподтверждённым, и уже были
повторы. Живое соединение так долго не стоит: либо подтверждает, либо закрывается.

Запуск — таймер `xcar-tcp-watch.timer` раз в минуту (ставит `deploy.sh`), строка JSON в
`storage/logs/tcp-ГГГГ-ММ-ДД.log`. Сводка по часам: `python3 deploy/tcp-watch.py --report [--hours 24]`,
что застряло прямо сейчас: `--now`.
"""
import argparse
import datetime as dt
import ipaddress
import json
import os
import re
import subprocess
import sys
import time
import urllib.request

LOGS = os.environ.get("XCAR_LOGS", "/srv/xcar/data/storage/logs")
CACHE = "/var/lib/xcar/ops.json"
CONTAINER = "xcar-app-1"
KEEP_DAYS = 30
FIRST_PACKET = 1400
MSK = dt.timezone(dt.timedelta(hours=3))

# Операторы по номерам AS. Префиксы берём у RIPEstat раз в сутки; нет связи — живём на прежнем списке.
OPERATORS = {
    "МегаФон": [31133, 25159, 31213, 31195, 31205, 31224, 31163],
    "NetByNet": [12714],
    "МТС": [8359],
    "Билайн": [3216, 16345, 8402],
    "T2": [15378, 12958],
    "Ростелеком": [12389, 42437],
    "МГТС": [25513],
    "Дом.ру": [51604, 9049],
}


def prefixes():
    """{(длина, адрес сети): оператор} — из кэша, раз в сутки свежие у RIPEstat."""
    fresh = os.path.exists(CACHE) and time.time() - os.path.getmtime(CACHE) < 86400
    if not fresh:
        table, ok = {}, True
        for name, numbers in OPERATORS.items():
            for asn in numbers:
                try:
                    req = urllib.request.Request(
                        f"https://stat.ripe.net/data/announced-prefixes/data.json?resource=AS{asn}",
                        headers={"User-Agent": "xcar-tcp-watch"})
                    data = json.load(urllib.request.urlopen(req, timeout=30))
                except Exception:
                    ok = False
                    continue
                for item in data["data"]["prefixes"]:
                    net = ipaddress.ip_network(item["prefix"])
                    if net.version == 4:
                        table[str(net)] = name
        if ok and table:
            os.makedirs(os.path.dirname(CACHE), exist_ok=True)
            with open(CACHE + ".tmp", "w") as f:
                json.dump(table, f)
            os.replace(CACHE + ".tmp", CACHE)
    try:
        with open(CACHE) as f:
            raw = json.load(f)
    except Exception:
        return {}
    out = {}
    for net, name in raw.items():
        n = ipaddress.ip_network(net)
        out[(n.prefixlen, int(n.network_address))] = name
    return out


def operator(ip, table):
    try:
        x = int(ipaddress.IPv4Address(ip))
    except ValueError:
        return "прочие"
    if ip.startswith("172.") or ip.startswith("10.") or ip.startswith("127."):
        return "свои"
    for plen in range(32, 7, -1):
        name = table.get((plen, x & (0xFFFFFFFF << (32 - plen)) & 0xFFFFFFFF))
        if name:
            return name
    return "прочие"


def sockets():
    """Соединения :443 сайта: адрес клиента и счётчики TCP."""
    pid = subprocess.run(["docker", "inspect", "-f", "{{.State.Pid}}", CONTAINER],
                         capture_output=True, text=True).stdout.strip()
    if not pid or pid == "0":
        return []
    out = subprocess.run(["nsenter", "-t", pid, "-n", "ss", "-tniH", "state", "established", "( sport :443 )"],
                         capture_output=True, text=True).stdout
    rows, peer = [], None
    for line in out.splitlines():
        if not line.startswith((" ", "\t")):
            m = re.search(r"(?:\[::ffff:)?(\d+\.\d+\.\d+\.\d+)\]?:\d+\s*$", line.strip())
            peer = m.group(1) if m else None
            continue
        if peer is None:
            continue
        num = lambda key: int((re.search(rf"\b{key}:(\d+)", line) or [0, 0])[1])
        total = re.search(r"\bretrans:\d+/(\d+)", line)
        rows.append({
            "ip": peer,
            "acked": num("bytes_acked"),
            "unacked": num("unacked"),
            "retrans": int(total.group(1)) if total else 0,
        })
        peer = None
    return rows


def stuck(row):
    return row["unacked"] > 0 and row["acked"] <= FIRST_PACKET and row["retrans"] >= 2


def snapshot():
    table = prefixes()
    ops = {}
    for row in sockets():
        name = operator(row["ip"], table)
        o = ops.setdefault(name, {"conns": 0, "stuck": 0, "ips": set(), "stuck_ips": set()})
        o["conns"] += 1
        o["ips"].add(row["ip"])
        if stuck(row):
            o["stuck"] += 1
            o["stuck_ips"].add(row["ip"])
    return {name: {"conns": o["conns"], "stuck": o["stuck"], "ips": len(o["ips"]),
                   "stuck_ips": sorted(o["stuck_ips"])} for name, o in ops.items()}


def record():
    now = dt.datetime.now(MSK)
    line = json.dumps({"ts": now.strftime("%Y-%m-%d %H:%M"), "ops": snapshot()}, ensure_ascii=False)
    os.makedirs(LOGS, exist_ok=True)
    with open(os.path.join(LOGS, f"tcp-{now:%Y-%m-%d}.log"), "a") as f:
        f.write(line + "\n")
    edge = time.time() - KEEP_DAYS * 86400
    for name in os.listdir(LOGS):
        path = os.path.join(LOGS, name)
        if name.startswith("tcp-") and name.endswith(".log") and os.path.getmtime(path) < edge:
            os.remove(path)


def report(hours):
    since = dt.datetime.now(MSK) - dt.timedelta(hours=hours)
    hourly = {}
    day = since.date()
    while day <= dt.datetime.now(MSK).date():
        path = os.path.join(LOGS, f"tcp-{day:%Y-%m-%d}.log")
        if os.path.exists(path):
            with open(path) as f:
                for line in f:
                    try:
                        item = json.loads(line)
                    except ValueError:
                        continue
                    ts = dt.datetime.strptime(item["ts"], "%Y-%m-%d %H:%M").replace(tzinfo=MSK)
                    if ts < since:
                        continue
                    hour = hourly.setdefault(ts.strftime("%d.%m %H:00"), {})
                    for name, o in item["ops"].items():
                        h = hour.setdefault(name, [0, 0, set()])
                        h[0] += o["conns"]
                        h[1] += o["stuck"]
                        h[2].update(o["stuck_ips"])
        day += dt.timedelta(days=1)
    # Числа — соединение-минуты: сколько раз за час соединение попало в снимок.
    print("час          оператор     соединений  застряло  адресов застряло")
    for hour in sorted(hourly):
        for name, (conns, bad, ips) in sorted(hourly[hour].items(), key=lambda x: -x[1][0]):
            if name == "свои":
                continue
            share = f"{100 * bad / conns:.0f} %" if conns else ""
            print(f"{hour}  {name:<11}  {conns:>10}  {bad:>5} {share:>5}  {len(ips)}")


def now():
    for name, o in sorted(snapshot().items(), key=lambda x: -x[1]["conns"]):
        print(f"{name:<11} соединений {o['conns']:>4}, застряло {o['stuck']:>3}  {' '.join(o['stuck_ips'])}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--report", action="store_true")
    parser.add_argument("--hours", type=int, default=24)
    parser.add_argument("--now", action="store_true")
    args = parser.parse_args()
    if args.report:
        report(args.hours)
    elif args.now:
        now()
    else:
        record()
    sys.exit(0)
