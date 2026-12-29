<?php

namespace App\Http\Admin;

use App\Billing\ChargeKind;
use App\Billing\DealDebt;
use App\Billing\FeeState;
use App\Billing\InvoiceState;
use App\Garage\Actions\MarkGarageSold;
use App\Garage\CarState;
use App\Live\Rows;
use App\Media\PhotosPdf;
use App\Offers\Actions\AttachSignedContract;
use App\Offers\Actions\ChangeDealScheme;
use App\Offers\Actions\DeclineBySupplier;
use App\Offers\Actions\MarkContractSigned;
use App\Offers\Actions\MarkSoldDeal;
use App\Offers\Actions\ReopenDeal;
use App\Offers\Actions\RestoreDeclined;
use App\Offers\Actions\SetDealDate;
use App\Offers\Actions\SetReceiver;
use App\Offers\Actions\TalkPrice;
use App\Offers\Actions\UpdateDealMoney;
use App\Offers\Binding;
use App\Offers\CarWindow;
use App\Offers\Deal;
use App\Offers\DealDates;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Documents\SignedContractPdf;
use App\Offers\Giving;
use App\Offers\Offer;
use App\Offers\OfferFilters;
use App\Offers\OfferNumber;
use App\Offers\OfferState;
use App\Support\Detail;
use App\Support\Facets\Common;
use App\Support\Facets\Facet;
use App\Support\Facets\Facets;
use App\Support\Facets\Option;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\Money;
use App\Support\Sort;
use App\Support\Table\ColRole;
use App\Support\Table\Column;
use App\Support\Table\Table;
use App\Users\User;
use App\Workflow\Actions\RejectManagerFile;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Outcome;
use App\Workflow\Position;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class DealController
{
    // «Ваш ход» вместо «Горит» (27.10.2026, владелец: рыжее только когда от нас что-то нужно; чужая просрочка — не наш ход).
    // С 16.11.2026 сделка — состояние предложения: вкладки сделки живут в «Предложениях» (`OfferController::DEAL_TABS`), этот
    // контроллер рисует их строки (`tab`), прежний адрес `/work/deals` отвечает 301 (`index`).
    public const SORTS = ['deadline' => ['Срок', 'asc'], 'binding' => ['Срок обязывающего', 'asc'], 'fresh' => ['Дата', 'desc'], 'amount' => ['Сумма', 'desc']];

    /**
     * Прежние «Сделки» (`/work/deals`) — 301 в вкладки «Предложений»: «Ваш ход» с делами, «Ждём менеджера / поставщика» —
     * «Согласование» с чипом «Чей ход», «Оплата», «Все» — «Все» предложений, «Закончены» — «Закрыты»; `?peek=` сделки —
     * номером машины.
     */
    public function index(Request $request)
    {
        $preset = (string) $request->query('preset', 'us');
        $to = match (true) {
            $preset === 'pay' => 'paying',
            in_array($preset, ['all', 'active'], true) => 'all',
            $preset === 'done' => 'finished',
            // Дела прежнего «Ваш ход» — в свои этапы (16.11.2026).
            default => match ((string) $request->query('todo')) {
                'reply' => 'answered', 'write', 'request' => 'letter', 'reprice' => 'reprice', 'invoice' => 'bill', default => 'agree',
            },
        };
        $to = ['preset' => $to];
        $keep = array_intersect_key($request->query(), array_flip(['q', 'manager', 'vendor']));
        if (($peek = $request->query('peek')) && ($deal = Deal::with('offer')->find($peek))) {
            $keep['peek'] = $deal->offer?->number;
        }

        return redirect('/offers?'.http_build_query($to + $keep), 301);
    }

    /**
     * Окно строки вкладки сделки: ключ — номер машины. Модератору — то же окно машины (17.11.2026, владелец: «модераторам полный
     * доступ ко всем сделкам»; до того — урезанное окно документов `admin.deals.docs-window`).
     */
    private static function window(Request $request, string $key): mixed
    {
        return CarWindow::of($request, OfferNumber::find($key));
    }

    public function tab(Request $request, string $preset)
    {
        // Окно машины — одно на все списки (`CarWindow`); модератору (14.11.2026, `canEditDeals`) — окно документов.
        $detail = Detail::of($request, fn (string $key) => self::window($request, $key));
        if ($detail->framed()) {
            return $detail->response();
        }
        $stage = "(select left(md5(coalesce(b.name, s.name)), 8) from offer_positions p join workflow_stages s on s.id = p.stage_id
            left join workflow_blocks b on b.id = s.block_id where p.offer_id = deals.offer_id and p.track = 'sale' order by p.id limit 1)";
        $staged = isset(DealTabs::ALL[$preset]);
        // Шапка вкладки (17.11.2026): под кнопками — «Горит срок обязывающего»; остальное и параметры машины, денег и сроков
        // (`OfferFilters`) — в окне «Фильтр»; «Во вкладке» — вход в блок шага продажи (вкладка сделки — блок).
        $since = "(select coalesce(p.block_entered_at, p.entered_at) from offer_positions p where p.offer_id = deals.offer_id and p.track = 'sale' limit 1)";
        $facets = Facets::for($request, 'crm-deals', ...[
            Common::manager('deals.buyer_id'),
            Common::vendor('(select vendor_id from offers where offers.id = deals.offer_id)'),
            // Этап — блок маршрута по имени (как в строке): у разных вендоров одноимённые блоки — один вариант.
            Facet::column('stage', 'Этап', ['этап', 'этапа', 'этапов'], $stage)->icon('route')->labels(fn (array $keys) => DB::table('workflow_stages as s')
                ->leftJoin('workflow_blocks as b', 'b.id', '=', 's.block_id')
                ->selectRaw('distinct left(md5(coalesce(b.name, s.name)), 8) as k, coalesce(b.name, s.name) as name')
                ->whereRaw('left(md5(coalesce(b.name, s.name)), 8) in ('.implode(',', array_fill(0, max(count($keys), 1), '?')).')', $keys ?: [''])
                ->get()->mapWithKeys(fn ($r) => [$r->k => new Option($r->k, $r->name)])->all()),
            // Срок — шаг сделки просрочен или нет; у закрытых сделок срока нет — «в срок».
            Facet::column('due', 'Срок', ['срок', 'срока', 'сроков'], '(case when '.Deal::ACTIVE_SQL." and exists (select 1 from offer_positions p
                where p.offer_id = deals.offer_id and p.track = 'sale' and p.deadline_at < now()) then 'late' else 'ok' end)")
                ->labels(fn (array $keys) => array_intersect_key(['late' => new Option('late', 'Просрочено'), 'ok' => new Option('ok', 'В срок')], array_flip($keys)))->icon('wait'),
            // Срок обязывающего горит, а поставщику не заплачено (19.10.2026, `Offers\Binding`).
            // Во «Оплатить поставщику» не горит (27.11.2026, владелец: «бабки на счёте редко есть — не светить красным»).
            ...($preset === 'payout' ? [] : [Facet::toggle('binding', 'Горит срок обязывающего', fn ($q) => $q->whereHas('offer', fn ($o) => Binding::scope($o, 'deal')))->dot('danger')->quick()->icon('urgent')]),
            Facet::column('garage', 'Гараж', ['вид', 'вида', 'видов'], "(case when deals.garage_payer is null then 'deal' else 'garage' end)")->icon('garage')
                ->labels(fn (array $keys) => array_intersect_key(['deal' => new Option('deal', 'Без гаража'), 'garage' => new Option('garage', 'Гаражные')], array_flip($keys))),
            ...OfferFilters::for('deals.offer_id', $request->user()->canManageCrm(), $since),
        ])->saving('offers');
        $askedSort = $request->query('sort');
        // «Чей ход» не запоминается: вкладки прежде были вкладками, не фильтром — в соседней вкладке он путал бы.
        ListPrefs::sync($request, 'crm-deals', keep: array_values(array_diff($facets->keys(), OfferController::ONCE)));
        OfferController::forgetBindingSort($request, $askedSort);
        $searching = $facets->searching();
        $sort = Sort::from($request->query('sort'), self::SORTS, 'deadline');
        // Сортировка — первой строкой окна «Фильтр» (`Facets::sorted`, 21.12.2026): до `apply`, окно рисуется там.
        $facets->sorted($sort);

        // Гаражные — тоже сделки (27.10.2026, владелец: «в сделках их стоит отображать»; с 13.10 их здесь не было).
        $q = Deal::query()->with([...DealTabs::WITH, ...User::withAvatar('buyer.media')])->withCount('parallels')
            // Параллельные (07.11.2026) — не свои строки: они в сделке своей машины, у строки метка «+N параллельно».
            ->where(fn ($w) => $w->where('deals.parallel', false)->orWhereNotNull('deals.closed_at'));
        if ($searching) {
            // Лупа — по всем сделкам: номер предложения, VIN, марка, убыток, менеджер.
            $term = trim((string) $request->query('q'));
            $q->where(fn ($w) => $w->whereHas('offer', fn ($o) => $o->searchCrm($term))
                ->orWhereHas('buyer', fn ($u) => $u->search($term)));
        } else {
            self::scope($q, $preset);
        }
        $facets->apply($q);
        $dir = $sort->dir();
        match ($sort->key) {
            'fresh' => $q->orderBy('created_at', $dir),
            'amount' => $q->orderByRaw("amount {$dir} nulls last"),
            'binding' => $q->orderByRaw("(select binding_until from offers where offers.id = deals.offer_id) {$dir} nulls last"),
            // По сроку — сначала ответ поставщика (как непрочитанное письмо), потом прочий наш ход, потом остальное.
            default => $q->orderByRaw(self::turnRank())->orderByRaw("(select min(deadline_at) from offer_positions where offer_positions.offer_id = deals.offer_id) {$dir} nulls last"),
        };
        $q->orderByDesc('deals.id');
        // Группы собираются в памяти по всему списку, до сужения строк живого обновления (`Rows::only`): числа вкладок дел
        // клиент берёт из того же ответа (`data-pill-count`), а строки рисуются только запрошенные. Ключ строки — номер машины.
        $whole = ! $searching && $staged ? (clone $q)->get() : null;
        Rows::only($q, fn ($q, array $keys) => $q->whereHas('offer', fn ($o) => $o->whereIn('offers.number', $keys)));
        $live = Rows::keys();
        // Вкладка этапа (16.11.2026, владелец: «сначала наше дело, потом кого ждём»): дела зелёными группами по тому, что сделать,
        // дальше «Ждём менеджера», «Ждём поставщика». Числа групп — по всему списку, строки живого обновления — только запрошенные.
        // «Менеджер должен нам» — сверху итог: кто сколько должен нам (27.10.2026, `DealDebt`); с 24.11.2026 — и бывшая «Оплата за
        // подбор» (`payingGroups`).
        $debts = $whole !== null && in_array($preset, ['paying', 'paying_fee'], true) ? self::debts($whole) : null;
        $groups = match (true) {
            $whole === null => null,
            $preset === 'reward' => self::rewardGroups($whole),
            $debts !== null && $preset === 'paying_fee' => self::feeGroups($whole, $live),
            $debts !== null => self::payingGroups($whole, $live),
            default => self::stageGroups($whole, $live),
        };
        $table = ListView::isTable(ListView::pick($request, 0));
        $deals = match (true) {
            $whole !== null => new LengthAwarePaginator([], $whole->count(), 1),
            $table => ListView::paginate($request, $q),
            default => $q->paginate(ListView::perPage($request, ListView::PER_ROWS))->withQueryString(),
        };
        $user = $request->user();

        return view('admin.deals.index', [
            'groups' => $groups,
            'debts' => $debts,
            'deals' => $deals,
            'preset' => $preset,
            // Колесо — вкладки «Предложений» с разделами (16.11.2026).
            'presets' => OfferController::presets($user),
            'sections' => OfferController::sections($user),
            'counts' => OfferController::counts($user),
            'sort' => $sort,
            'facets' => $facets,
            'detail' => $detail,
        ]);
    }

    /**
     * Группы вкладки этапа: наши дела по тому, что сделать (`Position::todo`, заголовок — дело), дальше кого ждём. Внутри — кто
     * дольше ждёт. Кнопки «Отправить заявку» у группы заявки поставщику нет (16.11.2026, владелец: «не нужна эта кнопка вообще»).
     *
     * @return Collection<string, array{title: string, ours: bool, size: int, rows: Collection}>
     */
    private static function stageGroups(Collection $deals, ?array $live): Collection
    {
        $rows = DealTabs::rows($deals)->values();
        $wait = DealTabs::WAITS;
        $groups = $rows->groupBy(fn (array $r) => $r['todo'] ? 'do:'.$r['todo']['key'] : 'wait:'.DealTabs::waits($r['deal']))
            ->map(function (Collection $rows, string $key) use ($wait) {
                $first = $rows->first();
                $ours = str_starts_with($key, 'do:');
                $since = fn (array $r) => ($r['todo']['since'] ?? $r['deal']->offer?->position()?->entered_at)?->getTimestamp() ?? PHP_INT_MAX;

                return [
                    'title' => $ours ? ($first['todo']['group'] ?? DealTabs::TODO_TITLES[$first['todo']['title']] ?? $first['todo']['title']) : DealTabs::waitTitle(substr($key, 5)),
                    // Тихое дело (заявка Каркаде) — название группы не зелёным.
                    'ours' => $ours && empty($first['todo']['quiet']), 'rank' => $ours ? $first['todo']['rank'] : 1000 + array_search(strtok(substr($key, 5), ':'), array_keys($wait), true),
                    // Письмо шага согласования не ушло — группа красным (17.11.2026, владелец).
                    // Данные паспорта не распознались и договор не отправлен при оплаченном счёте — тоже (18.11.2026).
                    // Поставщик отказал (30.11.2026) — тоже: сделка, скорее всего, не состоится.
                    'danger' => str_starts_with($key, 'do:letter-agree:') || in_array($key, ['do:gap:unread', 'do:contract:unread', 'do:contract:paid', 'do:reply:declined'], true),
                    'size' => $rows->count(),
                    'rows' => $rows->sortBy($since)->map(fn (array $r) => ['deal' => $r['deal'], 'todo' => $r['todo'] ?? ['key' => '', 'title' => '', 'rank' => 0, 'since' => null, 'button' => null], 'docs' => $r['docs'] ?? null])->values(),
                ];
            })->sortBy([['rank', 'asc'], ['title', 'asc']]);

        return $live === null ? $groups : $groups->map(fn (array $g) => [...$g, 'rows' => $g['rows']->filter(fn ($r) => in_array((string) $r['deal']->offer?->number, $live, true))->values()])
            ->filter(fn (array $g) => $g['rows']->isNotEmpty());
    }

    /**
     * «Назначить вознаграждение» (30.11.2026): деньги уже пришли — первыми (ждут счёт), дальше остальные. У строки — «Назначить»:
     * окно машины, в ходе сделки первой — «Назначить вознаграждение» (03.12.2026, владелец: «начальник не понимает, что тут
     * нажимать»; до того кнопка уводила на страницу к «Продаже», где было мелкое слово «Назначить»).
     */
    private static function rewardGroups(Collection $deals): Collection
    {
        $none = ['key' => '', 'title' => '', 'rank' => 0, 'since' => null, 'button' => null];
        $row = fn (Deal $d) => ['deal' => $d, 'todo' => [...$none, 'key' => 'reward', 'title' => 'Назначить вознаграждение',
            'button' => ['label' => 'Назначить', 'row' => true]]];
        [$paid, $rest] = $deals->partition(fn (Deal $d) => $d->credited() > 0);
        $groups = collect();
        foreach ([['do:reward-paid', 'Оплата пришла', $paid, -1], ['do:reward', 'Назначить вознаграждение', $rest, 0]] as [$key, $title, $set, $rank]) {
            if ($set->isNotEmpty()) {
                $groups[$key] = ['title' => $title, 'ours' => true, 'rank' => $rank, 'size' => $set->count(), 'rows' => $set->map($row)->values()];
            }
        }

        return $groups;
    }

    /**
     * «Ждём оплату ТС» (26.11.2026): сделки шага оплаты, долг за машину. Группы: «Подтвердить оплату» (менеджер сообщил — «Пришли»),
     * наши дела шага оплаты (`stageGroups`), остальное — «Ждём менеджера». Строка — долг сделки (`DealDebt`: за что, сколько, срок), в
     * группе сначала просроченные, дальше по сроку; сумма — в заголовке группы.
     *
     * @return Collection<string, array>
     */
    private static function payingGroups(Collection $deals, ?array $live): Collection
    {
        $stage = array_flip(DealTabs::paying('car'));
        $none = ['key' => '', 'title' => '', 'rank' => 0, 'since' => null, 'button' => null];
        // Заявка своей вкладки (08.12.2026): здесь — по счёту за ТС, и только наша проверка.
        $claimOf = fn (Deal $d) => self::claimOf($d, ChargeKind::Sale);
        [$claimed, $rest] = $deals->partition(fn (Deal $d) => $claimOf($d) !== null);
        [$onStep, $others] = $rest->partition(fn (Deal $d) => isset($stage[$d->offer_id]));

        $groups = collect();
        if ($claimed->isNotEmpty()) {
            $groups['do:claimed'] = ['title' => 'Подтвердить оплату', 'ours' => true, 'rank' => -1, 'size' => $claimed->count(),
                'rows' => $claimed->map(fn (Deal $d) => ['deal' => $d, 'todo' => [...$none, 'key' => 'claim', 'claim' => $claimOf($d)]])];
        }
        // Шаг оплаты — как вкладка этапа: наши дела и «Ждём поставщика» своими группами; «Ждём менеджера» — одной группой.
        $waiting = $others->map(fn (Deal $d) => ['deal' => $d, 'todo' => $none]);
        foreach (self::stageGroups($onStep, null) as $key => $g) {
            if ($key === 'wait:manager') {
                $waiting = $waiting->concat($g['rows']);
            } else {
                $groups[$key] = $g;
            }
        }
        if ($waiting->isNotEmpty()) {
            $groups['wait:manager'] = ['title' => 'Ждём менеджера', 'ours' => false, 'rank' => 1000, 'size' => $waiting->count(), 'rows' => $waiting];
        }

        return self::withDebts($groups, $live, fn (Deal $d) => DealDebt::of($d));
    }

    /**
     * «Нет оплаты подбора» (11.12.2026, владелец: «все, по которым менеджер нажал „Беру в работу“, и выставлена, и не выставлена
     * ссылка на оплату услуг подбора; если подбор включён в счёт — не надо»; круг — `FeeState::owed`). Группы: «Отправить ссылку»
     * (счёт подбора есть, менеджеру не ушёл — кнопка), «Подтвердить оплату» (менеджер сообщил), «Сумма не назначена» (вознаграждение
     * или доля гаража — окно машины), «Ссылки ещё нет» (сумма есть, счёт подбора не встал), «Ждём оплату» (ссылка у
     * менеджера). Строка — долг за подбор (`DealDebt::fee`), сумма — в заголовке группы.
     *
     * @return Collection<string, array>
     */
    private static function feeGroups(Collection $deals, ?array $live): Collection
    {
        $none = ['key' => '', 'title' => '', 'rank' => 0, 'since' => null, 'button' => null];
        $unsentBill = fn (Deal $d) => $d->invoices->first(fn ($i) => $i->kind === ChargeKind::Selection && $i->direction === 'issued'
            && $i->state === InvoiceState::Issued && ! $i->isShownToManager());
        $claimOf = fn (Deal $d) => self::claimOf($d, ChargeKind::Selection);
        $plan = [
            ['do:issue', 'Отправить ссылку', -2, fn (Deal $d) => $unsentBill($d) !== null, fn (Deal $d) => ['key' => 'issue', 'issue' => $unsentBill($d)]],
            ['do:claimed', 'Подтвердить оплату', -1, fn (Deal $d) => $claimOf($d) !== null, fn (Deal $d) => ['key' => 'claim', 'claim' => $claimOf($d)]],
            // Кнопки нет: строка и так открывает окно машины, «Назначить вознаграждение» — в его ходе сделки.
            ['do:fee-sum', 'Сумма не назначена', 0, fn (Deal $d) => $d->fee_state === FeeState::UNKNOWN, fn (Deal $d) => ['key' => 'fee-sum']],
            ['do:fee-none', 'Ссылки ещё нет', 1, fn (Deal $d) => $d->fee_state === FeeState::UNSENT, fn (Deal $d) => []],
            ['wait:fee', 'Ждём оплату', 1000, fn (Deal $d) => true, fn (Deal $d) => []],
        ];
        $groups = collect();
        $rest = $deals;
        foreach ($plan as [$key, $title, $rank, $test, $todo]) {
            [$set, $rest] = $rest->partition($test);
            if ($set->isNotEmpty()) {
                $groups[$key] = ['title' => $title, 'ours' => str_starts_with($key, 'do:'), 'danger' => $key === 'do:issue', 'rank' => $rank,
                    'size' => $set->count(), 'rows' => $set->map(fn (Deal $d) => ['deal' => $d, 'todo' => [...$none, ...$todo($d)]])->values()];
            }
        }

        return self::withDebts($groups, $live, fn (Deal $d) => DealDebt::fee($d));
    }

    /** Заявка менеджера об оплате, которую проверяем мы, по открытому счёту этого вида (подбор — по всем, кроме счёта за ТС). */
    private static function claimOf(Deal $deal, ChargeKind $kind)
    {
        return $deal->invoices->filter(fn ($i) => $i->direction === 'issued' && $i->state === InvoiceState::Issued
            && ($kind === ChargeKind::Sale ? $i->kind === ChargeKind::Sale : $i->kind !== ChargeKind::Sale))
            ->flatMap(fn ($i) => $i->claims->each(fn ($p) => $p->setRelation('invoice', $i)))->filter(fn ($p) => $p->staffChecks())->sortBy('paid_at')->first();
    }

    /** Долг каждой строки, порядок (просроченные, дальше по сроку) и сумма группы; живое обновление — только запрошенные строки. */
    private static function withDebts(Collection $groups, ?array $live, \Closure $debtOf): Collection
    {
        return $groups->map(function (array $g) use ($live, $debtOf) {
            $rows = collect($g['rows'])->map(fn ($r) => [...$r, 'debt' => $debtOf($r['deal'])])
                ->sortBy(fn ($r) => [$r['debt']?->late() ? 0 : 1, $r['debt']?->due?->getTimestamp() ?? PHP_INT_MAX])->values();
            $sum = $rows->sum(fn ($r) => $r['debt']?->owed ?? 0);
            if ($live !== null) {
                $rows = $rows->filter(fn ($r) => in_array((string) $r['deal']->offer?->number, $live, true))->values();
            }

            return [...$g, 'size' => $g['size'], 'rows' => $rows, 'sum' => $sum];
        })->filter(fn (array $g) => $live === null || $g['rows']->isNotEmpty())->sortBy('rank');
    }

    /**
     * «Оплата» — кто сколько должен (27.10.2026): группы по менеджеру (аукцион — своей группой), у группы сумма и просрочено;
     * первыми — у кого больше просрочено, внутри — просроченные, дальше по сроку. Весь список одной страницей.
     *
     * @return array{owed: float, overdue: float, groups: Collection<string, array>}
     */
    private static function debts(Collection $deals, bool $all = false): array
    {
        // Вкладка «Оплата» (`all`, 16.11.2026) — и те, у кого долга нет: счёта ещё нет или оплачено, ждём поставщика.
        $rows = $deals->map(fn (Deal $deal) => ['deal' => $deal, 'debt' => DealDebt::of($deal)])->filter(fn ($r) => $all || ($r['debt'] && ! $r['debt']->paid()));
        $groups = $rows->groupBy(fn ($r) => ($w = $r['deal']->holderWord()) ? 'holder:'.$w : 'manager:'.$r['deal']->buyer_id)->map(fn (Collection $rows) => [
            'title' => $rows->first()['deal']->holderWord() ?? ($rows->first()['deal']->buyer?->name ?? 'Без менеджера'),
            'owed' => $rows->sum(fn ($r) => $r['debt']?->owed ?? 0),
            'overdue' => $rows->sum(fn ($r) => $r['debt']?->overdue ?? 0),
            'rows' => $rows->sortBy(fn ($r) => [$r['debt']?->late() ? 0 : 1, $r['debt']?->due?->getTimestamp() ?? PHP_INT_MAX])->values(),
        ])->sortBy([['overdue', 'desc'], ['owed', 'desc']]);

        return ['owed' => $groups->sum('owed'), 'overdue' => $groups->sum('overdue'), 'groups' => $groups];
    }

    /**
     * Столбцы вкладок сделки — одно описание для шапки, строк и групп (`Support\Table`). Этап — дела и ожидание
     * (`x-deal.todo-row`): что сделать или кого ждём — заголовок группы, у строки — сколько ждёт и кнопка дела. «Завершённые» и
     * лупа — таблица с этапом, оплатой и суммой (`x-deal.table-row`).
     */
    public static function table(bool $staged = false, bool $actions = true, bool $asked = false, bool $debt = false, bool $docs = false, bool $letter = false): Table
    {
        $title = new Column('title', 'Марка, модель', grow: true);
        // Ширина у каждого столбца (29.10.2026): без неё `x-ui.table :rest` гадали числом в виде, и название то резалось, то
        // оставляло дыру.
        $vendor = new Column('vendor', '№ убытка', from: 'sm', role: ColRole::Code, rem: 10);
        $manager = new Column('manager', 'Менеджер', from: 'sm', role: ColRole::Who, rem: 9);

        return $staged
            // Кнопка дела — самой правой, за сроком «Ждёт».
            // «Доп. просьба» (18.11.2026) — что попросили у поставщика, своим столбцом: группа говорит, чего ждём, строка — о чём.
            ? Table::of(...array_filter([$title, $vendor, $asked ? new Column('asked', 'Попросили', from: 'sm', clip: true, cell: 'whitespace-nowrap', role: ColRole::State, rem: 16) : null,
                // «Поставщик ответил» (30.11.2026): что написал поставщик — его словами, группа говорит, что с этим делать.
                $letter ? new Column('letter', 'Письмо', from: 'sm', clip: true, cell: 'whitespace-nowrap', role: ColRole::State, rem: 22) : null,
                // «Менеджер должен нам» (24.11.2026): за что, сколько и срок оплаты — вместо «Ждёт» (`DealDebt`).
                $debt ? new Column('what', 'За что', from: 'sm', clip: true, role: ColRole::State, rem: 16) : null,
                // «Оригиналы» (26.11.2026, владелец выбрал из макетов): значок на документ — чего не хватает, видно без окна; на
                // телефоне — во второй строке у номера убытка (`x-deal.todo-row`).
                $docs ? new Column('docs', 'Документы', from: 'sm', role: ColRole::State, rem: 6) : null,
                $manager,
                $debt ? new Column('owed', 'Должен', num: true, class: 'nums', rem: 8) : null,
                $debt ? new Column('due', 'Срок', from: 'sm', role: ColRole::When, rem: 8) : new Column('wait', 'Ждёт', from: 'sm', role: ColRole::When, rem: 8),
                $actions ? new Column('action', role: ColRole::When, rem: 9) : null]))
            : new Table([$title, $vendor, new Column('number', '№', from: '2xl', class: 'nums', role: ColRole::Code, rem: 7), $manager,
                new Column('stage', 'Этап', from: 'sm', role: ColRole::State, rem: 12),
                new Column('term', 'Что сейчас', from: 'sm', sort: 'deadline', role: ColRole::When, rem: 9),
                new Column('pay', 'Оплата', from: 'sm', num: true, class: 'nums', rem: 7),
                new Column('amount', 'Сумма', num: true, sort: 'amount', class: 'nums', rem: 7)]);
    }

    /** 0 — поставщик ответил, 1 — прочий наш ход, 2 — ждём других. */
    private static function turnRank(): string
    {
        $sale = "select 1 from offer_positions where offer_positions.offer_id = deals.offer_id and offer_positions.track = 'sale'";

        return "(case when exists ({$sale} and offer_positions.payload ?? 'reply_at') then 0
            when exists ({$sale} and ".Position::NEEDS_US_SQL.') then 1 else 2 end)';
    }

    /**
     * Пилюля списка: «Ваш ход» — нужно наше действие (`Position::needsUs`; им же число у заголовка «Сделки», `Nav::staffCounts`),
     * «Ждём менеджера» / «Ждём поставщика» — их ход, сколько бы ни было просрочено.
     */
    private static function scope($q, string $preset)
    {
        return match ($preset) {
            // «Завершённые» — выданные (16.11.2026): продажа на аукционе, «Сделка закрыта»; и гаражные с закрытым расчётом — машина
            // остаётся «В гараже», а не «Выдан» (18.11.2026: 2610272959 числом в колесе была, а строкой — ни в одной вкладке; условие
            // колеса — `OfferController::scopeFor('finished')`). Сделка гаражной — любая не отменённая.
            'finished' => $q->where(fn ($w) => $w->where(fn ($d) => $d->done()->whereHas('offer', fn ($o) => $o->where('offers.state', OfferState::Delivered)))
                ->orWhere(fn ($g) => $g->whereNull('deals.cancelled_at')->whereHas('offer', fn ($o) => $o->where('offers.state', OfferState::Garage)
                    ->whereHas('garageCar', fn ($c) => $c->where('state', CarState::Settled))))),
            // «Ждём оплату ТС» (26.11.2026): шаг оплаты, долг за машину.
            'paying' => $q->active()->whereHas('offer', fn ($o) => $o->where('offers.state', OfferState::Sold)->whereIn('offers.id', DealTabs::paying('car'))),
            // «Нет оплаты подбора» (11.12.2026): подбор ссылкой не оплачен, менеджер в работе — `FeeState::owed`, на любом этапе.
            'paying_fee' => $q->whereIn('deals.id', FeeState::owed()->select('deals.id'))
                // Каркаде — в «Предложениях из закупок» (24.11.2026).
                ->whereHas('offer', fn ($o) => OfferController::carcadeApart($o, false)),
            // Без вознаграждения, а покупатель найден — список поверх раскладки (30.11.2026, `DealTabs::rewardIds`).
            'reward' => $q->active()->whereHas('offer', fn ($o) => $o->where('offers.state', OfferState::Sold)->whereIntegerInRaw('offers.id', DealTabs::rewardIds())),
            // Этап маршрута — раскладка `DealTabs`.
            default => $q->active()->whereHas('offer', fn ($o) => $o->where('offers.state', OfferState::Sold)->whereIn('offers.id', DealTabs::ids($preset))),
        };
    }

    /**
     * Сделка целиком — это редактор предложения (06.10.2026: одна страница, три дорожки — «Продажа», «Вывоз», «Сделка»
     * с деньгами, ДКП и заметкой). Старые ссылки и уведомления ведут сюда — отсюда туда.
     */
    public function show(Request $request, Deal $deal)
    {
        return redirect('/offers/'.$deal->offer->number.($deal->isGarage() ? '#garage' : ''));
    }

    /** Карточка чата сделки — фрейм перечитывает её по новому сообщению (`x-deal.chat-card`). */
    public function chat(Request $request, Deal $deal)
    {
        abort_unless($deal->buyer, 404);

        return Blade::render('<x-deal.chat-card :deal="$deal" :compact="$compact"/>', ['deal' => $deal, 'compact' => $request->boolean('compact')]);
    }

    /**
     * Деньги сделки — пока по ней нет счёта или есть только неоплаченный подбор по ДКП (`Deal::moneyEditable`).
     * Одним сохранением (20.12.2026, владелец по Howo 2612125427: «пока менял цену сделки, НДС и т. д., постоянно страница
     * обновлялась»): НДС договора — полем той же формы, всё под замком строки сделки одной транзакцией, счета встают один раз
     * (`UpdateDealMoney` → `SyncDealInvoices`). Окно несёт отпечаток денег с открытия (`Deal::moneySig`): поменяли без него —
     * ошибка, а не перезапись. Ответ окну «Продажи» — потоком (`moneyDone`), без перерисовки страницы.
     */
    public function money(Request $request, Deal $deal, UpdateDealMoney $update)
    {
        // Отменённая и параллельная — нет (22.11.2026, `Deal::moneyOpen`); закрытая — да, пока не платили (`UpdateDealMoney`).
        abort_unless($deal->moneyOpen(), 404);
        $toast = DB::transaction(function () use ($request, $deal, $update) {
            $locked = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            if ($request->filled('money_sig') && $request->input('money_sig') !== $locked->moneySig()) {
                throw ValidationException::withMessages(['stale' => 'Деньги сделки изменились, пока окно было открыто. Нужно проверить и сохранить ещё раз']);
            }
            // Финал новой цены (28.12.2026, `PriceTalk`): сумма — та, на которой сошлись, а не из формы; деньги и цена — одной записью.
            $talk = $request->filled('talk') ? app(TalkPrice::class)->settling($locked, $request) : null;
            $talk && $request->merge(['sum' => (string) $talk->price, 'loss' => 1, 'scheme' => null, 'cost' => null]);
            $vat = $this->moneyVat($request, $locked);
            $calls = 0;
            $count = function (...$args) use ($update, &$calls) {
                $calls++;
                $update(...$args);
            };
            $toast = $this->saveMoney($request, $locked, $count);
            // Сменили только НДС, а деньги ушли мимо `UpdateDealMoney` (гаражная продажа) — счета встают по новой ставке сами.
            $vat && $calls === 0 && app(\App\Offers\Actions\SyncDealInvoices::class)($locked->fresh(), $request->user());
            if ($talk) {
                app(TalkPrice::class)->settled($talk, $request->user());

                return 'Цена '.Money::rub($talk->price).' согласована';
            }

            return $toast;
        });

        return $this->moneyDone($request, $deal->fresh(), $toast);
    }

    /** НДС договора нашего юрлица — полем окна денег; ставка, равная той, что и так стоит (`DealContract::vatRate`), не закрепляется. */
    private function moneyVat(Request $request, Deal $deal): bool
    {
        if (! $request->has('vat_rate') || ! $request->user()->canEditDeals() || ! $deal->hasContract() || ! $deal->schemeOf()->paysCar()) {
            return false;
        }
        $rate = (int) $request->validate(['vat_rate' => ['required', 'integer', Rule::in(\App\Billing\Vat::RATES)]], [], ['vat_rate' => 'НДС'])['vat_rate'];
        $contract = \App\Offers\DealContract::for($deal);
        if ($rate === $contract->vatRate()) {
            return false;
        }
        $contract->forceFill(['vat_rate' => $rate])->save();
        $deal->offer->log(\App\Offers\OfferEventType::Note, $request->user(), ['text' => 'ДКП: '.($rate ? 'НДС '.$rate.' %' : 'без НДС')]);

        return true;
    }

    /**
     * Ответ окна денег и «Кому платит»: запрос Turbo из «Продажи» (`_sale` — как она нарисована: окно, страница, что скрыто)
     * получает поток — шторка закрывается, «Продажа» морфом на месте, тост, остальное (ход сделки) перечитывается само, когда
     * человек отпустит экран (`deal-fresh`, `live.js`). Иначе — как было, назад.
     *
     * @param  ?string  $close  id шторки, что закрыть (по умолчанию окно денег)
     */
    private function moneyDone(Request $request, Deal $deal, string $toast, ?string $close = null)
    {
        $view = json_decode((string) $request->input('_sale'), true);
        if (! is_array($view) || ! str_contains((string) $request->header('Accept'), \App\Live\Stream::TYPE)) {
            return back()->with('toast', $toast);
        }

        return \App\Live\Stream::view('admin.deals.money-stream', ['deal' => $deal, 'toast' => $toast, 'close' => $close ?? 'deal-money-'.$deal->id,
            'compact' => (bool) ($view['c'] ?? false), 'window' => (bool) ($view['w'] ?? false),
            'skip' => array_values(array_filter((array) ($view['s'] ?? []), 'is_string'))]);
    }

    /** Деньги окна — уже под замком сделки (`money`); вернёт слова тоста. */
    private function saveMoney(Request $request, Deal $deal, callable $update): string
    {
        // Поле наличных было в форме — до слияния ниже (оно кладёт ключ всегда): окно гаража его не рисует, и наличные стирались.
        $cashSent = $request->has('cash_part');
        // Услуги подбора из ползунка вознаграждения (16.11.2026): минус — вознаграждение больше разницы, это ошибка; ноль — подбора нет
        // (19.11.2026, владелец: «за услуги подбора берём 0 ₽ в этот раз»), пусто — не вписаны.
        $request->merge(['share' => blank($request->input('share')) ? null : Money::signed($request->input('share')),
            'cash_part' => blank($request->input('cash_part')) ? null : Money::rubles($request->input('cash_part')),
            'car_price' => blank($request->input('car_price')) ? null : Money::rubles($request->input('car_price')),
            'cost' => blank($request->input('cost')) ? null : Money::rubles($request->input('cost'))]);
        // Вознаграждение и сумма сделки — полями с разрядами (окно `x-deal.money-sheet`); только присланные: нет поля — прежнее.
        foreach (['commission', 'sum'] as $key) {
            if ($request->has($key)) {
                $request->merge([$key => blank($request->input($key)) ? null : Money::rubles($request->input($key))]);
            }
        }
        $data = $request->validate(['commission' => ['nullable', 'integer', 'min:0'], 'sum' => ['nullable', 'integer', 'min:1'], 'cash_part' => ['nullable', 'integer', 'min:0'],
            'reward_in_sum' => ['nullable', 'boolean'],
            'car_price' => ['nullable', 'integer', 'min:0'], 'cost' => ['nullable', 'integer', 'min:1'],
            'scheme' => ['nullable', Rule::enum(DealScheme::class)],
            'share' => ['nullable', 'integer', 'min:0']], ['share.min' => Giving::SHARE_LEFT]);
        // Поле вознаграждения пустое — вознаграждения нет; поля нет вовсе (гаражная доля) — прежнее.
        $commission = $request->has('commission') ? (isset($data['commission']) ? (int) $data['commission'] : null) : $deal->commission;
        // Пустое поле из формы, нарисованной без вознаграждения, а оно с тех пор появилось (продажа гаража посчитала долю, вписал
        // другой) — остаётся (22.11.2026, 2611123939: вторая отправка той же формы стёрла 27 429 ₽ в ноль). Было и стёрли — стёрто.
        if ($commission === null && $request->has('commission_was') && blank($request->input('commission_was')) && $deal->commission !== null) {
            $commission = $deal->commission;
        }
        // Тумблер «в сумме» (04.12.2026, владелец по 235: «815 это ТС + подбор, 85 это вознаграждение»): сверху — вознаграждение к
        // сумме сделки; нет тумблера в форме — прежний (`Deal::rewardOnTop`). Пустое — не назначено и «сверху» (07.12.2026, владелец по
        // 819056: молчаливый 0 «не указано» пропускал счёт без решения о вознаграждении); 0 — только вписанный.
        $onTop = $request->has('reward_in_sum') ? ! $request->boolean('reward_in_sum') : null;
        // Гараж с нашим счётом: сумму сделки вписывают (вариант Г, «указывают 400 — это за подбор и за ТС»); счёт и договор — она
        // минус вознаграждение в сумме и наличные, не ниже закупочной.
        if ($request->has('sum') && $deal->namesBuyer() && $deal->schemeOf()->paysCar() && ! $deal->forGarageBuyer()) {
            if (! isset($data['sum'])) {
                throw ValidationException::withMessages(['sum' => 'Нужна сумма сделки']);
            }
            $bill = $data['sum'] - (($onTop ?? $deal->rewardOnTop()) ? 0 : (int) $commission) - (int) $deal->contract?->cash_part;
            if ($deal->cost !== null && $bill < $deal->cost) {
                // Ждёт переоценка — сказать, что держит (07.12.2026, 653253/2026: переоценка до 433 200 сорок дней ждала решения, а
                // Алина видела только «меньше закупочной 594 762» и не понимала, что делать).
                $reprice = $deal->offer?->pendingReprice;
                throw ValidationException::withMessages(['sum' => 'Счёт '.Money::rub($bill).' меньше закупочной '.Money::rub((int) $deal->cost)
                    .($reprice ? '. Сначала разобрать переоценку: '.Money::rub((int) $reprice->to_price) : '')]);
            }
            $request->merge(['loss' => 1]);
        }
        $scheme = DealScheme::tryFrom($data['scheme'] ?? '');
        // Схема не из этого вендора (`DealScheme::casesFor`), как в «Принять», — по умолчанию предложения.
        if ($scheme && ! in_array($scheme, DealScheme::casesFor($deal->offer->vendor, $deal->offer), true)) {
            $scheme = DealScheme::forOffer($deal->offer);
        }
        // Цена продажи (18.11.2026, владелец: «пусть цену продажи и сумму вознаграждения тоже могут менять», и модератор): не выше
        // закупочной — переспрос формы (`loss`). Гаражная Совкомбанка без цены — как «Продаю» менеджера (`MarkGarageSold`: машина
        // «Продана», вознаграждение — вписанное или по доле), иначе — цена сделки.
        $sum = $data['sum'] ?? null;
        // Закупочная в сделке ПРАЙМ / Р.О.С. — полем той же шторки (25.11.2026, владелец: «без отдельного окна»; с 24.11.2026 —
        // своей шторкой): договор и счёт за ТС встают заново, закупочная предложения не трогается.
        $cost = isset($data['cost']) && $deal->isPrime() && ! $deal->isGarage() && ! $deal->isAuction() && $deal->cost !== null ? (int) $data['cost'] : null;
        $floor = $cost ?? $deal->cost;
        if ($sum !== null && ($sum !== $deal->salePrice() || $cost !== null) && $floor !== null && $sum <= $floor && ! $request->boolean('loss')) {
            $reprice = $cost === null ? $deal->offer?->pendingReprice : null;
            throw ValidationException::withMessages(['sum' => 'Сумма сделки не выше закупочной '.Money::rub($floor)
                .($reprice ? '. Сначала разобрать переоценку: '.Money::rub((int) $reprice->to_price) : '')]);
        }
        // Покупатель потом (`buyerLater`) — цена сделки, как у обычной: машина «Продана» не встаёт, вознаграждение — руками. Покупатель
        // с гаражом (`forGarageBuyer`) — тоже: «Продана» у него только отметка без цены (`MarkGarageSold`), цена — его счёт.
        if ($sum !== null && $deal->namesBuyer() && ! $deal->buyerLater() && ! $deal->forGarageBuyer() && $deal->amount === null && ($car = $deal->garageCar) && ! $car->isSold()) {
            try {
                app(MarkGarageSold::class)($car, ['sold_price' => $sum, 'sold_at' => now(), 'price_ok' => true]
                    + ($request->has('commission') && $commission !== null ? ['commission' => $commission] : [])
                    + ($onTop !== null ? ['reward_on_top' => $onTop] : []), $request->user());
            } catch (ValidationException $e) {
                // Вознаграждение больше суммы — под своим полем.
                $e->validator->errors()->has('commission') && throw $e;
                throw ValidationException::withMessages(['sum' => $e->validator->errors()->first('sold_price') ?: $e->getMessage()]);
            }
            if ($request->filled('cash_part')) {
                $fresh = $deal->fresh(['offer', 'contract']);
                $update($fresh, $request->user(), $fresh->commission, cash: $data['cash_part'] ?? null, setCash: true);
            }

            return 'Сумма сделки '.Money::rub($sum);
        }
        // Подбор оплачен, счёт за ТС нет (шторка `x-deal.money-lock`, `Deal::paidLinkOnly`): вписан только счёт — вознаграждение то,
        // что остаётся от суммы сделки за ним и оплаченным подбором; сумма, схема и наличные прежние.
        if ($request->boolean('keep_paid') && isset($data['car_price']) && ($link = $deal->paidLinkOnly()) !== null) {
            $update($deal, $request->user(), (int) $deal->salePrice() - (int) $deal->contract->cash_part - (int) $data['car_price'] - $link,
                carPrice: (int) $data['car_price'], setCarPrice: true);

            return 'Счёт за ТС '.Money::rub((int) $data['car_price']);
        }
        // Сколько на счёт за ТС ПРАЙМ / Р.О.С. (25.11.2026, шкала «в счёт | ссылкой» шторки) — вместе с ценой, счета ставит `UpdateDealMoney`.
        $update($deal, $request->user(), $commission, $scheme, isset($data['share']) ? (int) $data['share'] : null, sum: $sum, onTop: $onTop,
            cash: $data['cash_part'] ?? null, setCash: $cashSent,
            carPrice: $data['car_price'] ?? null, setCarPrice: $request->filled('car_price') && $deal->canSplitSelection(),
            cost: $cost, setCost: $cost !== null && $cost !== $deal->cost);

        return 'Сохранено';
    }

    /**
     * Взаимозачёт со страховой (23.11.2026, владелец: «не понимаю, как настраивать — строка некликабельная»): ДКП собственнику,
     * сумма собственнику (`owner_price`) — взаимозачёт = закупочная − она (`Deal::offset`); «Без взаимозачёта» — собственнику
     * закупочная. Шторка `x-deal.offset-sheet`; деньги и счета — `UpdateDealMoney`, пока по счетам не платили.
     */
    public function ownerPrice(Request $request, Deal $deal, UpdateDealMoney $update)
    {
        // И «страховой напрямую» (24.11.2026, владелец: «редактировать можно всё»): сумма поставщику — та же `owner_price`.
        abort_unless($deal->moneyOpen() && $deal->paysSelection() && ! $deal->isGarage(), 404);
        $dkp = $deal->schemeOf() === DealScheme::OwnerDkp;
        $request->merge(['owner_price' => blank($request->input('owner_price')) ? null : Money::rubles($request->input('owner_price'))]);
        $owner = $request->boolean('none') ? null : $request->validate(['owner_price' => ['required', 'integer', 'min:1']],
            ['owner_price.required' => $dkp ? 'Сколько получает собственник' : 'Сколько получает поставщик'])['owner_price'];
        $update($deal, $request->user(), $deal->commission, owner: $owner, setOwner: true,
            note: $owner === null || (int) $owner === (int) $deal->cost ? 'Взаимозачёта со страховой нет'
                : ($dkp ? 'Собственнику по ДКП ' : 'Поставщику ').Money::rub($owner).', взаимозачёт со страховой '.Money::rub((int) $deal->cost - $owner));

        return back()->with('toast', 'Сохранено');
    }

    /** «Схема» строкой в окошке и в сделке (03.11.2026): сменить — деньги, счета и шаг реквизитов встают по новой. */
    public function scheme(Request $request, Deal $deal, ChangeDealScheme $change)
    {
        // И у закрытой (22.11.2026, `Deal::moneyOpen`): деньги правятся, пока по счетам не платили (`ChangeDealScheme` проверит сам).
        abort_unless($deal->moneyOpen() && ($deal->isActive() || $deal->moneyEditable()), 404);
        $scheme = DealScheme::from($request->validate(['scheme' => ['required', Rule::enum(DealScheme::class)]])['scheme']);
        // Выбрал человек — схема железная: письма и документы поставщика её больше сами не двигают (`ChooseRequisites`, 12.12.2026).
        $change($deal, $scheme, $request->user(), $request->boolean('scheme_ok'), fixed: true);

        // Из окна денег (20.12.2026): закрывается только «Кому платит», окно денег остаётся открытым уже по новой схеме.
        return $this->moneyDone($request, $deal->fresh(), 'Схема: '.$scheme->label(), 'scheme-'.$deal->id);
    }

    /**
     * Ответ на «без НДС» поставщика поперёк выбора и «Вернуть» после того, как письмо или документ перебили выбор сами (21.12.2026,
     * `SupplierVat::decide`): ставка — выбором человека с этого часа, счёт за ТС — за ней.
     */
    public function supplierVat(Request $request, Deal $deal)
    {
        abort_unless($deal->isActive(), 404);
        $data = $request->validate(['rate' => ['required', 'integer', Rule::in(\App\Billing\Vat::RATES)], 'why' => ['required', Rule::in(['ask', 'restore', 'confirm'])]]);
        $offer = $deal->offer;
        $rate = (int) $data['rate'];
        $word = $rate ? 'НДС '.\App\Billing\Vat::label($rate) : 'без НДС';
        \App\Offers\SupplierVat::decide($offer, $rate, $request->user(), match ($data['why']) {
            'ask' => 'Ответ на «без НДС» поставщика',
            'restore' => 'Вернули ставку, которую сменило письмо или документ поставщика',
            'confirm' => 'Ставка поставщика верна',
        });

        return back()->with('toast', \Illuminate\Support\Str::ucfirst($word));
    }

    /**
     * «Чьи реквизиты отправить» перед письмом поставщику (12.12.2026, `ChooseRequisites`): выбор ставит схему железно, дальше — окно
     * письма шаблоном реквизитов (`letters`, как «Отправить реквизиты» из данных покупателя).
     */
    public function requisites(Request $request, Deal $deal, \App\Offers\Actions\ChooseRequisites $choose)
    {
        $data = $request->validate(['who' => ['required', Rule::in(['ros', 'prime', 'buyer'])], 'letters' => ['nullable', 'string', 'max:500']]);
        $deal = $choose($deal, $data['who'], $request->user());
        // Реквизиты покупателя не проверены — сначала проверка на странице машины (`x-deal.buyer-check then=letter` шага открыта сразу),
        // её «Всё верно, отправить реквизиты» и откроет письмо.
        if ($data['who'] === 'buyer' && $deal->contract?->needsBuyerCheck()) {
            return redirect('/offers/'.$deal->offer->number)->withInput(['_sheet' => 'buyer-check-'.$deal->id.'-letter']);
        }
        // Окно письма — тем адресом, что открыла бы кнопка (ответом в ветку, шаблон шага); чужое — шаблоном реквизитов.
        $url = str_starts_with((string) ($data['letters'] ?? ''), '/work/mail/new?') ? $data['letters'] : $deal->requisitesLetterUrl();
        if (! $url) {
            return back()->with('toast', 'Схема: '.$deal->schemeOf()->label());
        }
        // Очередью человека, а не меткой сессии (16.12.2026): метку съедали соседние запросы, окно — и страницы, и машины поверх
        // списка — берёт письмо из `LetterPrompt` первым, даже на странице с `?window=` (`x-mail.window`).
        \App\Mail\LetterPrompt::push($request->user(), $url);

        return back();
    }

    /** Кто заберёт с нашей парковки — админ за менеджера (`SetReceiver`). */
    public function receiver(Request $request, Deal $deal, SetReceiver $set)
    {
        $deal = $set($deal, $request->user(), $request->validate(['who' => ['required', 'string', 'max:20'], 'name' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:32'], 'at' => ['nullable', 'date']]));

        return back()->with('toast', 'Заберёт '.$deal->receiver()?->labelFor(null));
    }

    /** «Поставщик отказал…» (28.10.2026): сделка закрыта по причине, предложение в архиве (`DeclineBySupplier`). */
    public function declined(Request $request, Deal $deal, DeclineBySupplier $decline)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500'], 'pickup' => ['nullable', Rule::in(['keep', 'drop'])]], [], ['note' => 'Почему']);
        $decline($deal, $data['note'], $request->user(), dropPickup: ($data['pickup'] ?? 'keep') === 'drop');

        return back()->with('toast', 'Сделка закрыта: отказ поставщика');
    }

    /** «Восстановить» после отказа поставщика (30.11.2026): сделка снова у того же менеджера (`RestoreDeclined`). */
    public function restoreDeclined(Request $request, Offer $offer, RestoreDeclined $restore)
    {
        $deal = $restore($offer, $request->user());

        return back()->with('toast', 'Сделка снова идёт'.($deal->buyer ? ': '.$deal->buyer->shortName() : ''));
    }

    /** «Уже продана…» (14.11.2026): шаги до закрытия или до неподписанного договора — одним нажатием (`MarkSoldDeal`). */
    public function sold(Request $request, Deal $deal, MarkSoldDeal $mark)
    {
        // Про деньги — только явным ответом (14.11.2026, 666916: «Да» по умолчанию подтверждали не глядя).
        // Подбор — только у принимающего оплату подбора (08.12.2026, `FeeTakers`), как в шторке.
        $asksMoney = MarkSoldDeal::unpaid($deal)->contains(fn ($i) => \App\Billing\FeeTakers::may($request->user(), $i)) || ! $deal->agreed();
        $data = $request->validate(['signed' => ['required', Rule::in(['yes', 'no'])],
            'manager_paid' => [$asksMoney ? 'required' : 'nullable', Rule::in(['yes', 'no'])],
            'supplier_paid' => [MarkSoldDeal::asksSupplier($deal) ? 'required' : 'nullable', Rule::in(['yes', 'no'])],
            'sold_on' => ['required', 'date', 'before_or_equal:today']],
            ['manager_paid.required' => 'Нужен ответ: менеджер заплатил?', 'supplier_paid.required' => 'Нужен ответ: мы заплатили поставщику?'], ['sold_on' => 'когда продали']);
        $deal = $mark($deal, $request->user(), $data['signed'] === 'yes', isset($data['manager_paid']) ? $data['manager_paid'] === 'yes' : null,
            isset($data['supplier_paid']) ? $data['supplier_paid'] === 'yes' : null, Carbon::parse($data['sold_on'], 'Europe/Moscow'));

        return back()->with('toast', $deal->isActive() ? 'Встала на «'.$deal->offer->stage()?->name.'»' : 'Сделка закрыта');
    }

    /** «Продано» / «Оплачено» нажатием во «Все» (14.11.2026, `SetDealDate`): пустое — очистить. */
    public function dates(Request $request, Deal $deal, SetDealDate $set)
    {
        abort_unless($request->user()->canEditDeals(), 403);
        $data = $request->validate(['what' => ['required', Rule::in([DealDates::SOLD, DealDates::PAID])],
            'at' => ['nullable', 'date', 'before_or_equal:today']]);
        // «Очистить» в шторке — та же форма с `clear`: дата в поле остаётся, но снимается.
        if ($request->boolean('clear')) {
            $data['at'] = null;
        }
        $deal = $set($deal, $data['what'], filled($data['at'] ?? null) ? Carbon::parse($data['at'], 'Europe/Moscow') : null, $request->user());

        return back()->with('toast', ($data['what'] === 'sold' ? 'Продано' : 'Оплачено').': '.(filled($data['at'] ?? null) ? Carbon::parse($data['at'])->format('d.m.Y') : 'снято')
            .($deal->isActive() && $data['what'] === 'paid' && blank($data['at'] ?? null) ? ', сделка снова в работе' : ''));
    }

    /** «Вернуть сделку в работу…» (14.11.2026, `ReopenDeal`). */
    public function reopen(Request $request, Deal $deal, ReopenDeal $reopen)
    {
        $data = $request->validate(['stage_id' => ['required', 'integer'], 'undo_sold' => ['nullable', 'boolean']]);
        $stage = Stage::findOrFail($data['stage_id']);
        $live = $deal->isActive();
        $reopen($deal, $stage, $request->user(), $request->boolean('undo_sold', true));

        return back()->with('toast', ($live ? '«Уже продана» отменена' : 'Сделка снова в работе').': «'.$stage->name.'»');
    }

    /** «Договор уже подписан» (14.11.2026): покупателя и его данных не просим, шаги договора — пройдены (`MarkContractSigned`). */
    public function contractSigned(Request $request, Deal $deal, MarkContractSigned $mark)
    {
        abort_unless($request->user()->canEditDeals(), 403);
        $deal = $mark($deal, $request->user());
        $stage = $deal->offer->stage();
        if (! $deal->isActive()) {
            return back()->with('toast', 'Договор подписан, сделка закрыта');
        }

        return back()->with('toast', $stage?->aboutContract() || $stage?->asks === Asks::Buyer
            ? 'Договор подписан. Закрыть сделку можно через «Уже продана…»' : 'Договор подписан, сделка на «'.$stage?->name.'»');
    }

    /**
     * Ответ поставщика списком (09.10.2026): каждой сделке — её исход «Поставщик согласовал…» (своей ветки) или
     * «Поставщик отказал». Без ответа — ждёт дальше; уже ушедшую с этапа пропускаем.
     */
    public function supplierAnswer(Request $request, TakeExit $take)
    {
        $answers = collect($request->validate(['answers' => ['array'], 'answers.*' => ['nullable', Rule::in(['agreed', 'declined'])]])['answers'] ?? [])->filter();
        $done = ['agreed' => 0, 'declined' => 0];
        $deals = Deal::whereKey($answers->keys())->active()->with('offer.positions.stage.exits.to')->get();
        foreach ($deals as $deal) {
            $prefix = $answers[$deal->id] === 'agreed' ? 'поставщик согласовал' : 'поставщик отказал';
            $exit = $deal->offer->position(Track::Sale)?->stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $e) => str_starts_with(mb_strtolower($e->label), $prefix));
            if ($exit) {
                $take($deal->offer, $exit, Actor::Staff, $request->user());
                $done[$answers[$deal->id]]++;
            }
        }
        $toast = collect(['отдаёт '.$done['agreed'] => $done['agreed'], 'отказал '.$done['declined'] => $done['declined']])->filter()->keys()->implode(', ');

        // Строки остальных сделок списка — у автора тоже (своё событие `rows` он пропускает): поток `rows` ответа карточки.
        return back(fallback: '/offers?preset=agree')->with('toast', $toast ? 'Отмечено: '.$toast : 'Ничего не отмечено')
            ->with('live-rows', $deals->map(fn (Deal $d) => $d->offer->number)->all());
    }

    public function note(Request $request, Deal $deal)
    {
        $deal->update($request->validate(['notes' => ['nullable', 'string', 'max:5000']]));

        return back()->with('toast', 'Заметка сохранена');
    }

    /**
     * Подписанный договор, сделанный вне системы (15.11.2026, `AttachSignedContract`): приложить на любом шаге, без
     * покупателя; файлов можно несколько (страницы фотографиями).
     */
    public function signed(Request $request, Deal $deal, AttachSignedContract $attach)
    {
        $request->validate(['files' => ['required', 'array', 'max:20'], 'files.*' => ['file', 'max:30720']],
            ['files.required' => 'Файл договора не выбран', 'files.*.max' => 'Файл больше 30 МБ']);
        foreach ($request->file('files') as $file) {
            $attach($deal, $file, $request->user());
        }

        return back()->with('toast', 'Подписанный договор приложен');
    }

    /** «Приложить» договор одним документом (24.11.2026, `x-ui.photo-pdf`): фото и файлы — один под названием человека. */
    public function signedDoc(Request $request, Deal $deal, AttachSignedContract $attach, PhotosPdf $photos)
    {
        abort_unless(AttachSignedContract::allows($deal), 404);
        $doc = $photos->fromRequest($request, $deal->offer->title());
        $attach($deal, $doc['file'], $request->user(), named: true);
        session()->flash('toast', 'Договор приложен');

        return response()->json(['reload' => true, 'name' => $doc['name'], 'pages' => $doc['pages']]);
    }

    /** Подписанный договор одним PDF — файлы сделки и ответы шага договора (`SignedContractPdf`, 17.11.2026). */
    public function signedPdf(Deal $deal)
    {
        $pdf = SignedContractPdf::render($deal) ?? abort(404);

        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename*=UTF-8\'\''.rawurlencode(SignedContractPdf::fileName($deal))]);
    }

    /** «Не тот файл…» (01.12.2026): файл менеджера удалить, сделку вернуть ждать его, менеджеру в чат причину. */
    public function rejectFile(Request $request, Deal $deal, Media $media, RejectManagerFile $reject)
    {
        abort_unless($request->user()->canEditDeals(), 403);
        $reason = trim((string) $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'Что не так с файлом'])['reason']);
        $reject($deal, $media, rtrim($reason, '.'), $request->user());

        return back()->with('toast', 'Файл удалён, менеджера попросили заново');
    }

    public function removeSigned(Request $request, Deal $deal, Media $media)
    {
        abort_unless(AttachSignedContract::allows($deal), 404);
        AttachSignedContract::remove($deal, $media, $request->user());

        return back()->with('toast', 'Файл договора убран');
    }
}
