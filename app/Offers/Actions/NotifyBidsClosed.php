<?php

namespace App\Offers\Actions;

use App\Offers\BidState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Notifications\StaffNotice;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Facades\Notification;
use App\Telegram\Messages\BidsClosed;
use App\Telegram\Messages\BidsClosedPack;
use App\Telegram\Messages\SlotClosing;
use Illuminate\Support\Facades\DB;

/**
 * Раз в минуту: у открытых предложений, чей срок приёма прошёл, — сообщение владельцу, один раз на срок.
 * Продлили срок — он снова не совпадает с отмеченным, и после нового закрытия сообщение уйдёт заново.
 * Вышедшие слотом — иначе (владелец 03.10.2026): за час до срока одно сообщение на весь слот (`SlotClosing`), и в
 * сам срок по ним уже ничего, отметка та же. Продлили срок — после нового закрытия обычное «Приём закрыт».
 */
final class NotifyBidsClosed
{
    /** Слоты, закрывающиеся в ближайший час: одно сообщение на срок. */
    public function closing(): int
    {
        $offers = Offer::where('state', OfferState::Open)->whereNotNull('slot_at')
            ->where('bids_close_at', '>', now())->where('bids_close_at', '<=', now()->addHour())
            ->where(fn ($q) => $q->whereNull('bids_closed_notified_for')->orWhereColumn('bids_closed_notified_for', '!=', 'bids_close_at'))
            ->with('bids')->orderBy('id')->get();
        foreach ($offers->groupBy(fn (Offer $o) => $o->bids_close_at->toDateTimeString()) as $group) {
            DB::table('offers')->whereIn('id', $group->pluck('id'))->update(['bids_closed_notified_for' => DB::raw('bids_close_at')]);
            // Админам — в ленту, пушем и в Telegram (18.11.2026; было только Telegram).
            Notification::send(User::withRole(Role::Admin)->get(), new StaffNotice(new SlotClosing($group->values()), 'bids', 'Слот закрывается'));
        }

        return $offers->count();
    }

    /**
     * Закрылись по сроку — одно сообщение на момент закрытия (27.10.2026: в 17:00 закрывается пачка, было по сообщению на
     * каждое — 107 за час): одно — `BidsClosed`, несколько — `BidsClosedPack`. Без единого подтверждения — молча (07.11.2026,
     * владелец: «уведомления — только где нужен я»): выбирать нечего, машина сама уходит в «Без подтверждений».
     */
    public function __invoke(): int
    {
        // Отказ от сделки закрывает приём сразу (`ChangeOfferState` `refused`) — это не «приём закрыт», о нём уже сказали
        // (`DealEventNotice::dealCancelled`); вернули в продажу (`lapse_since`) — снова как все.
        $offers = Offer::where('state', OfferState::Open)->where('bids_close_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('refused_at')->orWhereNotNull('lapse_since'))
            ->where(fn ($q) => $q->whereNull('bids_closed_notified_for')->orWhereColumn('bids_closed_notified_for', '!=', 'bids_close_at'))
            ->with('bids')->orderBy('id')->get();
        foreach ($offers->groupBy(fn (Offer $o) => $o->bids_close_at->format('Y-m-d H:i')) as $group) {
            DB::table('offers')->whereIn('id', $group->pluck('id'))->update(['bids_closed_notified_for' => DB::raw('bids_close_at')]);
            if ($group->contains(fn (Offer $o) => $o->bids->contains('state', BidState::Active))) {
                Notification::send(User::withRole(Role::Admin)->get(), new StaffNotice($group->count() === 1 ? new BidsClosed($group->first()) : new BidsClosedPack($group->values()), 'bids', 'Приём закрыт'));
            }
        }

        return $offers->count();
    }
}
