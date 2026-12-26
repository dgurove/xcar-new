{{-- Проверка связи по просьбе (22.12.2026, notes/vpn-dostup-2026-12-01.md): замораживает ли сеть человека пачку соединений к запасному
     входу в Яндексе (`m-e2…`) и к прежнему, прямо на наш сервер (`m-prod…`). Люди с 22.12.2026 ходят через основную ВМ Яндекса, поэтому
     заморозка прежнего входа им не мешает.
     Итог — в журнал `net` тем же видом, что замер (`tcp-watch.py --probes`), и на экран. --}}
<x-ui.layout title="Проверка связи">
    <main class="mx-auto flex min-h-dvh max-w-md flex-col justify-center gap-4 px-6">
        <h1 class="t-title2">Проверка связи</h1>
        <p class="text-ink-muted">Займёт до четырёх минут, экран не закрывать</p>
        <button type="button" class="btn btn-accent" id="net-go">Начать</button>
        <ol class="flex flex-col gap-1 text-sm" id="net-log"></ol>
        <script>
            (() => {
                const go = document.getElementById('net-go'), log = document.getElementById('net-log');
                const say = (text) => { const li = document.createElement('li'); li.textContent = text; log.append(li); };
                const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
                const one = async (url) => {
                    const t = performance.now();
                    try { await fetch(url + '?r=' + Math.random().toString(36).slice(2), { mode: 'no-cors', cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(10000) }); return { ok: true, ms: Math.round(performance.now() - t) }; }
                    catch { return { ok: false, ms: Math.round(performance.now() - t) }; }
                };
                const names = (letter) => [1, 2, 3, 4, 5].map((n) => `https://${letter}${n}.xcar.ru/`);
                const results = [];
                const step = async (path, text, urls) => {
                    const list = await Promise.all(urls.map(one)), bad = list.filter((r) => !r.ok).length;
                    results.push({ path, ok: !bad, ms: Math.max(...list.map((r) => r.ms)), ...(bad ? { error: `не прошло ${bad} из ${urls.length}` } : {}) });
                    say(`${text}: ${bad ? `не прошло ${bad} из ${urls.length}` : 'прошло'}`);
                    return !bad;
                };
                go.addEventListener('click', async () => {
                    go.disabled = true; go.textContent = 'Проверяем';
                    await step('m-prod', 'Прежний вход, одно соединение', ['https://probe.xcar.ru/']);
                    await step('m-e25', 'Запасной вход, пять разом', names('y'));
                    await sleep(1000);
                    await step('m-e2-next', 'Запасной вход, следом', ['https://e2-probe.xcar.ru/']);
                    await step('m-prod5', 'Прежний вход, пять разом', names('b'));
                    await sleep(1000);
                    // Соединение к probe могло остаться открытым — следом спрашиваем именем, к которому ещё не ходили.
                    const ok = await step('m-prod-next', 'Прежний вход, следом', ['https://b6.xcar.ru/']);
                    if (!ok) { say('Ждём две минуты'); await sleep(130000); await step('m-prod-later', 'Прежний вход, через две минуты', ['https://b6.xcar.ru/']); }
                    const body = JSON.stringify({ _token: document.querySelector('meta[name="csrf-token"]').content, kind: 'probe', runs: [{ at: Date.now(), app: !!navigator.standalone, results }] });
                    for (let i = 0; i < 3; i++) {
                        const r = await fetch('/client/failed', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body }).catch(() => null);
                        if (r?.ok) { say('Готово, спасибо'); go.textContent = 'Готово'; return; }
                        await sleep(20000);
                    }
                    say('Итог не отправился, пришлите снимок экрана'); go.textContent = 'Готово';
                });
            })();
        </script>
    </main>
</x-ui.layout>
