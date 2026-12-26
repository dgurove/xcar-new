<?php

namespace App\Billing;

use App\Garage\GaragePayer;
use App\Offers\Deal;
use Illuminate\Support\Facades\DB;

/**
 * Оплата подбора по сделке — одна дверь (11.12.2026, владелец: «надо бабки собрать», «во вкладке Гараж очень не хватает фильтра по
 * оплате услуг подбора — оплачено / не оплачено, да и во всех вкладках»). Подбор лежит в трёх местах: счёт подбора ссылкой
 * (`ChargeKind::Selection`: ДКП и «страховой напрямую», доля гаражной «платит менеджер», ПРАЙМ / Р.О.С. ссылкой), доля внутри счёта
 * ПРАЙМ за ТС (`InvoiceSplit::splits`) и, пока счёта нет, сумма по деньгам сделки (`Deal::selectionDue`, `ours`). Правила — те же,
 * что у «Оплат → Комиссий» (`InvoiceSplit::part`), второй копии нет.
 *
 * Ответ кладётся в сделку (`deals.fee_state`, `deals.fee_link`): чип «Подбор» окна «Фильтр» (`OfferFilters`) и вкладка «Нет оплаты
 * подбора» (`owedIds`) читают его без пересчёта. Пересчёт — после коммита любой записи счёта, договора и денег сделки (`touch`),
 * подстраховка — `deals:fee-state` ночью.
 */
final class FeeState
{
    public const PAID = 'paid';

    public const UNPAID = 'unpaid';

    public const UNSENT = 'unsent';

    public const UNKNOWN = 'unknown';

    /** Поставщик ещё не согласовал — ссылку отправлять рано (11.12.2026, `Deal::awaitsSupplier`). */
    public const EARLY = 'early';

    /** Не `none`: этим ключом чипы зовут пустое значение (`Facet::counts`). */
    public const ZERO = 'zero';

    /** Подписи вариантов чипа — по порядку. */
    public const LABELS = [
        self::UNPAID => 'Не оплачен',
        self::UNSENT => 'Не отправлен менеджеру',
        self::UNKNOWN => 'Сумма не назначена',
        self::EARLY => 'Поставщик не согласовал',
        self::PAID => 'Оплачен',
        self::ZERO => 'Без подбора',
    ];

    /** Подбор не оплачен: ссылка у менеджера, не отправлена или суммы ещё нет; до согласия поставщика (`EARLY`) — ещё не долг. */
    public const OWED = [self::UNPAID, self::UNSENT, self::UNKNOWN];

    /** Поля сделки, от которых зависит подбор. */
    public const DEAL_FIELDS = ['commission', 'amount', 'cost', 'share', 'scheme', 'garage_payer', 'buyer_id', 'buyer_later', 'cancelled_at', 'parallel', 'via', 'fee_seller', 'agreed_at'];

    /** @var array<int, true> */
    private static array $pending = [];

    /**
     * [состояние, подбор ссылкой]. Ссылкой — подбор отдельным счётом подбора, а не долей счёта за ТС (владелец: «если подбор включен в
     * счёт — в той вкладке отображать не надо»).
     *
     * @return array{0: string, 1: bool}
     */
    public static function of(Deal $deal): array
    {
        [$state, $link] = self::raw($deal);
        // Не отправлено и суммы нет — до согласия поставщика это не долг, а «рано» (11.12.2026, владелец: «пока поставщик не согласовал,
        // ссылку на оплату вообще нет смысла выставлять»). Ссылка, что уже у менеджера, — долг и до согласия.
        if (in_array($state, [self::UNSENT, self::UNKNOWN], true) && $deal->awaitsSupplier()) {
            return [self::EARLY, $link];
        }

        return [$state, $link];
    }

    /** @return array{0: string, 1: bool} */
    private static function raw(Deal $deal): array
    {
        if ($deal->cancelled_at !== null || $deal->parallel || ! $deal->buyer_id || $deal->garage_payer === GaragePayer::Us || $deal->viaSupplier() || $deal->isAuction() || $deal->isDirect()) {
            return [self::ZERO, false];
        }
        $invoices = ($deal->relationLoaded('invoices') ? $deal->invoices : $deal->invoices()->with('payments')->get())
            ->filter(fn (Invoice $i) => $i->direction === 'issued' && $i->state !== InvoiceState::Void);
        $links = $invoices->filter(fn (Invoice $i) => $i->kind === ChargeKind::Selection);
        $inside = $invoices->filter(fn (Invoice $i) => $i->kind === ChargeKind::Sale && InvoiceSplit::splits($i, $deal));
        $parts = $links->concat($inside)->map(fn (Invoice $i) => [$i, ...InvoiceSplit::part($i, $deal, 'fees')])->filter(fn (array $p) => $p[1] > 0.005);
        if ($parts->isNotEmpty()) {
            $open = $parts->filter(fn (array $p) => $p[2] + 0.005 < $p[1]);
            if ($open->isEmpty()) {
                return [self::PAID, $links->isNotEmpty()];
            }
            $byLink = $open->contains(fn (array $p) => $p[0]->kind === ChargeKind::Selection);

            return [$open->contains(fn (array $p) => $p[0]->isShownToManager()) ? self::UNPAID : self::UNSENT, $byLink];
        }

        return self::expected($deal);
    }

