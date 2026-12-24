<?php

namespace App\Offers;

use App\Billing\FeeState;
use App\Http\Admin\OfferController;
use App\Http\Admin\PickupController;
use App\Logistics\Transport;
use App\Notifications\Notice;
use App\Users\User;

/**
 * Ответственность сотрудника — одна дверь (26.11.2026, владелец по просьбам сотрудников: «у Кати во вывозе красным только
 * просроченные и где срок обязывающего скоро сгорит», «уведомления ей только по назначению исполнителя», «Андрею мозг по оплатам
 * за ТС не выносить»). Кто за что — «Настройки → Ответственные» (`TabOwner`): вкладка, `scope` (`all` — вся, `urgent` — только
 * горящее), `notify` (пуш и Telegram по её строкам); строка `BINDING` — горящий срок обязывающего во всех вкладках (красным, без
 * уведомлений).
 *
 * - Горящее строки: срок обязывающего горит (`Binding::panicSql`); у сделки — шаг просрочен (`Position::isOverdue`); у вывоза —
 *   день вывоза прошёл, сутки без шага, сутки без исполнителя или документы не ушли (`lateSql`).
 * - Красный счётчик колеса и таб-бара — только своё (`wheel`, `total`); главный администратор видит всё, как раньше.
 * - Уведомление сотруднику пушем и в Telegram — только по своему (`wants`); не своё — строкой ленты, без всплывашки. У вкладки
 *   нет подписанных — тем, кто отвечает за её раздел (сводная «Все сделки» и т. п.), иначе как раньше всем.
 */
final class Responsibility
{
    public const ALL = 'all';

    public const URGENT = 'urgent';

    /** Не вкладка: горящий срок обязывающего во всех вкладках — красным счётчиком, без уведомлений и без «Только мои». */
    public const BINDING = 'binding';

    /**
     * Не вкладка: «Уведомлять обо всём» (27.11.2026, Андрей: «пока сотрудники не освоились — много проебов, пусть мне приходит всё»):
     * пуш, Telegram и всплывашка — как у ответственного за все вкладки (`wants`); лишнее человек выключает в своих настройках
     * уведомлений. Красные счётчики и «Только мои» эта строка не трогает (`assigned`, `TabOwner::presetsOf`).
     */
    public const EVERYTHING = 'everything';

    /**
     * Не вкладка: кто согласует «Беру в работу» за менеджера, нажатое модератором (07.12.2026, владелец: «у Андрея спрашивало»;
     * `Offers\TakeApprovals::pinged`): ему Telegram с кнопками и пуш, пока не ответит. Только админы; никого — всем админам.
     * Красные счётчики и «Только мои» не трогает.
     */
    public const TAKE_APPROVER = 'take_approver';

    /**
     * Не вкладка: кто руками отмечает оплату подбора (08.12.2026, владелец: «только Андрей и Дмитрий»; `Billing\FeeTakers`). Только
     * админы, владелец может всегда. Красные счётчики, «Только мои» и уведомления не трогает.
     */
    public const FEE_TAKER = 'fee_taker';

    /** Строки «Ответственных», что не вкладки. */
    public const SPECIAL = [self::EVERYTHING, self::BINDING, self::TAKE_APPROVER, self::FEE_TAKER];

    /**
     * Вывоз горит (одно условие для подгруппы вкладки и счётчика): день вывоза прошёл без «Забрал» (`Transport::isLate`), сутки у
     * логиста или назначен без созвона (`TickCommand::stuck`), сутки без исполнителя, документы СДЭКом не ушли за сутки. Рано забирать
     * (`Transport::EARLY_SQL`, 24.12.2026) — не горит: ждём поставщика, а не человека.
     */
    public static function lateSql(): string
    {
        $day = now()->subDay()->toDateTimeString();
        $today = now()->startOfDay()->toDateTimeString();

        return "(((transports.state = 'agreed' and transports.pickup_at < '{$today}')"
            ." or (transports.state in ('logist', 'assigned') and transports.assigned_at < '{$day}')"
            ." or (transports.state = 'new' and transports.undecided = false and transports.executor_id is null and transports.created_at < '{$day}')"
            ." or (transports.docs_by_cdek and transports.docs_sent_at is null and transports.docs_received_at is null and transports.executor_id is not null"
            ." and transports.state in ('logist', 'assigned', 'agreed') and transports.assigned_at < '{$day}'))"
            .' and not '.Transport::EARLY_SQL.')';
    }

