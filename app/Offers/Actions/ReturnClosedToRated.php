<?php

namespace App\Offers\Actions;

use App\Offers\BidState;
use App\Offers\Offer;
use App\Offers\OfferState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Приём кончился без подтверждений — черновиком в «Без подтверждений» (22.10.2026, владелец: «просто возвращал
 * с надписью „приём закрыт“, чтобы удобно либо в архив, либо снова опубликовать»; 29.10.2026 начальник — своей вкладкой,
 * не в «Оцененных»): метка `intake_closed_at` гаснет при следующей публикации. Опубликовано — значит идёт приём
 * (29.10.2026, владелец: «приём закрыт, но опубликовано — бред»): часы берут любую открытую с прошедшим сроком без живых
 * подтверждений, без окна — и ту, у которой последнее подтверждение отклонили или отозвали после срока, и пропущенную,
 * пока часы стояли. С планом «на аукцион» его забирает `SendToAuction` раньше.
 */
final class ReturnClosedToRated
{
    public function __construct(private ChangeOfferState $change) {}

    public function __invoke(): int
    {
        $n = 0;
        // Первый взгляд оценившего (`FirstLook`) кончается тем же сроком — его решает `FirstLook::due`.
        // Авто-снятие после отказа менеджера (`lapse_since`) решает `LapseRefused`; отказ от сделки без него («Решу позже»,
        // `RefuseDeal`, 03.12.2026) ждёт админа во вкладке «Отказ от сделки».
        $offers = Offer::where('state', OfferState::Open)->whereNull('auction_planned_at')->whereNull('first_look_until')->whereNull('lapse_since')
            ->whereNull('refused_at')
            ->where('bids_close_at', '<=', now())->whereDoesntHave('deal')
            ->whereDoesntHave('bids', fn ($b) => $b->whereIn('state', [BidState::Active, BidState::Accepted]))->get();
        foreach ($offers as $offer) {
            try {
                // Одной транзакцией: живая строка списка (`Offer::saved` → после коммита) уже видит метку и встаёт во
                // «Без подтверждений», а не на миг в «Оцененные».
                $offer = DB::transaction(function () use ($offer) {
                    $closed = $offer->bids_close_at;
                    $offer = ($this->change)($offer, OfferState::Draft, null);
                    // Во вкладку пришло, когда кончился приём, — не когда часы дошли (старые закрытые встали разом).
                    DB::table('offers')->where('id', $offer->id)->update(['intake_closed_at' => $closed, 'tab_at' => $closed]);

                    return $offer;
                });
                $n++;
                // Пока шёл приём, пришла заявка на приём (ТС едет к нам или уже стоит) — не в «Без подтверждений», а снова в «Без
                // продажной цены» (09.12.2026, Zeekr 0830/046/01121/26; `ReviveClosed::onIntake`, свою ошибку он пишет в лог сам).
                ReviveClosed::onIntake($offer->refresh());
            } catch (Throwable $e) {
                Log::warning('offers: приём закрыт, в «Без подтверждений» не ушло', ['offer' => $offer->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }
}
