<?php

namespace App\Offers\Actions;

use App\Billing\InvoiceState;
use App\Billing\PaymentSource;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Deal;
use App\Offers\Documents\PaymentProofPdf;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Support\Ago;
use App\Support\Money;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Отказ от сделки…» (03.12.2026, Макаров: «покупатель отказался, Андрей согласовал — сотрудники не понимают, куда тыкать, и
 * менеджер не понимает»): одна дверь, когда идущая сделка менеджера срывается после «Беру в работу». Оформляет админ CRM
 * (`canManageCrm`, владелец: «только админы»), у менеджера кнопки нет. Шторка `x-offer.refuse-sheet`: причина, комментарий,
 * сообщение менеджеру в чат, что изменится (`effects`) и что с машиной:
 * - отдать другому подтвердившему или любому менеджеру — шторкой «Отдать» (`Give`), причина едет с её формой (`refuse[…]`,
 *   `GiveController`), здесь — `mark`;
 * - «Вернуть в продажу» на часы (`ResaleRefused`: никто не подтвердит — в архив и «не актуально») и «Решу позже» (машина ждёт во
 *   вкладке «Отказ от сделки», сама никуда не уходит) — `__invoke`;
 * - «Отказаться…» (11.12.2026, владелец: «часто письмо писать и не нужно») — «Вы уверены?» с выбором: «Да, отказаться» — `drop`
 *   сразу, без письма (`OfferController::refuse`, `next=drop`); «Написать поставщику…» — окно письма шаблоном «Поставщику: не
 *   актуально» (`Template::notActual`), пока письмо не ушло, ничего не случилось, ушло — `drop` (`MailController::send`). Итог
 *   один: сделка отменена, машина в «Архиве».
 * Почему — `deals.close_reason = refused`, `close_note` — причина словами; в «Историю» — запись. Имена не склоняются (владелец).
 */
final class RefuseDeal
{
    public const WHY = ['buyer' => 'Покупатель отказался', 'manager' => 'Менеджер отказался', 'other' => 'Другое'];

    public const SAY = 'Отказ согласован';

    public function __construct(private ChangeOfferState $change, private ResaleRefused $resale) {}

    /**
     * Идущая сделка менеджера (не гаражная, не аукцион, не через поставщика) — её отказ и передачу другому оформляет админ CRM, с
     * 08.12.2026 и модератор (владелец: «передавать сделку другому менеджеру — у модераторов как у админов»).
     */
    public static function allows(Offer $offer, ?User $user): bool
    {
        $deal = $offer->state === OfferState::Sold ? $offer->deal : null;

        return (bool) $user?->canEditDeals() && $deal?->isActive() && $deal->buyer_id && ! $deal->isGarage() && ! $deal->isAuction()
            && ! $deal->viaSupplier() && ! $offer->garageCar()->exists();
    }

    /**
     * Причина из формы (`refuse[why|note|say]`): шторка отказа, шторка «Отдать» и окно письма отказа. Нет — null.
     *
     * @return ?array{why: string, note: ?string, say: ?string}
     */
    public static function input(Request $request): ?array
    {
        if (! $request->filled('refuse.why')) {
            return null;
        }
        $data = $request->validate([
            'refuse.why' => ['required', Rule::in(array_keys(self::WHY))],
            'refuse.note' => ['nullable', 'string', 'max:500'],
            'refuse.say' => ['nullable', 'string', 'max:1000'],
        ])['refuse'];

        return ['why' => $data['why'], 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null, 'say' => filled($data['say'] ?? null) ? trim($data['say']) : null];
    }

    /** «Вернуть в продажу» на часы (`resale`) или «Решу позже» (`later`): сделка отменена, машина ждёт во вкладке или продаётся. */
    public function __invoke(Offer $offer, User $by, array $refuse, string $next, ?int $hours = null): Offer
    {
        if (! in_array($next, ['resale', 'later'], true) || ($next === 'resale' && SaleTerm::refusalLapses($offer) && ! in_array($hours, ResaleRefused::HOURS, true))) {
            throw ValidationException::withMessages(['refuse' => 'Что сделать с машиной']);
        }
        // В продажу без цены и фото не выйти — до отмены сделки, а не после неё (`ResaleRefused` проверит ещё раз).
        if ($next === 'resale') {
            ChangeOfferState::assertReady($offer);
        }
        $offer = DB::transaction(function () use ($offer, $by, $refuse) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $deal = $this->deal($offer, $by);
            // Приём закрыт сразу и сам машина никуда не уходит (`hold`): решает админ во вкладке «Отказ от сделки».
            $offer = ($this->change)($offer, OfferState::Open, $by, refused: true, hold: true);
            $this->mark($deal->fresh(), $by, $refuse);

            return $offer;
        });