    /**
     * Горит срок обязывающего — для ответственных и подгрупп: машина без покупателя (`Binding::buyerlessSql`). Сделка, что не
     * заплатила поставщику, не горит (26.11.2026, владелец: «на счёте постоянно бабок нету, это только нервирует»).
     */
    public static function hotSql(string $table = 'offers'): string
    {
        // С 26.11.2026 — только без покупателя: неоплата поставщику не горит (владелец: «на мозги капать не надо»).
        return Binding::buyerlessSql($table);
    }

    /** Подпись подгрупп горящего в вывозе и сделках — те же, что у предложений (`OfferController::HOT_GROUP`). */
    public const LATE_GROUP = 'Просрочено';

    /**
     * Красные счётчики колеса глазами человека: [числа, вкладка → ключ числа]. Своя вкладка целиком — прежнее «наше дело»
     * (`OfferController::badges`); только горящее — горящие строки (`{вкладка}_urgent`, у вкладок без своих сроков —
     * `{вкладка}_hot`); `BINDING` — горящий обязывающий в любой вкладке. Не своё — без красного. Главный администратор (не «глазами
     * сотрудника») — как раньше.
     *
     * @param  array<string, int>  $counts  `OfferController::counts`
     * @return array{0: array<string, int>, 1: array<string, string>}
     */
    public static function wheel(User $viewer, array $counts, ?int $as = null): array
    {
        $badges = array_diff_key(OfferController::badges(), ['all_deals' => true]);
        $whose = $as ? User::find($as) : $viewer;
        // Главный администратор и сотрудник без «Ответственных» — как раньше: все красные счётчики.
        if (! $whose || ($whose->isOwner() && ! $as) || ! self::assigned($whose)) {
            return [$counts, $badges];
        }
        $rows = TabOwner::of($whose);
        $watch = isset($rows[self::BINDING]);
        // С 13.12.2026 красное у вкладки — его задачи в ней (`App\Tasks\Counts::byTab`): общая вкладка Лизы и Алины, а письма Альфы —
        // у Андрея, и у каждого своё число; задача есть, а вкладка не его по «Ответственным» — число всё равно его.
        $tasks = \App\Tasks\Counts::byTab($whose);
        $out = [];
        foreach (array_keys(OfferController::PRESETS) as $key) {
            if (array_key_exists($key, OfferController::SUMMARIES) || $key === 'all') {
                continue;
            }
            $row = $rows[$key] ?? null;
            $hot = $counts[$key.'_hot'] ?? 0;
            $mine = $tasks[$key] ?? null;
            $n = match (true) {
                $row?->scope === self::URGENT => max($counts[$key.'_urgent'] ?? $hot, $mine ?? 0),
                // Своя целиком или есть свои задачи: свои задачи; горящего обязывающего больше — им (строки горящего обычно и есть дела).
                $row !== null || $mine !== null => max($mine ?? 0, $watch ? $hot : 0),
                $watch && $hot > 0 => $hot,
                default => null,
            };
            if ($n === null) {
                continue;
            }
            $counts[$key.'_mine'] = $n;
            $out[$key] = $key.'_mine';
        }

        return [$counts, $out];
    }

    /**
     * Сколько своего по своим вкладкам — бейдж «Предложений» в таб-баре CRM. Горящий обязывающий чужих вкладок (`BINDING`) сюда не
     * входит: с «Только мои» этих вкладок не видно, а число звало бы туда.
     */
    public static function total(User $user): int
    {
        [$counts, $badges] = self::wheel($user, OfferController::counts($user));
        $own = array_intersect_key($badges, TabOwner::of($user));

        return array_sum(array_map(fn (string $k) => (int) ($counts[$k] ?? 0), $own));
    }

    /** Отвечает ли человек за что-нибудь (иначе — всё как раньше: «Ответственных» ему не задали). */
    public static function assigned(User $user): bool
    {
        return array_diff_key(TabOwner::of($user), [self::EVERYTHING => true, self::TAKE_APPROVER => true, self::FEE_TAKER => true]) !== [];
    }

