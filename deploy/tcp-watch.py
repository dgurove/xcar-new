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
что застряло прямо сейчас: `--now`. `--alert` — строка для `check.sh`, если у оператора за 10 минут застревает много
(тревога владельцу). `--failures [--days 4]` — обрывы, о которых сообщили сами страницы (`net-*.log`), на 10 тыс. запросов
по операторам и дням, без свёрнутого приложения (`hidden`): так видно, у какого оператора беда, ещё до жалоб.
`--bursts [--days 2]` — залпы: сколько новых соединений телефон открыл за 3 с и у скольких залпов рядом застревание
(22.12.2026: у iPhone 3 % при одном соединении, 22 % при трёх — отсюда «одно соединение на запуске», `sw.js`).
`--probes [--days 4]` — замер связи с телефонов (`lib/net-probe.js`, 22.12.2026): какой путь до нас проходит у какого
оператора, и что проходило, когда прод не прошёл.
"""
import gzip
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
# На запасном входе (`yandex/`) контейнера нет: `XCAR_CONTAINER=` пустой — смотрим сеть самой машины.
CONTAINER = os.environ.get("XCAR_CONTAINER", "xcar-app-1")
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
    # Домашний проводной провайдер Сергея Николаева (Новая Москва): 21.12.2026 режет хвост приветствия TLS, как МегаФон.
    "Ловител": [41275],
}


def prefixes():
    """{(длина, адрес сети): оператор} — из кэша, раз в сутки свежие у RIPEstat."""
    fresh = os.path.exists(CACHE) and time.time() - os.path.getmtime(CACHE) < 86400
    # Добавили оператора в OPERATORS — список собирается заново сразу, а не через сутки (21.12.2026, Ловител весь день был
    # бы «прочими», а `hello-agg.py` читает тот же файл).
    if fresh:
        try:
            with open(CACHE) as f:
                fresh = set(OPERATORS) <= set(json.load(f).values())
        except Exception:
            fresh = False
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
    inside = []
    if CONTAINER:
        pid = subprocess.run(["docker", "inspect", "-f", "{{.State.Pid}}", CONTAINER],
                             capture_output=True, text=True).stdout.strip()
        if not pid or pid == "0":
            return []
        inside = ["nsenter", "-t", pid, "-n"]
    out = subprocess.run([*inside, "ss", "-tniH", "state", "established", "( sport :443 )"],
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
            "sent": num("bytes_sent"),
            "received": num("bytes_received"),
            "unacked": num("unacked"),
            "retrans": int(total.group(1)) if total else 0,
            # Подробности для разбора (18.12.2026, Иван Орлов на МТС: телефон подтвердил только ответ на подключение,
            # наш ответ TLS не получил ни разу за 7 повторов, даже пакетами по 1 КБ).
            "segs_in": num("segs_in"),
            "delivered": num("delivered"),
            "mss": num("mss"),
            "lastrcv": num("lastrcv"),
        })
        peer = None
    return rows


# Ждём приветствие дольше этого — оно не дойдёт: живой телефон шлёт его сразу после подключения.
HELLO_WAIT_MS = 3000


def stuck(row):
    if row["sent"] == 0 and row["lastrcv"] >= HELLO_WAIT_MS:
        return True
    return row["unacked"] > 0 and row["acked"] <= FIRST_PACKET and row["retrans"] >= 2


def kind(row):
    """Как застряло. Ответ сервера: наш ответ TLS не дошёл совсем (`none`) или дошёл только первый его пакет (`part`).
    Приветствие клиента (21.12.2026, Ловител и МегаФон: сервер ничего не отправил, ждёт): пришёл только первый пакет
    приветствия, хвост режут по дороге (`hello`), или после подключения не пришло ни байта (`silent` — так из части
    зарубежных сетей к 94.228.121.160). До 21.12 эти два вида сторож не видел вовсе: неподтверждённого у сервера нет."""
    if row["sent"] == 0:
        return "hello" if row["received"] else "silent"
    return "none" if row["acked"] <= 1 else "part"


KIND_WORDS = {"none": "ответ TLS не доходит совсем", "part": "доходит только начало ответа TLS",
              "hello": "приветствие TLS не доходит целиком", "silent": "после подключения не приходит ни байта"}


def snapshot():
    table = prefixes()
    ops = {}
    for row in sockets():
        name = operator(row["ip"], table)
        o = ops.setdefault(name, {"conns": 0, "stuck": 0, "ips": set(), "stuck_ips": set(), "detail": []})
        o["conns"] += 1
        o["ips"].add(row["ip"])
        if stuck(row):
            o["stuck"] += 1
            o["stuck_ips"].add(row["ip"])
            o["detail"].append({"ip": row["ip"], "kind": kind(row), **{k: row[k] for k in
                                ("acked", "unacked", "retrans", "received", "segs_in", "delivered", "mss", "lastrcv")}})
    snap = {}
    for name, o in ops.items():
        snap[name] = {"conns": o["conns"], "stuck": o["stuck"], "ips": len(o["ips"]), "stuck_ips": sorted(o["stuck_ips"])}
        if o["detail"]:
            snap[name]["detail"] = o["detail"][:10]
    return snap


def kinds_words(counts):
    """{"none": 5, "part": 1} → «ответ TLS не доходит совсем 5, доходит только начало ответа TLS 1»."""
    return ", ".join(f"{KIND_WORDS[k]} {n}" for k, n in sorted(counts.items(), key=lambda x: -x[1]))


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


ALERT_MINUTES = 10
ALERT_STUCK = 20
ALERT_SHARE = 0.4


def probe_misses(day):
    """Непрошедшие подключения замера к проду (`lib/net-probe.js`): адрес → [(конец прогона, сколько не прошло)]. Замер нарочно ходит
    на прод мимо входа людей, и его застревания — не беда человека."""
    runs = {}
    path = os.path.join(LOGS, f"net-{day:%Y-%m-%d}.log")
    if not os.path.exists(path):
        return runs
    with open(path, errors="replace") as f:
        for line in f:
            if "INFO: probe " not in line:
                continue
            try:
                item = json.loads(line[line.index("{"):line.rindex("}") + 1])
                missed = 0
                for r in item["results"]:
                    if r["path"] in ("prod", "prod5") and not r["ok"]:
                        many = re.search(r"не прошло (\d+)", r.get("error") or "")
                        missed += int(many.group(1)) if many else 1
                if missed:
                    runs.setdefault(item["ip"], []).append((item["at"] / 1000, missed))
            except (ValueError, KeyError, TypeError):
                continue
    return runs


def without_probes(ts, o, runs):
    """Снимок оператора без подключений замера: они висят от начала прогона (10 с до его конца) ещё около минуты. Больше, чем не прошло
    у замера, не вычитаем — остальное застряло у человека."""
    start, left, detail = ts.timestamp(), {}, o.get("detail", [])
    for ip in o["stuck_ips"]:
        left[ip] = sum(n for at, n in runs.get(ip, []) if start < at + 75 and start + 60 > at - 12)
    keep = []
    for d in detail:
        if left.get(d["ip"], 0) > 0:
            left[d["ip"]] -= 1
        else:
            keep.append(d)
    gone = len(detail) - len(keep)
    # Подробностей в снимке не больше десяти: застряло больше — адреса остаются все.
    ips = o["stuck_ips"] if o["stuck"] > len(detail) else sorted({d["ip"] for d in keep})
    return {**o, "conns": o["conns"] - gone, "stuck": o["stuck"] - gone, "stuck_ips": ips, "detail": keep}


def alert():
    """Операторы, у которых за последние 10 снимков застряло не меньше 20 соединение-минут и не меньше 40 %. Без подключений замера:
    23.12.2026 тревога о Билайне наполовину состояла из них, а люди уже ходили через ВМ Яндекса."""
    lines = []
    today = dt.datetime.now(MSK).date()
    for day in (today - dt.timedelta(days=1), today):
        path = os.path.join(LOGS, f"tcp-{day:%Y-%m-%d}.log")
        if os.path.exists(path):
            with open(path) as f:
                lines += f.readlines()[-ALERT_MINUTES:]
    edge = dt.datetime.now(MSK) - dt.timedelta(minutes=ALERT_MINUTES + 1)
    runs = {}
    for day in (today - dt.timedelta(days=1), today):
        for ip, list_ in probe_misses(day).items():
            runs.setdefault(ip, []).extend(list_)
    sums = {}
    for line in lines[-ALERT_MINUTES:]:
        try:
            item = json.loads(line)
        except ValueError:
            continue
        ts = dt.datetime.strptime(item["ts"], "%Y-%m-%d %H:%M").replace(tzinfo=MSK)
        if ts < edge:
            continue
        for name, o in item["ops"].items():
            o = without_probes(ts, o, runs)
            s = sums.setdefault(name, [0, 0, set(), {}])
            s[0] += o["conns"]
            s[1] += o["stuck"]
            s[2].update(o["stuck_ips"])
            for d in o.get("detail", []):
                s[3][d["kind"]] = s[3].get(d["kind"], 0) + 1
    for name, (conns, bad, ips, kinds) in sorted(sums.items()):
        if name != "свои" and bad >= ALERT_STUCK and bad >= ALERT_SHARE * conns:
            shown = ", ".join(sorted(ips)[:3]) + (f" и ещё {len(ips) - 3}" if len(ips) > 3 else "")
            how = f" ({kinds_words(kinds)})" if kinds else ""
            print(f"{name}, застряло {bad} из {conns} соединений за {ALERT_MINUTES} минут{how}, адреса {shown}")


IP_RE = re.compile(r'"client_ip":"([^"]+)"')
TS_RE = re.compile(r'"ts":(\d+)')


def failures(days):
    """Обрывы со страниц на 10 тыс. запросов по операторам и дням (МСК)."""
    table = prefixes()
    cache = {}

    def op(ip):
        if ip not in cache:
            cache[ip] = operator(ip, table)
        return cache[ip]

    first = dt.datetime.now(MSK).date() - dt.timedelta(days=days - 1)
    req = {}
    edge = time.time() - (days + 1) * 86400
    files = [os.path.join(LOGS, n) for n in os.listdir(LOGS)
             if n.startswith("access") and os.path.getmtime(os.path.join(LOGS, n)) > edge]
    for path in files:
        opener = gzip.open if path.endswith(".gz") else open
        with opener(path, "rt", errors="replace") as f:
            for line in f:
                if '"host":"app"' in line:
                    continue
                ip, ts = IP_RE.search(line), TS_RE.search(line)
                if not ip or not ts:
                    continue
                day = dt.datetime.fromtimestamp(int(ts.group(1)), MSK).date()
                if day < first:
                    continue
                key = (day, op(ip.group(1)))
                req[key] = req.get(key, 0) + 1
    fail = {}
    day = first
    while day <= dt.datetime.now(MSK).date():
        path = os.path.join(LOGS, f"net-{day:%Y-%m-%d}.log")
        if os.path.exists(path):
            with open(path, errors="replace") as f:
                for line in f:
                    # В том же журнале с 22.12.2026 замер связи (`probe`) — не обрыв.
                    if "INFO: fail " not in line:
                        continue
                    try:
                        item = json.loads(line[line.index("{"):line.rindex("}") + 1])
                    except ValueError:
                        continue
                    if item.get("hidden") or item.get("error") == "no-css":
                        continue
                    key = (day, op(item.get("ip", "")))
                    fail[key] = fail.get(key, 0) + 1
        day += dt.timedelta(days=1)
    print("день    оператор      запросов  обрывов  на 10 тыс.")
    for key in sorted(req, key=lambda k: (k[0], -req[k])):
        if key[1] == "свои" or req[key] < 300:
            continue
        n = fail.get(key, 0)
        print(f"{key[0]:%d.%m}   {key[1]:<11} {req[key]:>9}  {n:>7}  {10000 * n / req[key]:>9.1f}")


def now():
    for name, o in sorted(snapshot().items(), key=lambda x: -x[1]["conns"]):
        print(f"{name:<11} соединений {o['conns']:>4}, застряло {o['stuck']:>3}  {' '.join(o['stuck_ips'])}")
        for d in o.get("detail", []):
            print(f"    {d['ip']:<15} {KIND_WORDS[d['kind']]}: подтверждено {d['acked']} Б, ждёт {d['unacked']} пакетов,"
                  f" повторов {d['retrans']}, от него пакетов {d['segs_in']} ({d.get('received', 0)} Б), mss {d['mss']}")


def probes(days):
    """Замер связи с телефонов (22.12.2026, `lib/net-probe.js`): по операторам — какой путь до нас проходит, а главное —
    что проходило в те прогоны, когда наш прод (`prod`) у человека не прошёл. Строки — `net-*.log`, сообщение `probe`.
    Не прошёл ни один путь, ни Яндекс, ни VK, — это связь человека, а не вход к нам: такие прогоны отдельной строкой."""
    table = prefixes()
    runs = []
    day = dt.datetime.now(MSK).date() - dt.timedelta(days=days - 1)
    while day <= dt.datetime.now(MSK).date():
        path = os.path.join(LOGS, f"net-{day:%Y-%m-%d}.log")
        if os.path.exists(path):
            with open(path, errors="replace") as f:
                for line in f:
                    if "INFO: probe " not in line:
                        continue
                    try:
                        item = json.loads(line[line.index("{"):line.rindex("}") + 1])
                    except ValueError:
                        continue
                    item["op"] = operator(item.get("ip", ""), table)
                    runs.append(item)
        day += dt.timedelta(days=1)
    if not runs:
        print("замеров нет")
        return
    paths = sorted({r["path"] for run in runs for r in run.get("results", [])}, key=lambda p: (p != "prod", p))
    stats, after_fail, offline = {}, {}, {}
    for run in runs:
        res = {r["path"]: r for r in run.get("results", [])}
        if len(res) > 1 and not any(r["ok"] for r in res.values()):
            offline[run["op"]] = offline.get(run["op"], 0) + 1
            continue
        prod_bad = "prod" in res and not res["prod"]["ok"]
        for path, r in res.items():
            s = stats.setdefault((run["op"], path), [0, 0, []])
            s[0] += 1
            s[1] += bool(r["ok"])
            if r["ok"] and r.get("ms") is not None:
                s[2].append(r["ms"])
            if prod_bad and path != "prod":
                a = after_fail.setdefault((run["op"], path), [0, 0])
                a[0] += 1
                a[1] += bool(r["ok"])
    ops = sorted({k[0] for k in stats}, key=lambda o: -sum(v[0] for k, v in stats.items() if k[0] == o))
    print(f"замеров {len(runs)} за {days} дн.; ячейка — прошло/всего и медиана мс")
    print(f"{'оператор':<12} " + " ".join(f"{p:>16}" for p in paths))
    for o in ops:
        cells = []
        for p in paths:
            s = stats.get((o, p))
            ms = sorted(s[2])[len(s[2]) // 2] if s and s[2] else None
            cells.append(f"{s[1]}/{s[0]} {ms or '-'}" if s else "")
        print(f"{o:<12} " + " ".join(f"{c:>16}" for c in cells))
    if after_fail:
        print("\nкогда прод не прошёл, прошли ли другие пути:")
        for o in ops:
            line = [f"{p} {after_fail[(o, p)][1]}/{after_fail[(o, p)][0]}" for p in paths if (o, p) in after_fail]
            if line:
                print(f"  {o:<12} " + ", ".join(line))
    if offline:
        print("\nбез связи (не прошёл ни один путь, в таблицу не входят): "
              + ", ".join(f"{o} {n}" for o, n in sorted(offline.items(), key=lambda x: -x[1])))


def bursts(days):
    """Залпы новых соединений по операторам: размер → залпов, из них с застреванием от минуты до него до двух после."""
    table, since = prefixes(), time.time() - days * 86400
    new, stalls, seen = {}, {}, set()
    for name in sorted(os.listdir(LOGS)):
        path = os.path.join(LOGS, name)
        if os.path.getmtime(path) < since:
            continue
        if name.startswith("tcp-") and name.endswith(".log"):
            with open(path) as f:
                for line in f:
                    try:
                        item = json.loads(line)
                    except ValueError:
                        continue
                    ts = dt.datetime.strptime(item["ts"], "%Y-%m-%d %H:%M").replace(tzinfo=MSK).timestamp()
                    for o in item["ops"].values():
                        for d in o.get("detail", []):
                            stalls.setdefault(d["ip"], []).append(ts)
        elif name.startswith("access"):
            with (gzip.open if name.endswith(".gz") else open)(path, "rt", errors="replace") as f:
                for line in f:
                    if '"host":"app"' in line:
                        continue
                    try:
                        r = json.loads(line)
                        q = r["request"]
                    except (ValueError, KeyError):
                        continue
                    key = (q["client_ip"], q["remote_port"])
                    if r["ts"] < since or key in seen:
                        continue
                    seen.add(key)
                    phone = "iPhone" in (q["headers"].get("User-Agent") or [""])[0]
                    new.setdefault(q["client_ip"], []).append((r["ts"] - r.get("duration", 0), phone))
    sums = {}
    for ip, items in new.items():
        op, i = operator(ip, table), 0
        items.sort()
        while i < len(items):
            start, j = items[i][0], i
            while j < len(items) and items[j][0] - start <= 3:
                j += 1
            kind = "iPhone" if any(p for _, p in items[i:j]) else "другое"
            hit = any(start - 60 <= t <= start + 120 for t in stalls.get(ip, []))
            for name in (op, "всего"):
                s = sums.setdefault((name, kind), {}).setdefault(min(j - i, 5), [0, 0])
                s[0] += 1
                s[1] += hit
            i = j
    print(f"за {days} дн.; ячейка — залпов с застреванием рядом / всего залпов")
    print(f"{'оператор':<12}{'телефон':<8}" + "".join(f"{str(n) + ('+' if n == 5 else ''):>12}" for n in range(1, 6)))
    for (name, kind), row in sorted(sums.items(), key=lambda x: (x[0][0] != "всего", x[0])):
        print(f"{name:<12}{kind:<8}" + "".join(f"{'{1}/{0}'.format(*row[n]) if n in row else '-':>12}" for n in range(1, 6)))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--report", action="store_true")
    parser.add_argument("--hours", type=int, default=24)
    parser.add_argument("--now", action="store_true")
    parser.add_argument("--alert", action="store_true")
    parser.add_argument("--failures", action="store_true")
    parser.add_argument("--probes", action="store_true")
    parser.add_argument("--bursts", action="store_true")
    parser.add_argument("--days", type=int, default=4)
    args = parser.parse_args()
    if args.alert:
        alert()
    elif args.failures:
        failures(args.days)
    elif args.probes:
        probes(args.days)
    elif args.bursts:
        bursts(args.days)
    elif args.report:
        report(args.hours)
    elif args.now:
        now()
    else:
        record()
    sys.exit(0)
