<?php

namespace App\Http\Site;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Actions\SettleAcquiring;
use App\Billing\Acquiring\Actions\SettleRefund;
use App\Billing\Acquiring\Actions\StartCheckout;
use App\Billing\Acquiring\Gateways;
use App\Billing\Acquiring\PayLink;
use App\Billing\Acquiring\PayLinkState;
use App\Billing\Acquiring\SbpBanks;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Acquiring\Surcharge;
use App\Billing\Acquiring\YooKassa;
use App\Notifications\MoneyNotice;
use App\Park\City;
use App\Support\Qr;
use App\Users\Role;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Оплата по ссылке, сторона плательщика (без входа): сумма, за что, кому, способ и «Оплатить».
 * Строк счёта, вознаграждения и PDF здесь нет: платить может покупатель менеджера.
 * Способы строками (`ways`, 05.12.2026, владелец): «По СБП» (шлюз Сбера, «Плати QR» или наклейка) — QR на этой же странице,
 * на телефоне кнопка открывает приложение банка; «SberPay» — оплата Сбера через его SDK (`pay_controller`); «Банковской
 * картой» — страница оплаты шлюза Сбера; «ЮKassa» — её страница со всеми её способами. Карта, SberPay и ЮKassa — с надбавкой
 * (`Surcharge`), крупная сумма — итог выбранного. Шлюз Сбера не включён — карта через ЮKassa, как было, строки «ЮKassa» нет.
 * Вернулся со страницы оплаты (`?back=1`, у SberPay ещё `bankInvoiceId`) — статус сверяется сразу, не дожидаясь уведомления.
 */
class PayController
{
    public function show(Request $request, string $code, SettleAcquiring $settle, Gateways $gateways)
    {
        $link = $this->link($code);
        $sbp = $gateways->sbp($link->invoice);
        // Новая цена согласована, деньги не поделены (28.12.2026, `PriceTalk`) — «Сумма обновляется», платить пока нечего.
        $updating = $link->isOpen() && \App\Offers\PriceTalk::settling($link->invoice->deal);
        $qr = $request->boolean('sbp') && $sbp && ! $updating ? $this->sbpAttempt($link, $sbp->name(), $settle) : null;
        if ($request->boolean('sbp') && ! $qr && $link->isOpen()) {
            // QR протух или банк отказал — обычный экран: отказ словами, «Оплатить» заведёт новый.
            return redirect('/pay/'.$code.'?back=1');
        }
        // SberPay возвращает на `sberpay.backurl` со своими `state` и `bankInvoiceId`: склеит адрес вторым «?» — `back` не прочтётся.
        $back = $request->boolean('back') || $request->filled('bankInvoiceId');
        // Вернулся из SberPay — сверяем его заказ, даже если после него заводили другой (QR СБП в другой вкладке).
        $waiting = fn () => $link->attempts()->whereIn('status', ['pending', 'waiting_for_capture']);
        $pending = ! $link->isOpen() ? null
            : ($request->filled('bankInvoiceId') ? $waiting()->where('external_id', (string) $request->input('bankInvoiceId'))->first() : null) ?? $waiting()->latest('id')->first();
        if ($pending && $back) {
            try {
                $settle($pending);
                $link->refresh();
                $pending = $link->isOpen() ? $pending->fresh() : null;
            } catch (Throwable $e) {
                Log::warning('acquiring: возврат на /pay — '.$e->getMessage());
            }
        }

        // Вернулся с ЮKassa, а последняя попытка отменена — банк отказал или время вышло: экран «Не прошла» со словами.
        $last = $link->isOpen() && $back ? $link->attempts()->latest('id')->first() : null;

        // Без копий (02.12.2026): воркер приложения показывал страницу из кэша — со стёртой почтой и прежним состоянием ссылки.
        return response()->view('site.pay.show', [
            'link' => $link, 'invoice' => $link->invoice, 'self' => $link->invoice->seller->party(),
            'updating' => $updating && $link->isOpen(),
            'processing' => $back && $pending?->isPending(), 'failed' => $request->boolean('failed'),
            'declined' => $last?->status === 'canceled' ? $last : null,
            'qr' => $qr, 'ways' => $this->ways($link, $gateways), 'pick' => $request->input('sbp') === 'pick',
            'sdk' => (string) config('xcar.sber_ecom.sdk'),
        ])->header('Cache-Control', 'no-store');
    }

    /** Способы `/pay` по порядку строк (05.12.2026, владелец: СБП, SberPay, карта, ЮKassa). */
    private const WAYS = ['sbp', 'sberpay', 'card', 'yookassa'];

