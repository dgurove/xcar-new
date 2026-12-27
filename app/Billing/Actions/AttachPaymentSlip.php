<?php

namespace App\Billing\Actions;

use App\Billing\Events\PaymentClaimed;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Chats\ManagerSays;
use App\Live\PublishLiveUpdates;
use App\Media\PhotosPdf;
use App\Notifications\Notify;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Stage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Документ об оплате к уже заявленной оплате (04.12.2026, Sitrak C7H: менеджер нажал «Оплатил» без файла, потом «Приложить
 * ещё» — и «Платить нечего»: документ шёл новой заявкой на остаток, а остаток за вычетом заявленного — ноль). Менеджер —
 * к своей последней заявке переводом по этому счёту (`__invoke`; нет такой — null, решает вызывающий); сотрудник за него — к
 * выбранной заявке (`toPayment`, тот же день, владелец: «в CRM приложить документ об оплате за менеджера и убрать, как договор»).
 * Файл уже есть — прежний и новый одним PDF (`slip` — один файл у оплаты). Убрать — `remove`, пока заявку не проверили.
 */
final class AttachPaymentSlip
{
    public function __construct(private PhotosPdf $photos) {}

    public function __invoke(Invoice $invoice, User $by, UploadedFile $doc): ?Payment
    {
        // Своя заявка первой; нет — заявка, которую за него завёл сотрудник (документом из CRM).
        $payment = $invoice->claims()->where('source', PaymentSource::Bank)->reorder()
            ->orderByRaw('case when created_by = ? then 0 else 1 end', [$by->id])->orderByDesc('id')->first();

        return $payment ? $this->toPayment($payment, $by, $doc) : null;
    }

    /**
     * Документ об оплате к нашему счёту, откуда бы ни пришёл (05.12.2026, Sitrak C7H: «Приложить за менеджера» шага и «Приложить» под
     * чеком в чате клали его в просьбу шага — шаг шёл до денег, а заявка оставалась без документа): к заявке переводом (`__invoke`),
     * нет её — заявка на остаток с ним (`ClaimPayment`, шаг идёт, как от «Оплатил»). Сотрудник за менеджера — в «Историю».
     */
    public function put(Invoice $invoice, User $by, UploadedFile $doc): Payment
    {
        // Просили верный документ об оплате (`Chats\Needs`) — приложили за менеджера: ему в чат, сам — только отметка.
        $said = function () use ($invoice, $by) {
            if ($invoice->deal) {
                \App\Chats\Needs::done($invoice->deal, \App\Chats\Needs::SLIP, $by, 'Документ об оплате приложили сами');
            }
        };
        if ($payment = $this($invoice, $by, $doc)) {
            $said();

            return $payment;
        }
        $left = round($invoice->remaining() - $invoice->claimed(fresh: true), 2);
        if ($left <= 0) {
            throw ValidationException::withMessages(['payment_proof' => 'Платить по счёту нечего']);
        }
        $payment = app(ClaimPayment::class)($invoice, $by, $left, now(), $doc);
        $deal = $invoice->deal;
        if ($deal?->offer && $by->id !== $deal->buyer_id) {
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Документ об оплате за менеджера приложил '.$by->shortName().': '.Money::rub($left).' ждут проверки']);
        }
        $said();

        return $payment;
    }

    /**
     * Наш счёт документом, который оплачивает шаг (Р.О.С., ПРАЙМ): документ об оплате — к его заявке (`put`), а не в просьбу шага.
     * Менеджер сам платит поставщику (`Deal::paysSupplierOn`) — null: там документ и правда уходит страховой просьбой шага.
     */
    public static function billFor(?Deal $deal, ?Stage $stage): ?Invoice
    {
        if (! $deal || ! $stage?->isPayStep() || $deal->paysSupplierOn($stage)) {
            return null;
        }

        return $deal->issuedInvoices()->where('state', InvoiceState::Issued)->with('claims')->orderBy('id')->get()
            // Документ об оплате чаще всего за ТС: счёт-договор за подбор — после него.
            ->sortBy(fn (Invoice $i) => $i->isFeeContract() ? 1 : 0)->first(fn (Invoice $i) => ! $i->isOwed() && $i->isDocument()
                && ($i->claims->contains('source', PaymentSource::Bank) || round($i->remaining() - $i->claimed(), 2) > 0));
    }

