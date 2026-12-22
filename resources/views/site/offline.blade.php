{{-- Сайт не ответил. Сеть есть — это выкладка: полминуты, спрашиваем `/up` и открываемся сами (18.11.2026). Сети нет —
     страница уходит, как только связь вернётся. Запуск с иконки, а сервер молчит 8 с (`sw.js` ставит `data-why="slow"`;
     18.12.2026: на мобильной сети ответ TLS терялся, и приложение висело на заставке) — так и говорим, дальше тот же опрос.
     22.12.2026: опрос шёл каждые 2 с без срока, прежние попытки висели, и у МегаФона и Билайна заморозка новых соединений не
     кончалась. Теперь одна попытка за раз: отказали сразу — снова через 2 с, молчит 8 с — через 20 с, дальше раз в 125 с. --}}
<x-ui.layout title="Нет связи">
    <main class="flex min-h-dvh flex-col items-center justify-center gap-4 px-6 text-center">
        <x-ui.logo class="h-8 w-auto"/>
        <p class="text-ink-muted" id="offline-why" data-why="offline">Сети нет, страница откроется, как только связь вернётся</p>
        <button type="button" class="btn btn-quiet" onclick="location.reload()">Попробовать снова</button>
        <script>
            addEventListener('online', () => location.reload(), { once: true });
            const why = document.getElementById('offline-why');
            if (why.dataset.why === 'slow' || navigator.onLine !== false) {
                why.textContent = why.dataset.why === 'slow'
                    ? 'Сервер не отвечает'
                    : 'Обновляем XCAR, страница откроется сама через минуту';
                let silent = 0;
                const ask = async () => {
                    const stop = new AbortController();
                    let late = false;
                    const timer = setTimeout(() => { late = true; stop.abort(); }, 8000);
                    const r = await fetch('/up?t=' + Date.now(), { cache: 'no-store', signal: stop.signal }).catch(() => null);
                    clearTimeout(timer);
                    if (r?.ok) return location.reload();
                    silent = late ? silent + 1 : 0;
                    if (late) why.textContent = 'Сервер не отвечает';
                    setTimeout(ask, late ? (silent > 1 ? 125000 : 20000) : 2000);
                };
                // Сервер молчал уже 8 с, и первый запрос ещё идёт: ответит — воркер скажет сам (`answered`).
                setTimeout(ask, why.dataset.why === 'slow' ? 20000 : 2000);
                navigator.serviceWorker?.addEventListener('message', (e) => e.data?.answered && location.reload());
            }
        </script>
    </main>
</x-ui.layout>