    /** Счёта с подбором ещё нет: что будет по деньгам сделки. @return array{0: string, 1: bool} */
    private static function expected(Deal $deal): array
    {
        // Гаражная «платит менеджер» — наша доля ссылкой (`selectionDue`); не вписана — суммы нет.
        if ($deal->isGarageManager()) {
            return $deal->share === null ? [self::UNKNOWN, true] : ((int) $deal->share > 0 ? [self::UNSENT, true] : [self::ZERO, false]);
        }
        // Гаражная Совкомбанка до «Продаю» и вознаграждение не назначено — суммы подбора нет (`rewardPending`, 22.11.2026).
        if (($deal->namesBuyer() && $deal->amount === null) || $deal->rewardPending()) {
            return [self::UNKNOWN, $deal->paysSelection()];
        }
        if ($deal->paysSelection()) {
            return $deal->selectionDue() > 0 ? [self::UNSENT, true] : [self::ZERO, false];
        }
        if ($deal->isPrime()) {
            $ours = $deal->ours();

            return match (true) {
                $ours === null => [self::UNKNOWN, false],
                $ours <= 0 => [self::ZERO, false],
                default => [self::UNSENT, $deal->splitsSelection()],
            };
        }

        return [self::ZERO, false];
    }

    /** Пересчитать и записать в сделку; изменилось — true. */
    public static function sync(Deal $deal): bool
    {
        [$state, $link] = self::of($deal);
        if ($deal->fee_state === $state && (bool) $deal->fee_link === $link) {
            return false;
        }
        // Мимо событий модели: запись не трогает ни «Оплат», ни счетов; машину для раскладки вкладок уже отметила запись счёта.
        DB::table('deals')->where('id', $deal->id)->update(['fee_state' => $state, 'fee_link' => $link]);
        $deal->setRawAttributes([...$deal->getAttributes(), 'fee_state' => $state, 'fee_link' => $link], true);

        return true;
    }

    /** Запись тронула подбор сделки — пересчитать после коммита, один раз на сделку. */
    public static function touch(?int $dealId): void
    {
        if (! $dealId || isset(self::$pending[$dealId])) {
            return;
        }
        self::$pending[$dealId] = true;
        DB::afterCommit(function () use ($dealId) {
            unset(self::$pending[$dealId]);
            if ($deal = Deal::find($dealId)) {
                self::sync($deal);
                // Подбор оплачен, а сделка ждала только его — закрывается сама (25.12.2026, `FeeGate`). Ошибка не роняет запись денег:
                // догонит `deals:fee-state`.
                if ($deal->isActive() && in_array($deal->fee_state, [self::PAID, self::ZERO], true)) {
                    $by = auth()->user();
                    rescue(fn () => FeeGate::release($dealId, $by?->canEditDeals() ? $by : null));
                }
            }
        });
    }

    /**
     * Машины вкладки «Нет оплаты подбора» (11.12.2026, владелец: «и выставлена, и не выставлена ссылка на оплату услуг подбора; если
     * подбор включён в счёт — не надо»; в тот же день: «не после „Беру в работу“, а после согласия поставщика»): сделка не отменена,
     * подбор ссылкой не оплачен (`OWED`; до согласия поставщика неотправленное — `EARLY`, сюда не входит). Закрытых с долгом с
     * 25.12.2026 не бывает (`FeeGate`), но если такая есть (аннулировали оплату после закрытия) — она здесь же.
     * @return list<int>
     */
    public static function owedIds(): array
    {
        return self::owed()->pluck('deals.offer_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Сделки вкладки «Нет оплаты подбора» запросом. */
    public static function owed(): \Illuminate\Database\Eloquent\Builder
    {
        return Deal::query()->whereNull('deals.cancelled_at')->where('deals.parallel', false)->where('deals.fee_link', true)
            ->whereIn('deals.fee_state', self::OWED);
    }

    /** Подбор машины для чипа: последняя неотменённая сделка (`$offerId` — SQL номера машины). */
    public static function sql(string $offerId): string
    {
        return "(select fd.fee_state from deals fd where fd.offer_id = {$offerId} and fd.cancelled_at is null and fd.parallel = false order by fd.id desc limit 1)";
    }
}
