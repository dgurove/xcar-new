<?php

namespace App\Http\Auth;

use App\Telegram\Messages\ClientFailed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * «Не получилось» на экране — с причиной (04.11.2026: Сергей на парковке нажимал «Ответить», видел «Не получилось», а
 * следов на сервере не было — 4xx не отчитываются, логи выкладка стирает). `net.js` шлёт beacon: адрес, статус, фрейм,
 * куда увели; сюда — свой лог и владельцу в Telegram (`ClientFailed`).
 */
class ClientFailureController
{
    public function __invoke(Request $request)
    {
        // Обрыв связи (07.12.2026, Сергей на МегаФоне: «Нет связи», а запрос до сервера не дошёл): телефон копит обрывы и шлёт их
        // следующим удачным запросом — в свой журнал `net` (`net:failures`), без Telegram.
        if ($request->input('kind') === 'net') {
            $net = $request->validate([
                'url' => 'required|string|max:500',
                'at' => 'nullable|integer', 'waited' => 'nullable|integer', 'hidden' => 'nullable|integer',
                'attempt' => 'nullable|integer', 'error' => 'nullable|string|max:40', 'sw' => 'nullable|boolean',
                'online' => 'nullable|boolean', 'frame' => 'nullable|string|max:60', 'app' => 'nullable|boolean',
            ]);
            Log::channel('net')->info('fail', [...$net, 'user' => $request->user()?->id, 'host' => $request->getHost(), 'ip' => $request->ip(),
                'ua' => mb_substr((string) $request->userAgent(), 0, 160)]);

            return response()->noContent();
        }
        // Замер связи (22.12.2026, `lib/net-probe.js`): какие пути до нас проходят у этого человека и оператора. В тот же
        // журнал `net`, сводка — `deploy/tcp-watch.py --probes`.
        // Прогоны приходят пачкой (`runs`, все накопленные одним маяком), в журнале — строка на прогон.
        if ($request->input('kind') === 'probe') {
            // Вкладки, открытые до 22.12.2026 01:25, шлют прогон без пачки — до обновления страницы.
            if (! $request->has('runs') && $request->has('results')) {
                $request->merge(['runs' => [$request->only('at', 'app', 'conn', 'results')]]);
            }
            $probe = $request->validate([
                'runs' => 'required|array|max:20',
                'runs.*.at' => 'nullable|integer', 'runs.*.app' => 'nullable|boolean', 'runs.*.conn' => 'nullable|string|max:10',
                'runs.*.results' => 'required|array|max:8',
                'runs.*.results.*.path' => 'required|string|max:20', 'runs.*.results.*.ok' => 'required|boolean',
                'runs.*.results.*.ms' => 'nullable|integer|min:0|max:600000', 'runs.*.results.*.error' => 'nullable|string|max:40',
            ]);
            $who = ['user' => $request->user()?->id, 'host' => $request->getHost(), 'ip' => $request->ip(),
                'ua' => mb_substr((string) $request->userAgent(), 0, 160)];
            foreach ($probe['runs'] as $run) {
                Log::channel('net')->info('probe', [...$run, ...$who]);
            }

            return response()->noContent();
        }
        // Приложение на Android, запущенное заново после «Поделиться» (26.12.2026, `lib/share-watch.js`): рисовала ли страница кадры
        // и доходили ли касания под заставкой. В журнал `share`, без Telegram.
        if ($request->input('kind') === 'share-frozen') {
            $frozen = $request->validate([
                'at' => 'required|integer', 'path' => 'nullable|string|max:100', 'files' => 'nullable|integer', 'bytes' => 'nullable|integer',
                'sheet' => 'nullable|string|max:40', 'restart' => 'nullable|integer', 'how' => 'nullable|string|max:20',
                'opens' => 'required|array|max:8',
                'opens.*.after' => 'nullable|integer', 'opens.*.ms' => 'nullable|integer', 'opens.*.frames' => 'nullable|integer',
                'opens.*.gap' => 'nullable|integer', 'opens.*.taps' => 'nullable|integer', 'opens.*.focus' => 'nullable|boolean',
                'opens.*.w' => 'nullable|integer', 'opens.*.h' => 'nullable|integer',
            ]);
            Log::channel('share')->warning('share-frozen', [...$frozen, 'user' => $request->user()?->id, 'host' => $request->getHost(),
                'ua' => mb_substr((string) $request->userAgent(), 0, 160)]);

            return response()->noContent();
        }
        $data = $request->validate([
            'url' => 'required|string|max:500',
            'status' => 'nullable|integer',
            'frame' => 'nullable|string|max:60',
            'redirected' => 'nullable|string|max:500',
            'kind' => 'nullable|string|max:20',
        ]);
        $facts = [...$data, 'user' => $request->user()?->id, 'host' => $request->getHost(), 'ua' => $request->userAgent()];
        Log::channel('share')->warning('client: '.($data['kind'] ?? 'frame').' '.$data['url'].' → '.($data['status'] ?? '?'), $facts);
        ClientFailed::report($request, $data);

        return response()->noContent();
    }
}