    public function go(Request $request, string $code, StartCheckout $start, Gateways $gateways)
    {
        $link = $this->link($code);
        // Только почта для чека: имени плательщика нет нигде (18.11.2026).
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:120'],
        ], ['email.email' => 'Почта с ошибкой']);
        $way = (string) $request->input('via', 'card');
        $way = in_array($way, self::WAYS, true) ? $way : 'card';
        try {
            $attempt = $start->attempt($link, $data['email'] ?? null, $way);
            $url = (string) $attempt->confirmation_url;
            Cache::forget('acquiring:failures');
            if ($attempt->provider === 'sbp_link') {
                SbpLink::arm($link);
            }

            // СБП из скрипта страницы (`pay_controller`, 02.12.2026): без перехода — ссылка попытки и QR в ответ, страница
            // покажет шторку банков (телефон) или окно с QR (компьютер) и сама спросит, пришла ли оплата. QR — на эту же
            // страницу с `?sbp=pick` (владелец: «чтобы на телефоне открылось наше»): телефон сразу показывает выбор банка.
            if ($way === 'sbp' && $request->expectsJson()) {
                // `nspk` — QR самой ссылки оплаты картинкой (03.12.2026): приложение банка не открылось — сохранить и оплатить по QR из
                // галереи в любом банке (`pay#missed`).
                return response()->json(['url' => $url, 'qr' => Qr::svg(url('/pay/'.$code.'?sbp=pick'), logo: true),
                    'nspk' => Qr::pngDataUri($url, 12, 4), 'nspk_svg' => Qr::svg($url), 'status' => '/pay/'.$code.'/status']);
            }
            // SberPay (05.12.2026): заказ шлюза картой, его номер — `bankInvoiceId` для SDK Сбера, он уводит страницу на оплату
            // Сбера и обратно на `back` — тот же адрес, что `sberpay.backurl` заказа (`SberEcom::create`). SDK не загрузился —
            // страница оплаты шлюза (`fallback`), SberPay там тоже есть; без скрипта — сразу она.
            if ($way === 'sberpay' && $request->expectsJson()) {
                return response()->json(['invoice' => $attempt->external_id, 'back' => $link->url().'?back=1', 'fallback' => $url]);
            }

            return $way === 'sbp' ? redirect('/pay/'.$code.'?sbp=1') : redirect()->away($url);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('acquiring: «Оплатить» по '.$code.' — '.$e->getMessage());
            $link->update(['error' => Str::limit($e->getMessage(), 250, ''), 'error_at' => now()]);
            // Два отказа шлюза подряд — шлюз не отвечает или ключи не те: технический сбой — только главному администратору
            // (03.11.2026, владелец: «все ошибки только мне»), не чаще раза в час.
            if (Cache::increment('acquiring:failures') >= 2 && Cache::add('acquiring:down-told', 1, now()->addHour())) {
                $who = match ($gateways->pick($link->invoice, $way)?->name()) {
                    'sber_ecom' => 'Шлюз Сбера',
                    'sber_qr' => '«Плати QR» Сбера',
                    'sbp_link' => 'QR-наклейка',
                    default => 'ЮKassa',
                };
                Notification::send(User::withRole(Role::Owner)->get(), MoneyNotice::gatewayDown($e->getMessage(), $who));
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Оплата сейчас недоступна, можно повторить через несколько минут'], 503);
            }

            // Признак в адресе, а не во flash: страницу перечитывает ещё и воркер, и flash доставался ему.
            return redirect('/pay/'.$code.'?failed=1');
        }
    }

    /** Пришла ли оплата по СБП (опрос шторки и окна QR раз в 4 с): попытка сверяется тем же `sbpAttempt` — у Сбера по API, у наклейки — выпиской. */
    public function status(string $code, SettleAcquiring $settle, Gateways $gateways)
    {
        $link = $this->link($code);
        if ($link->isOpen() && ($sbp = $gateways->sbp($link->invoice))) {
            $this->sbpAttempt($link, $sbp->name(), $settle);
        }

        return response()->json(['paid' => $link->state === PayLinkState::Paid, 'open' => $link->isOpen()])->header('Cache-Control', 'no-store');
    }

    /** Логотип банка для шторки СБП — файлом у нас (`SbpBanks::logo`). */
    public function bankLogo(string $schema)
    {
        $file = SbpBanks::logo($schema);
        abort_unless($file, 404);

        return response()->file($file, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=604800']);
    }

    /**
     * Уведомление ЮKassa. Телу не верим: берём из него только id, статус перечитываем по API своим ключом —
     * подделать «succeeded» так нельзя. Платёж, которого у нас нет (ответ на создание потерялся), заводится по
     * `metadata.link` перечитанного платежа; чужой — 204 и тишина. `refund.*` — статус возврата.
     */
    public function hook(Request $request, YooKassa $gateway, SettleAcquiring $settle, SettleRefund $refund)
    {
        $id = (string) $request->input('object.id');
        $event = (string) $request->input('event');
        if ($id === '' || ! $gateway->configured()) {
            return response()->noContent();
        }
        try {
            if (str_starts_with($event, 'refund.')) {
                $refund($gateway->fetchRefund($id));
            } elseif (str_starts_with($event, 'payment.')) {
                $attempt = AcquiringPayment::where('external_id', $id)->first();
                $fresh = $attempt ? null : $gateway->fetch($id);
                $attempt ??= AcquiringPayment::adopt($fresh, $gateway->name());
                if ($attempt) {
                    $settle($attempt, $fresh);
                }
            }
        } catch (Throwable $e) {
            // 500 — ЮKassa повторит уведомление; опрос `acquiring:sync` подберёт в любом случае.
            Log::warning('acquiring: уведомление '.$event.' '.$id.' — '.$e->getMessage());

            return response()->noContent(500);
        }

        return response()->noContent();
    }

    /**
     * Уведомление Сбера: «Плати QR» (`order_id`) и шлюз эквайринга (`mdOrder`, `/hooks/sber-ecom`). Как у ЮKassa: из тела —
     * только номер заказа, статус перечитываем своим входом — подписи у уведомления шлюза нет, подделать оплату так нельзя.
     * Заказ не наш — 204 и тишина; ошибка — 500, Сбер повторит (шлюз — трижды через минуту), опрос `acquiring:sync` подберёт.
     */
    public function sberHook(Request $request, SettleAcquiring $settle)
    {
        [$provider, $id] = $request->has('mdOrder')
            ? ['sber_ecom', (string) $request->input('mdOrder')]
            : ['sber_qr', (string) ($request->input('order_id') ?? $request->input('orderId') ?? '')];
        $attempt = $id === '' ? null : AcquiringPayment::where('provider', $provider)->where('external_id', $id)->first();
        if (! $attempt) {
            return response()->noContent();
        }
        try {
            $settle($attempt);
        } catch (Throwable $e) {
            Log::warning('acquiring: уведомление Сбера '.$id.' — '.$e->getMessage());

            return response()->noContent(500);
        }

        return response()->noContent();
    }

    /**
     * Живая попытка СБП этой ссылки (шлюз Сбера, QR Сбера или наклейка) — сверенная на каждом открытии: у Сбера по API, у наклейки — с
     * нашей выпиской. Оплачена или протухла — null.
     */
    private function sbpAttempt(PayLink $link, string $provider, SettleAcquiring $settle): ?AcquiringPayment
    {
        // Только QR: у шлюза Сбера тем же провайдером идут и заказы картой (`via`).
        $attempt = $link->isOpen() ? $link->attempts()->where('provider', $provider)->where('via', 'sbp')->latest('id')->first() : null;
        if (! $attempt?->isPending()) {
            return null;
        }
        if ($provider === 'sbp_link') {
            SbpLink::watch($link);
        }
        try {
            $attempt = $settle($attempt);
            $link->refresh();
        } catch (Throwable $e) {
            Log::warning('acquiring: СБП на /pay — '.$e->getMessage());
        }

        return $link->isOpen() && $attempt->isPending() && $attempt->confirmation_url ? $attempt : null;
    }

    /**
     * Строки способов с итогом каждого (`Gateways::pick`): ключ => [подпись, сумма]. Строка «ЮKassa» — только когда карту
     * принимает шлюз Сбера: иначе карта и есть ЮKassa. Способ один — строк нет, кнопка «Оплатить» с его суммой.
     *
     * @return array<string, array{0: string, 1: float}>
     */
    private function ways(PayLink $link, Gateways $gateways): array
    {
        if (! $link->isOpen()) {
            return [];
        }
        $invoice = $link->invoice;
        // Демо-кабинет для проверки Сбера (07.12.2026, владелец): СБП, SberPay и карта по одной сумме ссылки, без надбавок и
        // без ЮKassa, и без шлюза — платежа по демо-ссылке всё равно нет (`StartCheckout::attempt`).
        if ($invoice->is_demo) {
            return array_map(fn (string $label) => [$label, (float) $link->amount], ['sbp' => 'По СБП', 'sberpay' => 'SberPay', 'card' => 'Банковской картой']);
        }
        $base = min($link->amount, max(0, $invoice->remaining()));
        $card = $gateways->pick($invoice, 'card');
        $ways = [
            'sbp' => $gateways->pick($invoice, 'sbp') ? ['По СБП', (float) $link->amount] : null,
            'sberpay' => $gateways->pick($invoice, 'sberpay') ? ['SberPay', Surcharge::total($base, Surcharge::rate('sber_ecom', 'card'))] : null,
            'card' => $card ? ['Банковской картой', Surcharge::total($base, Surcharge::rate($card->name(), 'card'))] : null,
            'yookassa' => $card?->name() === 'sber_ecom' && $gateways->pick($invoice, 'yookassa') ? ['ЮKassa', YooKassa::total($base)] : null,
        ];

        return array_filter($ways);
    }

    private function link(string $code): PayLink
    {
        // Демо-ссылка открывается и без входа: её счёт (`PayLink::invoice`) и предложение область `demo` не прячет.
        // Город парковки — тоже: управляющий Питера, открывший чужую ссылку, получал счёт null и 500.
        return PayLink::where('code', $code)->with(['invoice' => fn ($q) => $q->withoutGlobalScope(City::SCOPE),
            'invoice.offer' => fn ($q) => $q->withoutGlobalScope('demo'), 'creator', 'payerUser'])->firstOrFail();
    }
}
