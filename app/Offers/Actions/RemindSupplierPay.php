<?php

namespace App\Offers\Actions;

use App\Billing\WorkDays;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Notifications\YourTurnNotice;
use App\Offers\ExtraAsk;
use App\Offers\OfferEventType;
use App\Offers\SupplierInvoice;
use App\Support\Money;
use App\Workflow\Requirement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Напомнить менеджеру про счёт поставщика до его срока (22.12.2026, VW Polo 0328/046/01192/26: просьба «Оплатить счёт» дошла и была
 * прочитана 14.12, срок Альфы — пять рабочих дней — вышел 21.12, а наше напоминание стояло на 27.12). Два раза: на третий рабочий день
 * и в последний, в 10:00 по Москве, — сообщением в чат сделки с кнопками шага, а оно и лентой, и пушем, и в Telegram (`Notify::chat`).
 * Дата в сообщении — единственное исключение из «без сроков» (18.11.2026): срок не наш, по нему можно потерять машину (владелец
 * согласился 22.12.2026). Оплатил, отменили, доп. просьба держит ход — молчим. `remind_at` («Напомнить через…») — менеджера, не трогаем.
 * Срок уже вышел — менеджеру не пишем, это задача сотруднику (`Tasks\Sources\SupplierPay`).
 */
final class RemindSupplierPay
{
    /** Не дошло в 10:00 (выкладка) — в тот же день, но не позже: вчерашнее напоминание сегодня уже не о том. */
    private const FROM = 10;

    private const TILL = 20;

    /** @param bool $dry только посчитать @return list<array{requirement: Requirement, until: Carbon}> кому ушло (или ушло бы) */
    public function __invoke(bool $dry = false): array
    {
        $hour = now()->hour;
        if ($hour < self::FROM || $hour >= self::TILL) {
            return [];
        }
        $sent = [];
        foreach (self::open()->get() as $r) {
            $until = SupplierInvoice::payUntil($r->deal);
            if (! $until || ! self::today($until) || $r->supplier_nudged_at?->isToday() || ExtraAsk::holding($r->deal)) {
                continue;
            }
            if ($dry || $this->send($r->id, $until)) {
                $sent[] = ['requirement' => $r, 'until' => $until];
            }
        }

        return $sent;
    }

    /** Открытые просьбы оплатить счёт поставщика по идущим сделкам. */
    public static function open(): \Illuminate\Database\Eloquent\Builder
    {
        return Requirement::whereNull('done_at')->whereHas('deal', fn ($d) => $d->live())
            ->with(['deal.buyer', 'deal.offer.positions.stage.exits.to', 'deal.offer.media', 'stage']);
    }

    /** Сегодня — третий рабочий день от письма или последний день срока. */
    private static function today(Carbon $until): bool
    {
        if ($until->isToday()) {
            return true;
        }

        // Третий из пяти — за два рабочих дня до последнего.
        return WorkDays::sub($until->copy(), 2)->isToday();
    }

    private function send(int $id, Carbon $until): bool
    {
        // Под замком строки: два тика подряд не пришлют дважды.
        $r = DB::transaction(function () use ($id) {
            $r = Requirement::whereKey($id)->lockForUpdate()->first();
            if (! $r || $r->done_at || $r->supplier_nudged_at?->isToday()) {
                return null;
            }
            $r->update(['supplier_nudged_at' => now()]);

            return $r;
        });
        $deal = $r?->deal;
        if (! $deal?->isActive() || ! $deal->buyer || $deal->openRequirement?->id !== $r->id) {
            return false;
        }
        if ($deal->offer->chatOpenFor($deal->buyer)) {
            app(PlatformMessage::class)(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), self::text($r, $until), $r);
        } else {
            $deal->buyer->notify(new YourTurnNotice($r->load('offer')));
        }
        $deal->offer->log(OfferEventType::Note, null, ['text' => 'Напомнили менеджеру: счёт поставщика, срок '.$until->format('d.m')]);

        return true;
    }

    public static function text(Requirement $r, Carbon $until): string
    {
        $sum = $r->deal->supplierPayment();

        return 'Напоминаем про счёт от страховой'.($sum ? ' на '.Money::rub($sum) : '').', '.($until->isToday() ? 'сегодня последний день оплаты' : 'оплату ждут до '.$until->format('d.m'))
            ."\nПосле оплаты нужно приложить документ об оплате";
    }
}