    public function toPayment(Payment $payment, User $by, UploadedFile $doc): Payment
    {
        [$payment, $first] = DB::transaction(function () use ($payment, $doc) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::open($payment), 422, 'Оплату уже проверили');
            $old = $payment->slip();
            $file = $doc;
            if ($old && is_file($old->getPath())) {
                $body = $this->photos->document([new UploadedFile($old->getPath(), $old->file_name, $old->mime_type, null, true), $doc]);
                $path = tempnam(sys_get_temp_dir(), 'slip-');
                file_put_contents($path, $body['body']);
                app()->terminating(fn () => @unlink($path));
                $file = new UploadedFile($path, pathinfo($doc->getClientOriginalName(), PATHINFO_FILENAME).'.pdf', 'application/pdf', null, true);
            }
            $payment->addMedia($file)->usingFileName($file->getClientOriginalName())->toMediaCollection('slip');

            return [$payment->fresh(), $old === null];
        });
        \App\Billing\SlipPayee::mark($payment);
        // Ход сделки в чате, как «Оплатил …» (`ClaimPayment`): документ — вложением. Сотрудник за менеджера — в «Историю».
        $deal = $payment->invoice->deal;
        if ($deal?->offer && $by->id === $deal->buyer_id) {
            ManagerSays::post($deal->offer, $by, 'Приложил документ об оплате', null, [$payment->slip()]);
        } elseif ($deal?->offer) {
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Документ об оплате за менеджера приложил '.$by->shortName()]);
        }

        // Первый документ к заявке Р.О.С. — теперь её можно проверить (`Payment::staffChecks`): сотрудникам то же «… сообщил об
        // оплате» с «Поступила», что и у новой заявки (пуш, Telegram).
        if ($first && $payment->staffChecks()) {
            app(Notify::class)->paymentClaimed(new PaymentClaimed($payment, $by));
        }
        // Экраны счёта и сделки в CRM и у менеджера — заново: файл и кнопки появляются сразу (событие заявки второй раз не шлём —
        // по нему прошёл бы шаг `AdvanceOnClaim`).
        app(PublishLiveUpdates::class)->payment(new PaymentClaimed($payment, $by));

        return $payment;
    }

    /**
     * «Убрать» документ сотрудником: заявка остаётся, у Р.О.С. снова «нет документа об оплате» — «Поступила» уходит. Менеджеру — в чат
     * машины словами площадки, как у «Не тот файл…» (`RejectManagerFile`, 05.12.2026): иначе он не узнает, что документа больше нет.
     */
    public function remove(Payment $payment, User $by): void
    {
        abort_unless(self::open($payment) && $payment->slip(), 404);
        $payment->clearMediaCollection('slip');
        $deal = $payment->invoice->deal;
        if ($offer = $deal?->offer_id ? Offer::find($deal->offer_id) : null) {
            $offer->log(OfferEventType::Note, $by, ['text' => 'Документ об оплате убрал '.$by->shortName()]);
            if ($deal->buyer) {
                $chat = app(\App\Chats\Actions\OpenChat::class)($offer, $deal->buyer, greet: false);
                app(\App\Chats\Actions\PlatformMessage::class)($chat, 'Документ об оплате '.Money::rub($payment->amount).' не подошёл. Нужен верный: '.$offer->title(), ask: \App\Chats\Needs::SLIP);
            }
        }
        app(PublishLiveUpdates::class)->payment(new PaymentClaimed($payment->fresh(), $by));
    }

    /**
     * У счёта без заявки — «Приложить документ об оплате» за менеджера (новая заявка на остаток): счёт документом (у ссылки на подбор
     * платят картой), отправлен менеджеру, есть что платить, заявки переводом ещё нет (есть — документ к ней, её кнопкой).
     * Только не ПРАЙМ (11.12.2026, владелец: «че тут прикладывать?»): деньги на счёт ПРАЙМ мы видим сами — выписка СберБизнеса
     * закрывает счёт (`MatchTransaction`), платёжка ничего не добавляет и заводит лишнюю заявку; документ нужен, где счёта не видно (Р.О.С.).
     */
    public static function opensFor(Invoice $invoice): bool
    {
        return $invoice->state === InvoiceState::Issued && $invoice->seller !== \App\Billing\Seller::Prime && ! $invoice->isOwed() && $invoice->isDocument() && $invoice->isShownToManager()
            && ! $invoice->claims->contains('source', PaymentSource::Bank) && round($invoice->remaining() - $invoice->claimed(), 2) > 0;
    }

    /** К заявке переводом, пока её не проверили (подтвердили или отклонили — документ уже часть решения). */
    public static function open(Payment $payment): bool
    {
        return $payment->state === PaymentState::Claimed && $payment->source === PaymentSource::Bank;
    }
}