        return $next === 'resale' ? ($this->resale)($offer->fresh(), $hours, $by) : $offer->fresh();
    }

    /**
     * «Отказаться…»: письмо «не актуально» ушло (`MailController::send`, окно письма из шторки отказа или из вкладки «Отказ от
     * сделки») или выбрали без письма (`letter: false`): сделка отменена с причиной, если ещё идёт, машина — в «Архив».
     */
    public function drop(Offer $offer, User $by, ?array $refuse, bool $letter = true): Offer
    {
        return DB::transaction(function () use ($offer, $by, $refuse, $letter) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            // Платёж поставщику мог прийти между проверкой `dropError` и нажатием (выписка) — под замком ещё раз.
            $paidDeal = $offer->state === OfferState::Sold ? $offer->deal : self::lastRefused($offer);
            if ($paidDeal && self::supplierPaid($paidDeal)) {
                throw ValidationException::withMessages(['refuse' => 'Поставщику уже заплатили, от машины не отказаться']);
            }
            if ($offer->state === OfferState::Sold) {
                $deal = $this->deal($offer, $by);
                if (! $refuse) {
                    throw ValidationException::withMessages(['refuse' => 'Почему отказ от сделки']);
                }
                $offer = ($this->change)($offer, OfferState::Open, $by, refused: true, hold: true);
                $this->mark($deal->fresh(), $by, $refuse);
            }
            if ($offer->state !== OfferState::Open || ! $offer->refused_at) {
                throw ValidationException::withMessages(['refuse' => 'Отказаться от машины уже нельзя']);
            }
            $offer = ($this->change)($offer, OfferState::Archived, $by);
            $offer->log(OfferEventType::Note, $by, ['text' => $letter ? 'Отказались от машины, поставщику: «не актуально»' : 'Отказались от машины без письма поставщику']);

            return $offer;
        });
    }

    /** Можно ли отказаться от машины письмом (`MailController::send` — до письма): нет — словами почему. */
    public static function dropError(Offer $offer, ?array $refuse, User $by): ?string
    {
        if ($offer->state === OfferState::Sold) {
            return match (true) {
                ! self::allows($offer, $by) => 'Отказ от этой сделки так не оформить',
                ! $refuse => 'Не выбрана причина отказа',
                self::supplierPaid($offer->deal) => 'Поставщику уже заплатили, от машины не отказаться',
                default => null,
            };
        }

        if ($offer->state !== OfferState::Open || ! $offer->refused_at || ! $by->canManageCrm()) {
            return 'Отказаться от машины уже нельзя';
        }
        // Во вкладке «Отказ от сделки» сделки уже нет — платили ли поставщику, говорит сорвавшаяся.
        $last = self::lastRefused($offer);

        return $last && self::supplierPaid($last) ? 'Поставщику уже заплатили, от машины не отказаться' : null;
    }

    /** Сорвавшаяся сделка машины во вкладке «Отказ от сделки» — последняя отменённая с причиной `refused`. */
    public static function lastRefused(Offer $offer): ?Deal
    {
        return Deal::where('offer_id', $offer->id)->where('close_reason', 'refused')->latest('cancelled_at')->latest('id')->first();
    }

    /**
     * Почему сорвалась: причина у сделки, запись в «Историю», менеджеру — сообщение в чат машины (не пустое). Зовут и сюда, и
     * «Отдать» с причиной (`GiveController`), когда прежняя сделка уже отменена `Give`.
     */
    public function mark(Deal $deal, User $by, array $refuse): void
    {
        $words = self::WHY[$refuse['why']].($refuse['note'] ? ', '.$refuse['note'] : '');
        $deal->forceFill(['close_reason' => 'refused', 'close_note' => mb_substr($words, 0, 500)])->save();
        $offer = $deal->offer;
        $manager = $deal->buyer;
        $offer->log(OfferEventType::Note, $by, ['text' => 'Отказ от сделки'.($manager ? ' ('.$manager->shortName().')' : '').': '.mb_strtolower(mb_substr($words, 0, 1)).mb_substr($words, 1)]);
        if ($manager && $refuse['say']) {
            $say = $refuse['say'];
            DB::afterCommit(fn () => app(PlatformMessage::class)(app(OpenChat::class)($offer->fresh(), $manager, greet: false), $say));
        }
    }

    /**
     * Что изменится — строками со значком (шторка, как «Передать»): счета, деньги менеджера, оплата поставщику, вывоз, письма
     * поставщику по сделке. Красным — что надо сделать руками.
     *
     * @param  bool  $auction  шторка «Передать на аукцион» (`TransferToAuction`): отдать другому там нельзя
     * @return list<array{0: string, 1: string, 2: bool}> значок, строка, красным ли
     */
    public static function effects(Deal $deal, bool $auction = false): array
    {
        $lines = [];
        $paid = 0.0;
        $claimed = 0.0;
        foreach ($deal->issuedInvoices()->where('state', '!=', InvoiceState::Void)->with(['payments', 'claims'])->get() as $invoice) {
            // Деньги — принятые оплаты без зачётов (`PaymentSource::soft`: удержанное вознаграждение, оплата по другой ссылке —
            // её деньги ниже, `credited`).
            $real = (float) $invoice->payments->reject(fn ($p) => in_array($p->source?->value, PaymentSource::soft(), true))->sum('amount');
            $paid += $real;
            if ($invoice->state === InvoiceState::Issued && $real <= 0) {
                // Как `CancelDeal::voidUnpaid`: заявка об оплате держит счёт — решают в «Оплатах».
                if ($invoice->claims->isNotEmpty()) {
                    $claimed += (float) $invoice->total;
                } else {
                    $lines[] = ['document', 'Неоплаченный счёт на '.Money::rub((float) $invoice->total).' аннулируется', false];
                }
            }
        }
        $paid += $deal->credited();
        if ($paid > 0) {
            $lines[] = ['alert', 'Вернуть менеджеру '.Money::rub($paid).', он уже оплатил', true];
        }
        if ($claimed > 0) {
            $lines[] = ['alert', 'Менеджер сообщил об оплате '.Money::rub($claimed).', проверить в «Оплатах»', true];
        }
        if (self::supplierPaid($deal)) {
            $lines[] = ['alert', 'Поставщику уже заплатили', true];
        }
        $trip = $deal->offer ? Transport::openFor($deal->offer) : null;
        if ($trip && ! $trip->taken()) {
            if ($trip->channel === Channel::Manager && $trip->executor_id === $deal->buyer_id) {
                $lines[] = ['logistics', 'Менеджер больше не забирает машину сам', false];
            } elseif (! $deal->offer->vendor?->pickup_on_arrival && $trip->created_at?->gte($deal->created_at)) {
                // `CancelDeal`: вывоз, заказанный под сделку, отменяется; «Отдать» другому его оставляет (`Give`).
                $lines[] = ['logistics', $auction ? 'Вывоз отменится' : 'Вывоз отменится, если не отдать другому', false];
            }
        }
        $wrote = $deal->offer ? Message::whereIn('thread_id', Thread::where('offer_id', $deal->offer_id)->select('id'))
            ->where('direction', Direction::Out)->where('created_at', '>=', $deal->created_at)->min('created_at') : null;
        if ($wrote) {
            $lines[] = ['mail', 'Поставщику уже писали по сделке '.Ago::day(Carbon::parse($wrote), true), false];
        }

        return $lines;
    }

    /** Поставщику заплатили (мы или покупатель с документом об оплате) — отказываться от машины поздно. */
    public static function supplierPaid(Deal $deal): bool
    {
        return $deal->supplierPaid() || ($deal->paysSupplierSelf() && PaymentProofPdf::files($deal)->isNotEmpty());
    }

    private function deal(Offer $offer, User $by): Deal
    {
        if (! self::allows($offer, $by)) {
            throw ValidationException::withMessages(['refuse' => 'Отказ от этой сделки так не оформить']);
        }

        return $offer->deal;
    }
}
