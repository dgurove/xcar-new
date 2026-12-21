<?php

namespace App\Http\Park;

use App\Billing\Accrual;
use App\Billing\Cadence;
use App\Cars\Brand;
use App\Cars\Car;
use App\Cars\CarModel;
use App\Cars\Vin\Vin;
use App\Http\Admin\OfferPhotoController;
use App\Live\Rows;
use App\Live\Stream;
use App\Mail\Actions\LinkThread;
use App\Mail\Actions\MarkThreadRead;
use App\Mail\Candidate;
use App\Mail\Direction;
use App\Mail\Extraction\DocumentText;
use App\Mail\Extraction\Patterns;
use App\Mail\Message;
use App\Mail\Scan\AutoScan;
use App\Mail\Scan\Paper;
use App\Mail\Scan\Reader;
use App\Mail\Scan\VehicleSubject;
use App\Mail\Thread;
use App\Mail\Threads;
use App\Mail\Twins;
use App\Media\Actions\RotatePhoto;
use App\Media\DocName;
use App\Media\Hidden;
use App\Media\PhotoBlocks;
use App\Media\PhotoIngest;
use App\Offers\Actions\UpdateOffer;
use App\Offers\Pricing;
use App\Park\Actions\CancelVehicle;
use App\Park\Actions\MarkDoc;
use App\Park\Actions\MarkSold;
use App\Park\Actions\Move;
use App\Park\Actions\PlanPickup;
use App\Park\Actions\PutOnSale;
use App\Park\Actions\RegisterCandidate;
use App\Park\Actions\RestoreVehicle;
use App\Park\Actions\SetCity;
use App\Park\Actions\SetDates;
use App\Park\Actions\SetYard;
use App\Park\Actions\SwapSpots;
use App\Park\Actions\TakeOffSale;
use App\Park\Actions\Transfer;
use App\Park\Actions\UndoIntake;
use App\Park\Actions\UndoRelease;
use App\Park\Actions\UnwindVehicle;
use App\Park\Actions\UpdateVehicle;
use App\Park\CaseView;
use App\Park\City;
use App\Park\Doc;
use App\Park\DocKind;
use App\Park\DocState;
use App\Park\EventType;
use App\Park\OutMoney;
use App\Park\PhotoStage;
use App\Park\Request as ParkRequest;
use App\Park\RequestType;
use App\Park\Stay;
use App\Park\Tasks;
use App\Park\Vehicle;
use App\Park\VehicleExport;
use App\Park\VehicleFields;
use App\Park\VehicleRate;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Support\Detail;
use App\Support\Facets\Common;
use App\Support\Facets\Facet;
use App\Support\Facets\Facets;
use App\Support\Facets\Option;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Sort;
use App\Support\Table\ColRole;
use App\Support\Table\Column;
use App\Support\Table\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class VehicleController
{
    /** «Дней на парковке» по убыванию — дольше всех стоят (принятые раньше) сверху; у выбывших — по дате выбытия. */
    // Поля по столбцам таблицы — заголовок сортирует нажатием (12.10.2026, владелец: «как в CRM»). «Ставка», «Начислено» и
    // «Задачи» — в памяти: таблица целиком на одной странице.
    public const SORTS = ['accepted' => ['Дата приёма', 'asc'], 'days' => ['Дней на парковке', 'desc'], 'name' => ['Марка, модель', 'asc'],
        'vendor' => ['Вендор', 'asc'], 'tasks' => ['Задачи', 'desc'], 'rate' => ['Ставка', 'desc'], 'amount' => ['Начислено', 'desc'],
        'yard' => ['Парковка', 'asc'], 'out' => ['Дата выдачи', 'desc'], 'fresh' => ['Дата заведения', 'desc']];

    /**
     * Пилюли «Наличия»: на парковке и выданы (09.10.2026 — у Питера таблица приёмов и выбытий, сверку с вендором ведут по
     * месяцу выдачи; владелец: «нет способа посмотреть тачки, которые были выданы»). Выданные — архив дел: группами по
     * месяцу выдачи, свежие сверху, свои столбцы (`x-park.table-row out`), чипы «Месяц» и «Деньги» (`OutMoney`).
     */
    // «Все» (29.10.2026) — стоящие и выданные одной книгой, как Excel управляющего: у выданной дата выдачи, строка тусклая.
    public const PRESETS = ['stored' => 'На парковке', 'out' => 'Выданы', 'all' => 'Все'];

    /**
     * «Наличие» — что стоит на парковках сейчас: только stored, пилюли по парковкам.
     * Поиск ищет по всем состояниям (выданную тоже найдёт), `?state=` — явный фильтр для ссылок дайджеста.
     */
    public function index(Request $request)
    {
        $detail = Detail::of($request, fn (string $key) => ($vehicle = Vehicle::find($key)) ? $this->detail($request, $vehicle) : null);
        if ($detail->framed()) {
            return $detail->response();
        }
        // «Наличие» — таблицей по умолчанию (решение владельца 22.09.2026); вид на парковке не помнится (`ListPrefs`).
        $facets = $this->facets($request);
        // Сортировка не помнится (12.10.2026, владелец: по умолчанию — по дате принятия, а у него открывалось запомненное
        // «Начислено»); «По парковкам» (`flat`) и чипы — помнятся.
        // Промежутки дат и дней не помнятся (как «Заведено» в CRM): открыл «Наличие» завтра — без вчерашних «принята с … по …».
        ListPrefs::sync($request, 'park-vehicles', keep: [...array_diff($facets->keys(), ['accepted', 'released', 'days']), 'flat'], sort: false);
        if (! $request->query->has(ListView::PARAM)) {
            $request->query->set(ListView::PARAM, ListView::TABLE);
        }
        $data = $this->listing($request, $facets);
        $yards = $facets->selected('yard');
        [$out, $q, $state] = [$data['out'], $data['q'], $data['state']];
        // Живой поиск просит только список: тот же кусок, что рисует страницу.
        if ($request->header('X-List')) {
            return response()->view('park.vehicles.list', $data);
        }
        $yard = count($yards) === 1 && ctype_digit($yards[0]) ? Yard::find((int) $yards[0]) : null;

        return view('park.vehicles.index', $data + [
            'presets' => self::PRESETS, 'preset' => $out ? 'out' : (self::preset($request) === 'all' && $q === '' ? 'all' : 'stored'),
            'counts' => ['stored' => $stored = Vehicle::where('state', VehicleState::Stored)->count(), 'out' => $released = Vehicle::where('state', VehicleState::Released)->count(), 'all' => $stored + $released],
            'state' => $state,
            'yard' => $yard,
            'facets' => $facets,
            'detail' => $detail,
        ]);
    }

    /**
     * Выборка и всё, что нужно куску `park.vehicles.list`: строки, сортировка, деньги, задачи, вид. Одна на «Наличие» и на
     * страницу документа «Счетов и актов» (06.11.2026, владелец: «бери таблицу „Выданы“ и используй ровно такую же на
     * странице счёта»): `$scope` сужает выборку до ТС документа (до чипов — их числа в пределах документа), `$doc` —
     * его суммы по ТС (`amounts`); у документа без групп, столбцы выданных и «Сумма».
     *
     * @param  array{amounts: array<int, float>, rates: array<int, float>}|null  $doc
     */
    public function listing(Request $request, Facets $facets, ?\Closure $scope = null, ?array $doc = null): array
    {
        $yards = $facets->selected('yard');
        [$vehicles, $state, $q, $sort] = $this->listQuery($request, $facets, $scope);
        // Документ «Счетов и актов» — столбцы выданных (принята, выдана), а не стоящих: в нём и стоящие, и выданные.
        $out = $doc !== null || $state === VehicleState::Released;
        $yards = $facets->selected('yard');

        // Кадры нужны плиткам и строкам; таблице — нет (миниатюр в ней нет, карточка грузит своё).
        $vehicles->when(! ListView::isTable(ListView::fromRequest($request)), fn ($v) => $v->with('media'));
        // Без выбранной парковки (или с несколькими) и без поиска строки собраны под заголовками парковок, выбывшие — под
        // месяцами выбытия. Плитками пачка — лента вбок, весь список одной страницей, как у таблицы (11.10.2026).
        $flat = $request->query('flat') === '1';
        $grouped = $doc === null && ! $flat && count($yards) !== 1 && $q === '' && ! $state?->isFinal() && count(City::yardIdsOf($request->user())) !== 1;
        $byMonth = $doc === null && $out && $q === '' && $sort->key === 'out';
        // «Лентами» (группы — ленты вбок) — весь список одной страницей; «Плитками» — одна сетка со страницами (15.10.2026).
        // Таблица — порциями по сотне (`Portion`, 31.10.2026); целиком — где порция соврёт: сортировка в памяти («Начислено»,
        // «₽/сут», «Задачи» — по посчитанному) и группы по парковкам (собираются в памяти по имени парковки). Месяцы выбытия
        // идут по порядку запроса — порциями, числа месяцев — по всему списку, до порции (paginate сужает сам запрос).
        Rows::only($vehicles, 'park_vehicles.id');
        $whole = ListView::fromRequest($request, $grouped || $byMonth) === ListView::SHELF || $grouped || in_array($sort->key, ['amount', 'rate', 'tasks'], true);
        $monthCounts = [];
        if ($byMonth && ! $whole) {
            // Без порядка и столбцов списка (`select([])` снимает и привязки подзапросов).
            $monthCounts = (clone $vehicles)->toBase()->reorder()->select([])->selectRaw("coalesce(to_char(released_at, 'YYYY-MM'), '') as m, count(*) as n")->groupBy('m')->pluck('n', 'm')->map(fn ($n) => (int) $n)->all();
        }
        $page = ListView::paginate($request, $vehicles, whole: $whole);
        // Ставка на сегодня и сколько набежало за всё время стоянки — столбцы «₽/сут» и «Начислено».
        // Приёмщику (`User::parkMoney`, 27.10.2026) денег нет: не считаются вовсе — ни столбцов, ни сумм, ни сортировки по ним.
        $money = $request->user()->parkMoney();
        // У документа «Сумма» — его деньги по ТС (`$doc['amounts']`), а не всё набежавшее за стоянку.
        $totals = ! $money ? [] : ($doc !== null ? collect($doc['amounts'])->map(fn ($a, $id) => ['amount' => $a, 'rate' => $doc['rates'][$id] ?? 0])->all() : Accrual::cachedTotals($page->getCollection()));
        // «Больше набежало» — по посчитанному: в базе этой суммы нет. Таблица целиком на одной странице,
        // так что сортировка в памяти честная; у карточек — в пределах страницы.
        // Висящие задачи (`Park\Tasks`) — одним запросом на страницу: слово в «Статусе» и сортировка «Задачи».
        $tasks = Tasks::of($page->getCollection()->pluck('id')->all());
        $page->getCollection()->each(fn (Vehicle $v) => $v->setAttribute('task_keys', $tasks[$v->id] ?? []));
        $order = array_flip(array_keys(Tasks::LABELS));
        $inMemory = match ($sort->key) {
            'amount' => fn (Vehicle $v) => $totals[$v->id]['amount'] ?? 0,
            'rate' => fn (Vehicle $v) => $totals[$v->id]['rate'] ?? 0,
            // Сначала с делом, важнее — выше (порядок `Tasks::LABELS`), потом по числу задач.
            'tasks' => fn (Vehicle $v) => ($tasks[$v->id] ?? []) ? 100 - $order[$tasks[$v->id][0]] * 10 + count($tasks[$v->id]) : 0,
            default => null,
        };
        if ($inMemory) {
            $page->setCollection($page->getCollection()->sortBy($inMemory, SORT_REGULAR, $sort->desc)->values());
        }
        $data = [
            'vehicles' => $page,
            'sort' => $sort,
            // Долга в строках «Наличия» нет (02.12.2026, владелец: «сумма уже есть, для оплат есть раздел „Оплаты“»).
            'debts' => [],
            'money' => $money,
            'totals' => $totals,
            'grouped' => $grouped,
            'flat' => $flat,
            'byMonth' => $byMonth,
            'monthCounts' => $monthCounts,
            'out' => $out,
            'q' => $q,
            'view' => ListView::pick($request, $page->total(), shelves: $grouped || $byMonth),
            'state' => $state,
            'docList' => $doc !== null,
        ];

        return $data;
    }

    /**
     * ТС, по которым ставку взять негде: нет типа, нет заявленной стоимости при тарифе по стоимости или у
     * вендора нет прайса. Пилюля «Без ставки» и её фильтр — чтобы дырки правили списком, а не по одной.
     * Считается в границах выбранной парковки, как и остальные числа в ряду пилюль.
     *
     * @return list<int>
     */
    private function noRate(Request $request, array $yards): array
    {
        $ids = Common::ints($yards);

        return Vehicle::where('state', VehicleState::Stored)
            ->when($yards, fn ($q) => $q->where(fn ($w) => $w->whereIn('yard_id', $ids)->when(in_array('none', $yards, true), fn ($n) => $n->orWhereNull('yard_id'))))
            ->with('vendor')->get(['id', 'car_id', 'vendor_id', 'yard_id', 'storage_rate'])
            ->reject(fn (Vehicle $v) => Accrual::hasRate($v))->pluck('id')->all();
    }

    /**
     * Карточка строки таблицы: фото, состояние, стоянка, клиент, сроки; действия — принять, переставить, выдать, заметка;
     * «✨» в полосе и расхождения с документами строками «Взять».
     */
    public function detail(Request $request, Vehicle $vehicle, ?ParkRequest $task = null)
    {
        $vehicle->load(['vendor', 'yard', 'media', 'requests.yard', 'events.user', 'offer.deal'])->loadCount('threads');
        // Задача сверху карточки (владелец 09.10.2026: «жмёшь заявку — „Связались“, а с кем связаться, непонятно»): открытая
        // заявка — та, что открыли в «Заявках», иначе приём, выдача; с ней письмо, по которому она заведена
        // (у выдачи — письмо о продаже).
        $fromRequests = $task !== null;
        // Строка, которую карточка обновит в «Заявках», — та заявка, что открыли (ключ строки — её номер); закрылась — уходит.
        // ТС с её связями и числом веток уже подняты выше — строке заявки догружается только своё.
        $listed = $task?->setRelation('vehicle', $vehicle)->loadMissing(['yard', 'letter', 'creator', 'deal.buyer']);
        if ($listed && ! $listed->isOpen()) {
            session()->now('detail-gone', true);
        }
        $task = $task?->isOpen() ? $task : ($vehicle->openRequest(RequestType::Intake) ?? $vehicle->openRequest(RequestType::Release));
        $letterId = $task?->type === RequestType::Release && $vehicle->sold_message_id ? $vehicle->sold_message_id : $task?->letter_id;
        // Письмо заявки — пометкой среди всех писем ТС (строки, как в «Почте»).
        $letterId ??= $task?->thread_id ? Message::where('thread_id', $task->thread_id)->where('direction', Direction::In)->orderBy('date_at')->value('id') : null;
        // Все письма ТС — и в карточке «Наличия» без заявки (11.10.2026, владелец: «в окошках очень не хватает писем»).
        $messages = Message::whereIn('thread_id', Thread::ofCar($vehicle, $request->user())->select('id'))
            ->with(['author', 'attachments', 'account'])->orderBy('date_at')->orderBy('id')->get();

        $yards = Yard::where('is_active', true)->orderBy('name')->get();
        // «Ждут от нас» сверху карточки (19.10.2026, владелец: «непонятно, что от тебя хотят в этом окне»): письма без ответа
        // — последнее входящее ветки с `needs_reply_at`, то же правило, что шаг «Нужно ответить» в деле и почта.
        $waiting = Thread::ofCar($vehicle, $request->user())->whereNotNull('needs_reply_at')->pluck('id');
        $asks = Twins::collapse($messages->whereIn('thread_id', $waiting)->where('direction', Direction::In)->groupBy('thread_id')->map->last()->values());

        return view('park.vehicles.detail', Stay::of($vehicle, $request->user()) + [
            'asks' => $asks, 'tasks' => Tasks::of([$vehicle->id])[$vehicle->id] ?? [],
            'vehicle' => $vehicle, 'yards' => $yards->pluck('name', 'id'),
            // Свободные места парковок — шторке «Переставить» в карточке (spots_controller); приём и выдача — окном действия.
            'yardRows' => $vehicle->state === VehicleState::Stored ? $yards->mapWithKeys(fn ($y) => [$y->id => $y->freeSpots()]) : [],
            // Из «Заявок» (заявку передали явно) главное — задача: кадры одной лентой, без блоков по стадиям над ней.
            'fromRequests' => $fromRequests, 'listed' => $listed,
            // Строка заявки, которую почта завела и документы ещё читаются, остаётся силуэтом с ходом, как в списке.
            'arrive' => $listed ? (AutoScan::states([$vehicle])[$vehicle->id] ?? null) : null,
            'task' => $task, 'messages' => $messages, 'taskLetterId' => $letterId,
            // Висящие отчёты вендору — кнопкой подвала: о приёме — окно действия сразу на письме, о выдаче — окно писем.
            'reportDue' => ! $task && ActWindowController::reportDue($vehicle),
            'releaseReportUrl' => $vehicle->state === VehicleState::Released && ActWindowController::billable($vehicle)
                && ! $vehicle->events->contains(fn ($e) => $e->type === EventType::ReportSent && ($e->payload['what'] ?? null) === 'Акт выдачи')
                ? $vehicle->reportUrl('release', "/cars/{$vehicle->id}") : null,
            'debtBlocks' => ! ($vehicle->vendor?->release_without_payment ?? false),
        ]);
    }

    /** Окно писем ТС (фрейм letters-frame): письма всех веток одной лентой, этапы — из цепочки кандидата этой ТС. */
    public function letters(Request $request, Vehicle $vehicle, MarkThreadRead $markRead)
    {
        $threads = Thread::ofCar($vehicle, $request->user())->with(['messages.account', 'messages.thread', 'messages.attachments', 'messages.addresses', 'messages.author'])->get();
        // Открыли со строки почты (?at=) — письма прочитаны, как у окна ветки.
        if ($request->query('at') && ! str_contains($request->header('Sec-Purpose', $request->header('X-Sec-Purpose', '')), 'prefetch')) {
            $threads->each(fn (Thread $t) => $markRead($t));
        }

        return view('park.vehicles.letters', [
            'vehicle' => $vehicle,
            'messages' => $threads->flatMap->messages,
            'candidate' => Candidate::where('vehicle_id', $vehicle->id)->latest('id')->first(),
        ]);
    }

    /** Дело ТС одной страницей (CaseView); ?window= — открыть окно писем сразу (ветка, письма ТС или черновик вендору). */
    public function show(Request $request, Vehicle $vehicle)
    {
        $window = (string) $request->query('window');
        // Ещё не принята — это заявка: горит таб «Заявки», а не «Наличие» (адрес дела у всех ТС один).
        if ($vehicle->state->isBefore()) {
            $request->attributes->set('nav.tab', '/requests');
        }

        $case = CaseView::for($vehicle, $request->user(), (int) $request->query('req') ?: null);

        return view('park.vehicles.show', $case + [
            // Полоска срока шапки — тем же расчётом, что в окне «Наличия» (`Park\Stay`, 12.11.2026); долг — уже посчитанный.
            'stay' => Stay::of($vehicle, $request->user(), $case['debt']),
            'window' => preg_match('#^/(mail|cars)/#', $window) ? $window : null,
        ]);
    }

    public function update(Request $request, Vehicle $vehicle, UpdateVehicle $update, LinkThread $link, RegisterCandidate $promote)
    {
        // Поля тождества (VehicleFields) шлёт форма дела; договор — шторка «Договор». Одна дверь на обе.
        VehicleFields::clean($request);
        $data = $request->validate(VehicleFields::rules(identity: $request->hasAny(['brand_id', 'model_id', 'ref', 'vin', 'plate'])) + [
            'contract_kind' => ['nullable', Rule::in(['storage', 'commission'])], 'contract_no' => ['nullable', 'string', 'max:60'], 'contract_at' => ['nullable', 'date'], 'assigned_price' => ['nullable', 'integer', 'min:0'],
            'owner_party_id' => ['nullable', 'exists:billing_parties,id'], 'storage_rate' => ['nullable', 'numeric', 'min:0'], 'storage_rate_note' => ['nullable', 'string', 'max:120'], 'billing_cadence' => ['nullable', Rule::enum(Cadence::class)],
            'back' => ['nullable', 'string', 'max:200', 'regex:#^/(?!/)#'],
        ]);
        $back = $data['back'] ?? null;
        unset($data['back']);
        // Приёмщик правит всё, кроме денег (30.10.2026): ставка, договор и счёт — управляющему (`User::parkMoney`);
        // оценочная стоимость — данные машины, её правят все.
        if (! $request->user()->parkMoney()) {
            $data = array_diff_key($data, array_flip(['storage_rate', 'storage_rate_note', 'billing_cadence', 'contract_kind', 'contract_no', 'contract_at', 'assigned_price', 'owner_party_id']));
        }
        $update($vehicle, $data, $request->user());
        // Вписали номер, VIN или госномер — письма с ними находят дело, а цепочка о той же ТС уходит из «Из писем».
        $link->forVehicle($vehicle->refresh());
        $promote->forVehicle($vehicle);

        return redirect($back ?: "/cars/{$vehicle->id}")->with('toast', 'Сохранено');
    }

    /** Поправить день приёма и выдачи — шторка «Даты» из карточки строки и дела (`SetDates`). */
    public function dates(Request $request, Vehicle $vehicle, SetDates $dates)
    {
        $data = $request->validate(['accepted_at' => ['nullable', 'date'], 'released_at' => ['nullable', 'date'], 'source' => ['nullable', 'string', 'max:16']]);
        // Дата — кнопка в строке, полей под ней нет: отказ — тостом, а не ошибкой у поля.
        try {
            $changed = $dates($vehicle, $request->user(), isset($data['accepted_at']) ? Carbon::parse($data['accepted_at']) : null, isset($data['released_at']) ? Carbon::parse($data['released_at']) : null, $data['source'] ?? null);
        } catch (ValidationException $e) {
            return back()->with('toast', collect($e->errors())->flatten()->first());
        }

        if (! $changed) {
            return back()->with('toast', 'Дата та же');
        }

        // Отправленный счёт месяца исправился сам (`ReviseAfterDates`) — тут же словами, отправить его — в «Счетах и актах».
        $revised = collect($request->attributes->get('closing-revised', []))
            ->map(fn ($r) => 'счёт '.$r['invoice']->label().' исправлен: '.Money::rub($r['was']).' → '.Money::rub($r['invoice']->total))->implode(', ');

        return back()->with('toast', (isset($data['released_at']) ? 'Дата выдачи поправлена' : 'Дата приёма поправлена').($revised ? ', '.$revised : ''));
    }

    /** День забора, о котором договорились (`PlanPickup`): кнопка-дата в окошке и в деле, пустая — договорённость снята. */
    public function pickup(Request $request, Vehicle $vehicle, PlanPickup $plan)
    {
        $at = $request->validate(['pickup_at' => ['nullable', 'date']])['pickup_at'] ?? null;
        $plan($vehicle, $request->user(), $at ? Carbon::parse($at) : null);

        return back()->with('toast', $at ? 'Забор назначен' : 'Дата забора снята');
    }

    /** Страховая продала ТС: дата и кому выдать — руками или поправить то, что вынул разбор письма. `clear` — не продано. */
    public function sold(Request $request, Vehicle $vehicle, MarkSold $sold)
    {
        // Кто заберёт — и приёмщик (покупатель приехал на ворота); снять выдачу и срок за счёт вендора — управляющий.
        abort_unless($request->user()->parkHandles(), 404);
        if ($request->boolean('clear')) {
            abort_unless($request->user()->canManagePark(), 403);
            // Заявка на выдачу, которую завело «продано», снимается вместе с продажей.
            $sold->clear($vehicle, $request->user(), 'Выдача снята');
            $vehicle->log(EventType::Updated, $request->user(), ['fields' => ['sold_at']]);

            return redirect("/cars/{$vehicle->id}")->with('toast', 'Выдача снята');
        }
        $data = $request->validate(['sold_at' => ['required', 'date'], 'pickup_name' => ['nullable', 'string', 'max:120'], 'pickup_phone' => ['nullable', 'string', 'max:20'],
            'buyer_free_until' => ['nullable', 'date', 'after_or_equal:sold_at']]);
        // Телефон — тем же видом, что из письма: «+7 900 123-45-67», а не набранные подряд цифры.
        $phone = ! empty($data['pickup_phone']) ? Phone::format(Phone::normalize($data['pickup_phone']) ?? $data['pickup_phone']) : null;
        $sold($vehicle, $request->user(), Carbon::parse($data['sold_at']), $data['pickup_name'] ?? null, $phone);
        // Срок хранения за счёт вендора приходит письмом и живёт только руками: пустое поле его снимает.
        if ($vehicle->vendor?->buyer_pays_late && $request->user()->parkMoney()) {
            $vehicle->update(['buyer_free_until' => $data['buyer_free_until'] ?? null]);
        }

        return redirect("/cars/{$vehicle->id}")->with('toast', 'На выдачу');
    }

    public function upload(Request $request, Vehicle $vehicle, PhotoIngest $ingest)
    {
        $request->validate(['file' => ['required', 'file', 'max:65536']]);
        $file = $request->file('file');
        $papers = $request->input('collection') === 'papers';
        // Кадр ложится в ту карточку, откуда его добавили; снято в приложении — `source: app`, из письма кадры приносит импорт ветки.
        $stage = PhotoStage::tryFrom((string) $request->input('stage')) ?? PhotoStage::Intake;
        try {
            if ($papers) {
                // Из карточки «Фото, файл» окна — со стадией: окно показывает файлы своего шага, дело — все.
                $vehicle->addMedia($file)->usingFileName(preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $file->getClientOriginalName()) ?: 'dokument')
                    ->withCustomProperties($request->boolean('files') ? ['stage' => $stage->value] : [])->toMediaCollection('papers');
            } else {
                // Глаз у ТС — показ в продаже: скрыт, только если продажа уже опубликована (`Hidden::incoming`).
                $ingest->fromPhone($vehicle, 'photos', $request, properties: ['stage' => $stage->value, 'source' => 'app'] + Hidden::incoming($vehicle));
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $papers ? $this->papers($vehicle, $request->boolean('files') ? $stage : null) : $this->gallery($vehicle, $stage->value, $request->boolean('files'));
    }

    public function reorder(Request $request, Vehicle $vehicle)
    {
        $order = $request->validate(['order' => ['required', 'array'], 'order.*' => ['integer']])['order'];
        $photos = $vehicle->photos();
        $ids = array_values(array_intersect($order, $photos->pluck('id')->all()));
        if (! $ids) {
            return $this->gallery($vehicle);
        }
        // Карточка отдаёт порядок только своей стадии: её кадры встают на свои же места в общей ленте, остальные
        // не двигаются — иначе перестановка в одной карточке переставила бы всю галерею и сменила главный кадр ТС.
        Media::setNewOrder(PhotoBlocks::order($photos->pluck('id')->all(), $ids));

        // Переставляли внутри одной карточки — ей и возвращаем кнопку камеры.
        return $this->gallery($vehicle, PhotoStage::of($photos->firstWhere('id', $ids[0]))->value);
    }

    /** Файл машины этой ТС (`Cars\Car`): кадры и документы у ТС и её продажи одни. */
    private function owns(Vehicle $vehicle, Media $media): bool
    {
        return $media->model_type === Car::class && $media->model_id === $vehicle->car_id;
    }

    /** Глаз: показывать кадр в продаже или нет. В деле ТС видны все. */
    public function hideMedia(Vehicle $vehicle, Media $media)
    {
        abort_unless($this->owns($vehicle, $media) && $media->collection_name === 'photos', 404);
        Hidden::toggle($media);

        // Кадр клиент перевернул сам, главного у стоянки нет — ряд не нужен (как глаз CRM, `OfferPhotoController::afterEye`).
        return response()->noContent();
    }

    /** «Показать все» / «Скрыть все» — кадры карточки стадии, без стадии (карточка строки) — все. */
    public function visibility(Request $request, Vehicle $vehicle)
    {
        // Глаз пачкой (`photos[id] = 0|1`, `Hidden::apply`) — тем же адресом.
        if (($want = Hidden::wanted($request)) !== null) {
            Hidden::apply($vehicle->photos(), $want);

            return response()->noContent();
        }
        $stage = PhotoStage::tryFrom((string) $request->input('stage'));
        $photos = $vehicle->photos()->filter(fn ($m) => ! $stage || PhotoStage::of($m) === $stage);
        Hidden::set($photos, $request->boolean('hidden'));

        return response()->noContent();
    }

    public function rotateMedia(Request $request, Vehicle $vehicle, Media $media, RotatePhoto $rotate)
    {
        abort_unless($this->owns($vehicle, $media), 404);
        $rotate($media, RotatePhoto::turns($request));

        return $media->collection_name === 'photos' ? $this->gallery($vehicle, PhotoStage::of($media)->value) : $this->papers($vehicle);
    }

    public function destroyMedia(Vehicle $vehicle, Media $media)
    {
        abort_unless($this->owns($vehicle, $media), 404);
        // Документ из письма не удаляется: письмо подгрузит его снова (01.12.2026, `Media\PaperDelete`).
        abort_if(\App\Media\PaperDelete::refusal($media) !== null, 403, \App\Media\PaperDelete::FROM_MAIL);
        // У документа стадии нет: его удаление обновляет «Документы», а карточки кадров не трогает — иначе
        // читающая карточка «Фото от страховой» вернулась бы с плиткой камеры.
        $photo = $media->collection_name === 'photos' ? PhotoStage::of($media) : null;
        $media->delete();

        return $photo ? $this->gallery($vehicle, $photo->value) : $this->papers($vehicle);
    }

    /** Переименовать документ ТС (`x-ui.file-rename`, `Media\DocName`): ответ — новое имя, в истории ТС было → стало. */
    public function renameMedia(Request $request, Vehicle $vehicle, Media $media)
    {
        abort_unless($this->owns($vehicle, $media) && $media->collection_name === 'papers', 404);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:200']]);
        [$was, $now] = DocName::rename($media, (string) ($data['name'] ?? ''));
        if ($was !== $now) {
            $vehicle->log(EventType::Note, $request->user(), ['text' => 'Переименован документ: '.$was.' → '.$now]);
        }

        return $request->expectsJson() ? response()->json(['name' => $now]) : back()->with('toast', 'Переименовано');
    }

    /**
     * «Распознать» в меню документа (23.11.2026, владелец: «распознания очень не хватает»; как в CRM, `OfferPhotoController::scan`):
     * прочитанный текст забыт, документ читается заново; по концу чтения найденное — в поля ТС (`AutoScan::finished`).
     */
    public function scanMedia(Request $request, Vehicle $vehicle, Media $media)
    {
        abort_unless($this->owns($vehicle, $media) && $media->collection_name === 'papers', 404);
        $file = new Paper($media);
        abort_unless(DocumentText::scannable($file), 422, 'Этот файл не распознать');
        DocumentText::forget($file);
        Reader::read(new VehicleSubject($vehicle), [$file->scanId()]);

        return back()->with('toast', 'Распознаём документ: найденное встанет в данные ТС');
    }

    public function note(Request $request, Vehicle $vehicle)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);
        $vehicle->log(EventType::Note, $request->user(), ['text' => $data['text']]);

        return back()->with('toast', 'Записано');
    }

    /**
     * «Сделано» у письма, которое ждало ответа (осмотр, бумаги, вопрос): вопрос закрыт без письма — позвонили.
     * Метка ложится на ветку (`answered_at`), и её видят одинаково дело, почта и лента; новое письмо вендора
     * снова откроет вопрос (`Threads::refresh` сравнивает даты).
     */
    public function letterDone(Request $request, Vehicle $vehicle, Message $message, Threads $threads)
    {
        abort_unless($message->thread?->vehicle_id === $vehicle->id, 404);
        // Тот же текст в других ветках машины (`Mail\Twins`) — блок был один, закрываем все.
        $waiting = Thread::where('vehicle_id', $vehicle->id)->whereNotNull('needs_reply_at')->pluck('id');
        $last = Message::whereIn('thread_id', $waiting)->where('direction', Direction::In)->orderBy('date_at')->orderBy('id')->get()->groupBy('thread_id')->map->last()->values();
        foreach (Twins::of($message, $last->push($message)->unique('id'))->pluck('thread')->unique('id') as $thread) {
            $threads->answered($thread, $request->user());
            app(MarkThreadRead::class)($thread);
        }

        return redirect("/cars/{$vehicle->id}")->with('toast', 'Сделано');
    }

    /** Бумага вендору: состояние с датой, сканом и письмом. Новая бумага — та же форма без {doc}. */
    public function doc(Request $request, Vehicle $vehicle, MarkDoc $mark, ?Doc $doc = null)
    {
        $data = $request->validate([
            'kind' => [$doc ? 'nullable' : 'required', Rule::enum(DocKind::class)], 'direction' => ['nullable', Rule::in(['out', 'in'])],
            'state' => ['required', Rule::enum(DocState::class)], 'at' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:255'],
            'thread_id' => ['nullable', 'exists:mail_threads,id'], 'file' => ['nullable', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,heic,doc,docx'],
        ]);
        $doc ??= Doc::firstOrCreate(['vehicle_id' => $vehicle->id, 'kind' => $data['kind'], 'direction' => $data['direction'] ?? 'out']);
        abort_unless($doc->vehicle_id === $vehicle->id, 404);
        $mediaId = null;
        if ($file = $request->file('file')) {
            $mediaId = $vehicle->addMedia($file)->usingFileName(OfferPhotoController::safeName($file->getClientOriginalName()))->withCustomProperties(['kind' => 'act', 'doc' => $doc->kind->value])->toMediaCollection('papers')->id;
        }
        $mark($doc, $request->user(), DocState::from($data['state']), isset($data['at']) ? Carbon::parse($data['at']) : null, $mediaId, $data['thread_id'] ?? null, $data['note'] ?? null);

        return back()->with('toast', DocState::from($data['state'])->label());
    }

    public function cancel(Request $request, Vehicle $vehicle, CancelVehicle $cancel)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $cancel($vehicle, $request->user(), $data['reason'] ?? null);

        return redirect("/cars/{$vehicle->id}")->with('toast', 'Не привезена');
    }

    /**
     * «Отменить заявку» до приёма: ТС и заявки исчезают, письмо возвращается в «Из писем».
     */
    public function destroy(Request $request, Vehicle $vehicle, UnwindVehicle $unwind)
    {
        $stored = $vehicle->state === VehicleState::Stored;
        $candidate = $unwind($vehicle, $request->user());

        return $candidate
            ? redirect('/requests/from-mail')->with('toast', $stored ? 'Заведение отменено, письма снова в «Из писем»' : 'Заявка отменена, письмо снова в «Из писем»')
            : redirect('/requests')->with('toast', $stored ? 'Заведение отменено' : 'Заявка отменена');
    }

    /** «В продажу»: черновик предложения этой ТС в CRM; чип в шапке становится ссылкой на него. */
    /**
     * «В продажу» шторкой (13.10.2026, владелец: «админу важно понимать, что закупочная считается корректно»): оценочная —
     * поправить можно, закупочная — по правилу от оценочной (`Pricing::floorFrom`), равна оценочной или своя.
     */
    public function sell(Request $request, Vehicle $vehicle, PutOnSale $sell, UpdateVehicle $updateVehicle, UpdateOffer $updateOffer)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'value' => ['nullable', 'string', 'max:20'],
            'floor_mode' => ['nullable', 'in:rule,value,own'],
            'floor' => ['nullable', 'string', 'max:20'],
        ]);
        $rubles = fn (?string $v) => Money::rubles($v) ?: null;
        $value = $rubles($data['value'] ?? null);
        $mode = $data['floor_mode'] ?? null;
        $floor = match ($mode) {
            'rule' => $value ? Pricing::floorFrom($value) : null,
            'value' => $value,
            'own' => $rubles($data['floor'] ?? null),
            default => null,
        };
        if ($mode && ! $floor) {
            throw ValidationException::withMessages([$mode === 'own' ? 'floor' : 'value' => $mode === 'own' ? 'Нужна закупочная' : 'Нужна оценочная']);
        }
        $by = $request->user();
        if ($value && $value !== (int) $vehicle->value) {
            $updateVehicle($vehicle, ['value' => $value], $by);
        }
        $offer = $sell($vehicle->refresh(), $by);
        if ($floor && (int) $offer->floor_price !== $floor) {
            $offer = $updateOffer($offer, ['floor_price' => $floor], $by, ['why' => 'В продажу с парковки']);
        }

        return back()->with('toast', $floor ? 'В продажу за '.Money::rub($floor).', черновик в CRM' : 'Черновик продажи в CRM');
    }

    /** «Убрать из продажи»: черновик удаляется, опубликованное — в архив; ТС с файлами остаётся (`TakeOffSale`). */
    public function unsell(Request $request, Vehicle $vehicle, TakeOffSale $takeOff)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $takeOff($vehicle, $request->user());

        return back()->with('toast', 'Снята с продажи');
    }

    public function move(Request $request, Vehicle $vehicle, Move $move)
    {
        $data = $request->validate(['yard_id' => ['required', 'exists:park_yards,id'], 'spot' => ['nullable', 'string', 'max:16']]);
        $vehicle = $move($vehicle, $request->user(), Yard::findOrFail($data['yard_id']), $data['spot'] ?? null);

        return back()->with('toast', $vehicle->spot ? 'Переставлена на '.$vehicle->spot : 'Переставлена');
    }

    /** Обмен местами со схемы парковки: нажали ТС, потом занятое место (`SwapSpots`). */
    public function swap(Request $request, Vehicle $vehicle, SwapSpots $swap)
    {
        $data = $request->validate(['with' => ['required', 'integer']]);
        $other = Vehicle::findOrFail($data['with']);
        $swap($vehicle, $other, $request->user());

        return back()->with('toast', 'Поменялись местами');
    }

    /** Ставка машины одной шторкой (`x-park.rate`): тип ТС, своя ставка, почему, оценочная (`VehicleRate`). */
    /**
     * Ставка ТС (`x-park.rate`) и шторка «Хранение» окошка (`x-park.storage-sheet`, 09.11.2026): `mode=total` — своя сумма
     * за весь срок выданной ТС, `mode=rate` — по ставке, своя сумма снимается. Без `mode` — прежняя шторка ставки.
     */
    public function rate(Request $request, Vehicle $vehicle, UpdateVehicle $update)
    {
        if ($request->input('mode') === 'total') {
            abort_unless($vehicle->state === VehicleState::Released, 422);
            $request->merge(['storage_total' => str_replace([' ', ' ', ','], ['', '', '.'], (string) $request->input('storage_total'))]);
            $data = $request->validate([
                'storage_total' => ['required', 'numeric', 'min:0', 'max:100000000'],
                'storage_rate_note' => ['nullable', 'string', 'max:120'],
            ], ['storage_total.required' => 'Нужна сумма']);
            $update($vehicle, ['storage_total' => (float) $data['storage_total']] + array_intersect_key($data, ['storage_rate_note' => 1]), $request->user());

            return back()->with('toast', 'Хранение '.Money::rub($vehicle->storage_total));
        }
        $data = VehicleRate::from($request);
        if ($request->input('mode') === 'rate') {
            $data['storage_total'] = null;
        }
        $update($vehicle, $data, $request->user());
        $shown = VehicleRate::shown($vehicle->refresh());

        return back()->with('toast', $shown['text'] ? 'Ставка '.$shown['text'] : 'Сохранено, ставки нет');
    }

    /** Перевод в другой город (`Transfer`): после него управляющий прежнего города ТС не видит — назад в «Наличие». */
    public function transfer(Request $request, Vehicle $vehicle, Transfer $transfer)
    {
        $data = $request->validate(['to' => ['required', Rule::in(array_keys(City::transferTargets($vehicle)))], 'day' => ['required', 'date', 'before_or_equal:today']]);
        [$kind, $id] = explode(':', $data['to']);
        $yard = $kind === 'y' ? Yard::withoutGlobalScope(City::SCOPE)->findOrFail((int) $id) : null;
        $vehicle = $transfer($vehicle, $request->user(), $yard, $kind === 'c' ? (int) $id : null, Carbon::parse($data['day']));
        $toast = 'Переведена: '.City::name($vehicle->city_id);

        return Vehicle::whereKey($vehicle->id)->exists() ? back()->with('toast', $toast) : redirect('/cars')->with('toast', $toast);
    }

    /** «Это Санкт-Петербург»: город ТС, которой система не уверена (`SetCity`). Отвечает туда же — карточка или дело. */
    public function city(Request $request, Vehicle $vehicle, SetCity $setCity)
    {
        $data = $request->validate(['city' => ['required', 'integer']]);
        $setCity($vehicle, $request->user(), (int) $data['city']);

        return back()->with('toast', 'Город: '.City::name((int) $data['city']));
    }

    /** Парковка у ТС, заведённой без неё: со дня приёма, не перестановка. Форма шага несёт и поля ТС. */
    /**
     * Парковка ТС, принятой без неё, и вместе — фактический день приёма (02.11.2026: по письму принята днём письма, а оно
     * уходит позже). Дата — только тому, кто видит деньги (от неё хранение). Из карточки строки — к следующей ТС без парковки.
     */
    public function yard(Request $request, Vehicle $vehicle, SetYard $setYard, SetDates $dates)
    {
        $data = $request->validate(['yard_id' => ['required', 'exists:park_yards,id'], 'spot' => ['nullable', 'string', 'max:16'],
            'accepted_at' => ['nullable', 'date'], 'accepted_source' => ['nullable', 'string', 'max:16']]);
        $user = $request->user();
        DB::transaction(function () use ($data, $vehicle, $user, $setYard, $dates) {
            if (! empty($data['accepted_at']) && $user->parkDates()) {
                $dates($vehicle, $user, Carbon::parse($data['accepted_at']), null, $data['accepted_source'] ?? null);
            }
            $setYard($vehicle, $user, Yard::findOrFail($data['yard_id']), $data['spot'] ?? null);
        });

        return $request->header('Turbo-Frame') === 'detail'
            ? back()->with('toast', 'Парковка указана')->with('detail-advance', true)
            : redirect("/cars/{$vehicle->id}")->with('toast', 'Парковка указана');
    }

    /** «Снова ждём»: отменённая ТС возвращается в ожидание с заявкой на приём. */
    public function restore(Request $request, Vehicle $vehicle, RestoreVehicle $restore)
    {
        $restore($vehicle, $request->user(), $request->input('reason'));

        return redirect("/cars/{$vehicle->id}")->with('toast', 'Снова ждём');
    }

    public function undoIntake(Request $request, Vehicle $vehicle, UndoIntake $undo)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $undo($vehicle, $request->user(), $data['reason'] ?? null);

        return redirect("/cars/{$vehicle->id}")->with('toast', 'Приём отменён');
    }

    public function undoRelease(Request $request, Vehicle $vehicle, UndoRelease $undo)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $undo($vehicle, $request->user(), $data['reason'] ?? null);

        return redirect("/cars/{$vehicle->id}")->with('toast', 'Выдача отменена');
    }

    /**
     * Параметры «Наличия» — одни у списка и у выгрузки. Окном «Фильтр», как в CRM (02.12.2026, владелец: «такие же классные
     * фильтры, как в CRM: выгрузку по принятым и выданным за 3 месяца пришлось просить у тебя»): от «когда» к «что» — дата приёма
     * и дата выдачи (промежуток; «приняты, выданы — не очевидно, что это даты»), вендор, город, парковка, тип ТС, марка, модель,
     * дней на парковке; деньги — тем, кто их видит (`parkMoney`): у выданных — счёт (`OutMoney`), у стоящих — «Без ставки»;
     * задачи последними. Документу «Счетов и актов» (`$list`) — чипы рядом, без денег: суммы у него свои.
     */
    public function facets(Request $request, ?string $list = null): Facets
    {
        $noRate = null;
        $facets = null;
        $money = $list === null && $request->user()->parkMoney();
        $preset = $list !== null ? 'out' : self::preset($request);
        // Окно — у «Наличия»; у документа «Счетов и актов» чипы рядом, как были: задачи, вендор, парковка, тип, месяц.
        $window = $list === null;

        $facets = Facets::for($request, $list ?? 'park-vehicles', ...array_values(array_filter([
            $window ? Facet::dates('accepted', 'Дата приёма', 'park_vehicles.accepted_at')->icon('date')->any('Любая') : null,
            $window && $preset !== 'stored' ? Facet::dates('released', 'Дата выдачи', 'park_vehicles.released_at')->icon('date')->any('Любая') : null,
            Common::vendor('park_vehicles.vendor_id'),
            $window ? Common::city('park_vehicles.city_id') : null,
            Common::yard('park_vehicles.yard_id')->icon('park'),
            Common::category(Car::sql('park_vehicles', 'category'), 'Без типа'),
            $window ? Facet::column('brand', 'Марка', ['марка', 'марки', 'марок'], Car::sql('park_vehicles', 'brand_id'))->numeric()->icon('brand')
                ->labels(fn (array $ids) => Brand::whereIn('id', array_map('intval', $ids))->get(['id', 'name'])
                    ->mapWithKeys(fn (Brand $b) => [(string) $b->id => new Option((string) $b->id, $b->name)])->sortBy('label')->all()) : null,
            $window ? Facet::column('model', 'Модель', ['модель', 'модели', 'моделей'], Car::sql('park_vehicles', 'model_id'))->numeric()->icon('car')
                ->labels(fn (array $ids) => CarModel::whereIn('id', array_map('intval', $ids))->with('brand:id,name')->get(['id', 'brand_id', 'name'])
                    ->mapWithKeys(fn (CarModel $m) => [(string) $m->id => new Option((string) $m->id, $m->name, hint: $m->brand?->name)])->all()) : null,
            // Сутки — как в строке (`Vehicle::daysStored`): с дня приёма по день выдачи (стоит — по сегодня) включительно.
            $window ? Facet::range('days', 'Дней на парковке', '(coalesce(park_vehicles.released_at, now())::date - park_vehicles.accepted_at::date + 1)', 'д')->icon('duration') : null,
            // Месяц выдачи галками — как вели сверку с вендором до промежутка дат (09.10.2026); у документа «Счетов и актов» — тоже.
            $preset === 'out' ? Facet::column('month', 'Месяц выдачи', ['месяц', 'месяца', 'месяцев'], "to_char(park_vehicles.released_at, 'YYYY-MM')")->natural()->icon('date')
                ->labels(fn (array $keys) => collect($keys)->filter(fn ($k) => preg_match('/^\d{4}-\d{2}$/', $k))->sortDesc()
                    ->mapWithKeys(fn ($k) => [$k => new Option($k, mb_convert_case(Carbon::createFromFormat('!Y-m', $k)->translatedFormat('F Y'), MB_CASE_TITLE))])->all()) : null,
            $money && $preset !== 'stored' ? Facet::column('money', 'Счёт', ['состояние', 'состояния', 'состояний'], OutMoney::sql())->natural()->icon('wallet')
                ->labels(fn (array $keys) => collect(OutMoney::LABELS)->only($keys)->map(fn ($label, $key) => new Option($key, $label))->all()) : null,
            // «Без ставки» — пока такие ТС есть: у них не заполнены тип или стоимость, либо у вендора нет прайса. Правят их в
            // карточке строки. Число — в границах выбранных парковок, как и прочие числа. Приёмщику ставок нет — и чипа тоже.
            // Красной пилюлей в ряду (`quick`), а не только в окне: это дело, а не разрез — за окном его не замечали (02.12.2026).
            $money && $preset !== 'out' ? Facet::toggle('gap', 'Без ставки', function ($v) use ($request, &$noRate, &$facets) {
                $v->whereIn('park_vehicles.id', $noRate ??= $this->noRate($request, $facets->selected('yard')));
            })->icon('blocked')->tone('pill-count-danger')->quick()->counted(function () use ($request, &$noRate, &$facets) {
                return count($noRate ??= $this->noRate($request, $facets->selected('yard')));
            }) : null,
            // Задачи — рабочая очередь, а не разрез данных: последней строкой окна.
            Tasks::facet()->icon('label'),
        ])));

        return $list === null ? $facets->saving('park-cars') : $facets;
    }

    /**
     * Выборка «Наличия» по адресу: пилюля (стоят или выбыли), `?state=`, поиск по всем состояниям, чипы, сортировка.
     *
     * @return array{0: Builder, 1: ?VehicleState, 2: string, 3: Sort}
     */
    private static function preset(Request $request): string
    {
        return array_key_exists((string) $request->query('preset'), self::PRESETS) ? $request->query('preset') : 'stored';
    }

    private function listQuery(Request $request, Facets $facets, ?\Closure $scope = null): array
    {
        $q = trim((string) $request->query('q'));
        // Свой круг ТС (документ «Счетов и актов») — без пилюль: стоящие и выданные вместе.
        $preset = $scope ? 'scoped' : self::preset($request);
        $state = VehicleState::tryFrom((string) $request->query('state')) ?? ($q !== '' || $preset === 'all' || $scope ? null : ($preset === 'out' ? VehicleState::Released : VehicleState::Stored));
        // Лента площадок и сделка — заранее: ставку и набежавшее считаем по каждой строке списка.
        $vehicles = Vehicle::withCount(['threads', 'threads as waiting_count' => fn ($t) => $t->whereNotNull('needs_reply_at')])
            ->with(['vendor', 'yard', 'offer.deal.buyer', 'requests',
                'events' => fn ($e) => $e->whereIn('type', [EventType::Accepted, EventType::Moved, EventType::Departed])])
            ->when($state, fn ($v, $s) => $v->where('state', $s))
            ->when(! $state && $q === '' && $preset === 'all', fn ($v) => $v->whereIn('state', [VehicleState::Stored, VehicleState::Released]))
            // Деньги выданной словом — в строке, карточке и выгрузке, тем же выражением, что чип «Деньги».
            ->when($state === VehicleState::Released, fn ($v) => $v->addSelect(DB::raw(OutMoney::sql().' as money_state')))
            ->when($scope, fn ($v) => $scope($v))
            ->search($q);
        $sorts = $request->user()?->parkMoney() ? self::SORTS : array_diff_key(self::SORTS, array_flip(['rate', 'amount']));
        // Выданные и документ «Счетов и актов» (владелец 06.11.2026) — по дате выдачи, свежие сверху.
        $sort = Sort::from($request->query('sort'), $sorts, $state === VehicleState::Released || $scope ? '-out' : 'accepted');
        // Сортировка — первой строкой окна «Фильтр» (`Facets::sorted`, 21.12.2026): до `apply`, окно рисуется там.
        // «По парковкам» (12.10.2026) — переключатель вида рядом с сортировкой, в окне «Фильтр» строкой со свитчем; у выданных и
        // документа его нет. Тот же адрес, что в шаблоне «Наличия».
        $flat = $request->query('flat') === '1';
        $toggles = $preset === 'out' || $scope ? [] : [['По парковкам', $request->fullUrlWithQuery(['flat' => $flat ? '' : '1', 'peek' => null, 'page' => null]), ! $flat, 'park']];
        $facets->sorted($sort, toggles: $toggles);
        $facets->apply($vehicles);
        $dir = $sort->dir();
        match ($sort->key) {
            'fresh' => $vehicles->orderBy('created_at', $sort->dir())->orderBy('id', $sort->dir()),
            'accepted' => $vehicles->orderByRaw("accepted_at {$dir} nulls last")->orderBy('id', $dir),
            'name' => $vehicles->orderByRaw("(select b.name from cars c join brands b on b.id = c.brand_id where c.id = park_vehicles.car_id) {$dir} nulls last")
                ->orderByRaw("(select m.name from cars c join car_models m on m.id = c.model_id where c.id = park_vehicles.car_id) {$dir} nulls last")
                ->orderByRaw(Car::sql('park_vehicles', 'year')." {$dir}"),
            'vendor' => $vehicles->orderByRaw("(select vd.name from vendors vd where vd.id = park_vehicles.vendor_id) {$dir} nulls last")->orderByRaw(Car::sql('park_vehicles', 'claim_ref')." {$dir}"),
            'yard' => $vehicles->orderByRaw("(select y.name from park_yards y where y.id = park_vehicles.yard_id) {$dir} nulls last")->orderByRaw('accepted_at asc nulls last'),
            'out' => $vehicles->orderByRaw('released_at '.$sort->dir().' nulls last')->orderBy('id', $sort->dir()),
            default => $vehicles->orderByRaw('accepted_at '.($sort->key === 'days' && ! $sort->desc ? 'desc' : 'asc').' nulls last')->latest(),
        };

        return [$vehicles, $state, $q, $sort];
    }

    /**
     * «Скачать» в «Наличии»: тот же список файлом с колонками таблицы парковки — Питер вёл учёт в Excel и сверяет
     * приёмы и выбытия с вендором по месяцам (09.10.2026).
     */
    public function export(Request $request)
    {
        $facets = $this->facets($request);
        [$vehicles, $state] = $this->listQuery($request, $facets);
        // Имя файла — что в нём (02.12.2026): «Выданы, АльфаСтрахование СПб, принята 1 сен – 30 ноя, 02.12.2026.xlsx».
        // Варианты считаются только у выбранного: `chips(true)` целиком считал бы все марки, модели и «Без ставки» ради имени.
        $picked = collect($facets->keys())->filter(fn ($k) => $facets->on($k))->map(fn ($k) => $facets->chips(true, $k)->first())->filter()
            ->filter(fn ($c) => ($c->on ?? $c->selected !== []) && ! $c->facet->byDefault)
            ->map(fn ($c) => match (true) {
                $c->facet->toggle => mb_strtolower($c->facet->title),
                $c->facet->range || $c->facet->dates => mb_strtolower($c->facet->title.' '.$c->label),
                // До трёх значений — именами («АльфаСтрахование, АльфаСтрахование СПб»), больше — как у чипа («5 вендоров»).
                count($c->selected) <= 3 => collect($c->options)->filter(fn ($o) => in_array($o->key, $c->selected, true))->pluck('label')->implode(', ') ?: $c->label,
                default => $c->label,
            })
            ->take(4)->implode(', ');
        $what = $state === VehicleState::Released ? 'Выданы' : (self::preset($request) === 'all' ? 'Все ТС' : 'Наличие');
        $name = str_replace(['/', '\\', ':'], ' ', trim($what.', '.$picked, ', ')).', '.now()->format('d.m.Y').'.xlsx';
        $vehicles = $vehicles->with('city')->get();
        $totals = Accrual::cachedTotals($vehicles);

        return response()->streamDownload(fn () => VehicleExport::write($vehicles, 'php://output', $totals), $name,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Подсказка для комбобокса: по номеру, VIN, госномеру, марке. */
    public function suggest(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $vehicles = Vehicle::with([])->whereNotIn('state', [VehicleState::Released, VehicleState::Cancelled])
            ->search($q)
            ->latest()->limit(20)->get();

        return response()->json($vehicles->map(fn ($v) => ['id' => $v->id, 'label' => $v->titleWithYear(), 'hint' => implode(', ', array_filter([$v->ref, $v->plate, $v->vin]))]));
    }

    /**
     * Такая ТС уже есть? Номер убытка, полный VIN или госномер из формы (twins_controller) — живые ТС строками,
     * кроме этой (`except`). На разборе письма у строки «Это она»: форма открывается на найденную ТС.
     */
    public function twins(Request $request)
    {
        $ref = mb_strlen((string) $request->query('ref')) >= 4 ? Vehicle::keyFor((string) $request->query('ref')) : '';
        $plate = mb_strlen((string) $request->query('plate')) >= 6 ? Patterns::plateKey($request->query('plate')) : null;
        $vin = Vin::full((string) $request->query('vin')) ?? '';
        $vehicles = $ref === '' && $vin === '' && ! $plate ? collect() : Vehicle::with(['yard', 'media'])
            ->whereNotIn('state', [VehicleState::Released, VehicleState::Cancelled])
            ->when($request->query('except'), fn ($q, $id) => $q->whereKeyNot((int) $id))
            ->whereCar(fn ($q) => $q->when($ref !== '', fn ($w) => $w->orWhere('claim_ref_key', $ref))->when($vin !== '', fn ($w) => $w->orWhere('vin', $vin))->when($plate, fn ($w) => $w->orWhere('plate', $plate)))
            ->latest()->limit(3)->get();

        return view('park.vehicles.twins', ['vehicles' => $vehicles, 'candidate' => (int) $request->query('candidate') ?: null]);
    }

    /** Карточки кадров заново; `$stage` — та, из которой пришёл запрос: только ей возвращается кнопка камеры. */
    /** `files` — загрузка из карточки «Фото, файл» окна приёма и выдачи: её стадия возвращается такой же. */
    private function gallery(Vehicle $vehicle, ?string $stage = null, bool $files = false)
    {
        $vehicle->unsetRelation('media');

        return Stream::view('park.vehicles.photos-stream', ['vehicle' => $vehicle, 'stage' => $stage, 'files' => $files]);
    }

    /** Список документов заново: бумаги живут своей карточкой, к стадиям кадров отношения не имеют. */
    private function papers(Vehicle $vehicle, ?PhotoStage $stage = null)
    {
        $vehicle->unsetRelation('media');

        return Stream::view('park.vehicles.papers-stream', ['vehicle' => $vehicle, 'stage' => $stage]);
    }

    /**
     * Таблица «Наличия» — одно описание на шапку, строки (`x-park.table-row`, кэш `TableRows`) и заголовки парковок и
     * месяцев. Выданные — свои столбцы (архив дела); приёмщику (`User::parkMoney`) денежных нет.
     * Парковка — своим столбцом всегда (29.10.2026, управляющий вёл Excel: там место ТС в каждой строке, у нас оно было
     * заголовком группы или обрезанным хвостом названия). Подробная таблица (`wide`) — ещё и документы ТС, как его Excel и
     * выгрузка: цвет, VIN, СТС, ПТС, полис, стоимость; набор задаём мы, человек его не настраивает. Порядок — по роли
     * столбца, парковочный (`Table::park`, 30.10.2026): принята → дней → ставка → начислено вытекают друг из друга, парковка
     * — самой правой.
     */
    public static function table(bool $out, bool $money, bool $wide = false, bool $doc = false): Table
    {
        $title = new Column('title', 'Марка, модель', grow: true, sort: 'name');
        $yard = new Column('yard', 'Парковка', from: 'sm', sort: 'yard', role: ColRole::Place, rem: 8);
        $vendor = new Column('vendor', '№ убытка', from: 'sm', sort: 'vendor', role: ColRole::Code, rem: 10);
        $accepted = new Column('accepted', 'Принята', from: 'lg', aside: true, sort: 'accepted', cell: 'nums', role: ColRole::When, rem: 6.5);
        $docs = $wide ? [new Column('vin', 'VIN', cell: 'text-sm', role: ColRole::Code, rem: 11), new Column('sts', 'СТС', cell: 'text-sm', role: ColRole::Code, rem: 7),
            new Column('pts', 'ПТС', cell: 'text-sm', role: ColRole::Code, rem: 8), new Column('policy', '№ полиса', cell: 'text-sm', role: ColRole::Code, rem: 9),
            new Column('color', 'Цвет', role: ColRole::State, rem: 6), new Column('value', 'Стоимость', num: true, cell: 'nums', rem: 6)] : [];

        $released = new Column('released', 'Выдана', from: 'sm', sort: 'out', cell: 'nums', role: ColRole::When, rem: 5);
        // Документ «Счетов и актов» (06.11.2026): столбцы выданных, «Ставка» — шторкой на месте (`x-park.rate`), «Сумма» —
        // деньги ТС в этом документе; акты — в окошке ТС.
        if ($doc) {
            // Без парковки (владелец: «указание парковок убрать»).
            return Table::park($title, $vendor, ...$docs, ...[new Column('accepted', 'Принята', from: 'sm', sort: 'accepted', cell: 'nums', role: ColRole::When, rem: 6.5), $released,
                $money ? new Column('rate', 'Ставка', from: 'sm', num: true, sort: 'rate', cell: 'nums', rem: 7) : null,
                $money ? new Column('docsum', 'Сумма', num: true, sort: 'amount', cell: 'nums', rem: 7) : null]);
        }

        return $out
            ? Table::park($title, $yard, $vendor, ...$docs, ...[$accepted, $released,
                $money ? new Column('storage', 'Хранение', num: true, sort: 'amount', cell: 'nums', rem: 7) : null])
            : Table::park($title, $yard, $vendor, ...$docs, ...[new Column('status', 'Статус', from: 'sm', sort: 'tasks', role: ColRole::State, rem: 9), $accepted,
                new Column('days', 'Дней', num: true, sort: 'days', cell: 'nums', role: ColRole::When, rem: 4),
                $money ? new Column('rate', 'Ставка', from: 'sm', num: true, sort: 'rate', cell: 'nums', rem: 5.5) : null,
                $money ? new Column('amount', 'Начислено', num: true, sort: 'amount', cell: 'nums', rem: 7) : null]);
    }
}
