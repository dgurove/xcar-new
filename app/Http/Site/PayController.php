<?php

namespace App\Http\Site;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Actions\SettleAcquiring;
use App\Billing\Acquiring\Actions\SettleRefund;
use App\Billing\Acquiring\Actions\StartCheckout;
use App\Billing\Acquiring\Gateway;
use App\Billing\Acquiring\Gateways;
use App\Billing\Acquiring\PayLink;
use App\Billing\Acquiring\PayLinkState;
use App\Billing\Acquiring\SbpBanks;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Acquiring\YooKassa;
use App\Notifications\MoneyNotice;
use App\Park\City;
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
 * Оплата по ссылке, сторона плательщика (без входа): сумма, за что, кому и «Оплатить» — дальше страница ЮKassa.
 * Строк счёта, вознаграждения и PDF здесь нет: платить может покупатель менеджера.
 * Вернулся с ЮKassa (`?back=1`) — статус сверяется сразу, не дожидаясь уведомления. СБП (`?sbp=1`: шлюз Сбера, «Плати QR» или наклейка) —
 * QR на этой же странице: на телефоне кнопка открывает приложение банка, страница сама перечитывается, пока не оплачено.
 * Картой — с надбавкой (`YooKassa::surcharge`), итог на кнопке.
 */
class PayController
{
    public function show(Request $request, string $code, SettleAcquiring $settle, Gateways $gateways)
    {
        $link = $this->link($code);
        $sbp = $gateways->sbp($link->invoice);
        $qr = $request->boolean('sbp') && $sbp ? $this->sbpAttempt($link, $sbp->name(), $settle) : null;
        if ($request->boolean('sbp') && ! $qr && $link->isOpen()) {
            // QR протух или банк отказал — обычный экран: отказ словами, «Оплатить» заведёт новый.
            return redirect('/pay/'.$code.'?back=1');
        }
        $pending = $link->isOpen() ? $link->attempts()->whereIn('status', ['pending', 'waiting_for_capture'])->latest('id')->first() : null;
        if ($pending && $request->boolean('back')) {
            try {
                $settle($pending);
                $link->refresh();
                $pending = $link->isOpen() ? $pending->fresh() : null;
            } catch (Throwable $e) {
                Log::warning('acquiring: возврат на /pay — '.$e->getMessage());
            }
        }

        // Вернулся с ЮKassa, а последняя попытка отменена — банк отказал или время вышло: экран «Не прошла» со словами.
        $last = $link->isOpen() && $request->boolean('back') ? $link->attempts()->latest('id')->first() : null;

        // Без копий (02.12.2026): воркер приложения показывал страницу из кэша — со стёртой почтой и прежним состоянием ссылки.
        return response()->view('site.pay.show', [
            'link' => $link, 'invoice' => $link->invoice, 'self' => $link->invoice->seller->party(),
            'processing' => $request->boolean('back') && $pending?->isPending(), 'failed' => $request->boolean('failed'),
            'declined' => $last?->status === 'canceled' ? $last : null,
            'qr' => $qr, 'sbp' => (bool) $sbp, 'pick' => $request->input('sbp') === 'pick', 'card' => YooKassa::total(min($link->amount, max(0, $link->invoice->remaining()))),
        ])->header('Cache-Control', 'no-store');
    }

    public function go(Request $request, string $code, StartCheckout $start, Gateways $gateways)
    {
        $link = $this->link($code);
        // Только почта для чека: имени плательщика нет нигде (18.11.2026).
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:120'],
        ], ['email.email' => 'Проверьте почту']);
        try {
            $gateway = $request->input('via') === 'sbp' ? $gateways->sbp($link->invoice) : null;
            $sbp = (bool) $gateway;
            $url = $start($link, $data['email'] ?? null, $sbp);
            Cache::forget('acquiring:failures');
            if ($gateway?->name() === 'sbp_link') {
                SbpLink::arm($link);
            }

            // СБП из скрипта страницы (`pay_controller`, 02.12.2026): без перехода — ссылка попытки и QR в ответ, страница
            // покажет шторку банков (телефон) или окно с QR (компьютер) и сама спросит, пришла ли оплата. QR — на эту же
            // страницу с `?sbp=pick` (владелец: «чтобы на телефоне открылось наше»): телефон сразу показывает выбор банка.
            if ($sbp && $request->expectsJson()) {
                // `nspk` — QR самой ссылки оплаты картинкой (03.12.2026): приложение банка не открылось — сохранить и оплатить по QR из
                // галереи в любом банке (`pay#missed`).
                return response()->json(['url' => $url, 'qr' => \App\Support\Qr::svg(url('/pay/'.$code.'?sbp=pick'), logo: true),
                    'nspk' => \App\Support\Qr::pngDataUri($url, 12, 4), 'nspk_svg' => \App\Support\Qr::svg($url), 'status' => '/pay/'.$code.'/status']);
            }

            return $sbp ? redirect('/pay/'.$code.'?sbp=1') : redirect()->away($url);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('acquiring: «Оплатить» по '.$code.' — '.$e->getMessage());
            $link->update(['error' => Str::limit($e->getMessage(), 250, ''), 'error_at' => now()]);
            // Два отказа шлюза подряд — ЮKassa не отвечает или ключи не те: технический сбой — только главному администратору
            // (03.11.2026, владелец: «все ошибки только мне»), не чаще раза в час.
            if (Cache::increment('acquiring:failures') >= 2 && Cache::add('acquiring:down-told', 1, now()->addHour())) {
                Notification::send(User::withRole(Role::Owner)->get(), MoneyNotice::gatewayDown($e->getMessage()));
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Оплата сейчас недоступна, попробуйте через несколько минут'], 503);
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
    public function hook(Request $request, Gateway $gateway, SettleAcquiring $settle, SettleRefund $refund)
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
        $attempt = $link->isOpen() ? $link->attempts()->where('provider', $provider)->latest('id')->first() : null;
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

    private function link(string $code): PayLink
    {
        // Демо-ссылка открывается и без входа: её счёт (`PayLink::invoice`) и предложение область `demo` не прячет.
        // Город парковки — тоже: управляющий Питера, открывший чужую ссылку, получал счёт null и 500.
        return PayLink::where('code', $code)->with(['invoice' => fn ($q) => $q->withoutGlobalScope(City::SCOPE),
            'invoice.offer' => fn ($q) => $q->withoutGlobalScope('demo'), 'creator', 'payerUser'])->firstOrFail();
    }
}