    /**
     * Пуш и Telegram этому человеку — его ли это (`Notice::via`). Не сотрудник, главный администратор, личка, уведомление не о
     * строке вкладки — да. Иначе — вкладки уведомления (`Notice::tabs`): его вкладка с `notify` целиком — да; «только горящее» —
     * если уведомление о горящем (`Notice::urgent`). У вкладки нет никого с `notify` — тем, кто отвечает за раздел (`fallback`).
     */
    public static function wants(User $user, Notice $notice): bool
    {
        if (! $user->isStaff() || $user->isOwner() || ! self::assigned($user) || isset(TabOwner::of($user)[self::EVERYTHING])) {
            return true;
        }
        $tabs = $notice->tabs();
        if ($tabs === null || $notice->personalTo($user)) {
            return true;
        }
        $rows = TabOwner::rows();
        $urgent = null;
        foreach ($tabs as $tab) {
            $subscribed = $rows->where('preset', $tab)->where('notify', true);
            $mine = $subscribed->firstWhere('user_id', $user->id);
            if ($mine && ($mine->scope !== self::URGENT || ($urgent ??= $notice->urgent()))) {
                return true;
            }
            // У вкладки нет ответственных вовсе (вкладка ожидания, никого не назначили) — раздел: «Все сделки», «Все черновики»…
            // Ответственные есть, но без уведомлений (Катя на «Оплатить поставщику») — тихо, другим не перекладываем.
            if ($rows->where('preset', $tab)->isEmpty() && ($section = self::section($tab)) !== null
                && $rows->where('preset', $section)->where('user_id', $user->id)->where('notify', true)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    /** Сводная раздела вкладки — у неё ответственные за раздел целиком (`OfferController::SUMMARIES`). */
    private static function section(string $tab): ?string
    {
        if (isset(DealTabs::ALL[$tab]) || $tab === 'finished') {
            return 'all_deals';
        }
        foreach (OfferController::SUMMARIES as $key => $tabs) {
            if (in_array($tab, (array) $tabs, true)) {
                return $key;
            }
        }

        return isset(PickupController::TABS[$tab]) ? 'pickup_assign' : 'all';
    }

    /**
     * Вкладки, где машина сейчас (`Notice::tabs` по умолчанию): своя вкладка раскладки — сделка посчитана заново, не из кэша
     * (уведомление уходит сразу после шага), — и вкладки вывоза, где её вывоз.
     *
     * @return list<string>
     */
    public static function tabsOf(Offer $offer): array
    {
        $tabs = [];
        $deal = $offer->state === OfferState::Sold ? Deal::active()->where('offer_id', $offer->id)->with(DealTabs::WITH)->first() : null;
        if ($deal && ! $deal->sellsFromGarage($deal->offer?->position()?->stage)) {
            $tab = DealTabs::rows(collect([$deal]))->first()['tab'];
            // «Ждём оплату ТС» — только долг за машину (`payingParts`); подбор ссылкой — «Нет оплаты подбора» ниже.
            $parts = $tab === 'paying' ? DealTabs::payingParts($deal) : [];
            if ($tab !== 'paying' || in_array('car', $parts, true)) {
                $tabs[] = $tab;
            }
        } else {
            $tabs[] = OfferTabs::fresh($offer);
        }
        // «Нет оплаты подбора» (11.12.2026) — на любом этапе и после закрытия сделки (`FeeState::owed`).
        if (FeeState::owed()->where('deals.offer_id', $offer->id)->exists()) {
            $tabs[] = 'paying_fee';
        }
        if ($offer->car_id) {
            foreach (array_keys(PickupController::TABS) as $tab) {
                if (PickupController::query($tab)->where('transports.car_id', $offer->car_id)->exists()) {
                    $tabs[] = $tab;
                }
            }
        }

        return array_values(array_unique($tabs));
    }

    /** Горит ли строка машины: срок обязывающего, просроченный шаг сделки, просроченный вывоз. */
    public static function urgentOffer(Offer $offer): bool
    {
        if (Offer::whereKey($offer->id)->whereRaw(self::hotSql())->exists()) {
            return true;
        }
        $deal = $offer->state === OfferState::Sold ? Deal::active()->where('offer_id', $offer->id)->first() : null;
        if ($deal && $offer->position()?->isOverdue()) {
            return true;
        }

        return $offer->car_id !== null && Transport::where('car_id', $offer->car_id)->where('current', true)->whereRaw(self::lateSql())->exists();
    }
}
