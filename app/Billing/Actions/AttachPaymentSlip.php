<?php

namespace App\Billing\Actions;

use App\Billing\Events\PaymentClaimed;
use App\Billing\Invoice;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Chats\ManagerSays;
use App\Live\PublishLiveUpdates;
use App\Media\PhotosPdf;
use App\Notifications\Notify;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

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

    /** «Убрать» документ сотрудником: заявка остаётся, у Р.О.С. снова «нет документа об оплате» — «Поступила» уходит. */
    public function remove(Payment $payment, User $by): void
    {
        abort_unless(self::open($payment) && $payment->slip(), 404);
        $payment->clearMediaCollection('slip');
        if ($offer = $payment->invoice->deal?->offer_id ? Offer::find($payment->invoice->deal->offer_id) : null) {
            $offer->log(OfferEventType::Note, $by, ['text' => 'Документ об оплате убрал '.$by->shortName()]);
        }
        app(PublishLiveUpdates::class)->payment(new PaymentClaimed($payment->fresh(), $by));
    }

    /**
     * У счёта без заявки — «Приложить документ об оплате» за менеджера (новая заявка на остаток): счёт документом (у ссылки на подбор
     * платят картой), отправлен менеджеру, есть что платить, заявки переводом ещё нет (есть — документ к ней, её кнопкой).
     */
    public static function opensFor(Invoice $invoice): bool
    {
        return $invoice->state === \App\Billing\InvoiceState::Issued && ! $invoice->isOwed() && $invoice->isDocument() && $invoice->isShownToManager()
            && ! $invoice->claims->contains('source', PaymentSource::Bank) && round($invoice->remaining() - $invoice->claimed(), 2) > 0;
    }

    /** К заявке переводом, пока её не проверили (подтвердили или отклонили — документ уже часть решения). */
    public static function open(Payment $payment): bool
    {
        return $payment->state === PaymentState::Claimed && $payment->source === PaymentSource::Bank;
    }
}
