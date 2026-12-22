{{-- Выкладка: страница сама проверяет /up и возвращается, когда приложение поднялось. Ушли с неё — проверка снимается. --}}
<x-ui.layout title="Обновляемся">
    <main class="flex min-h-dvh flex-col items-center justify-center gap-4 px-6 text-center" data-deploying>
        <x-ui.logo class="h-8 w-auto"/>
        <p class="text-xl">Обновляем приложение, минуту</p>
        <script>
            (() => {
                // Следующая попытка — после ответа прежней, а не рядом с ней (`lib/calm.js`).
                const next = () => setTimeout(async () => {
                    if (!document.querySelector('[data-deploying]')) return;
                    const r = await fetch('/up', { cache: 'no-store', signal: AbortSignal.timeout?.(8000) }).catch(() => null);
                    if (r?.ok) location.reload(); else next();
                }, 10000);
                next();
            })();
        </script>
    </main>
</x-ui.layout>
