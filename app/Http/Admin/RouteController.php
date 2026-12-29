<?php

namespace App\Http\Admin;

use App\Billing\Actions\TakeFee;
use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Cars\OwnerContacts;
use App\Logistics\Actions\AssignExecutor;
use App\Logistics\Actions\Backdate;
use App\Logistics\Actions\Cancel as CancelTransport;
use App\Logistics\Actions\MarkPickupLetter;
use App\Logistics\Actions\NoteSupplierLetter;
use App\Logistics\Actions\OpenPickup;
use App\Logistics\Actions\SelfPickup;
use App\Logistics\Actions\SetRoute;
use App\Logistics\Actions\StepBack as TransportStepBack;
use App\Logistics\Channel;
use App\Logistics\PickupLetters;
use App\Logistics\Transport;
use App\Logistics\TransportEvent;
use App\Mail\LetterPrompt;
use App\Offers\Actions\AskBuyer;
use App\Offers\Actions\ScheduleOffer;
use App\Offers\Actions\UpdateOffer;
use App\Offers\Exclusive;
use App\Offers\Handover;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\Signing;
use App\Offers\Slots;
use App\Offers\SupplierInvoice;
use App\Offers\SupplierLetterWait;
use App\Offers\SupplierPhones;
use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Support\Ago;
use App\Users\User;
use App\Workflow\Actions\ExtendDeadline;
use App\Workflow\Actions\PlaceOnStage;
use App\Workflow\Actions\SkipLetter;
use App\Workflow\Actions\StepBack;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actions\TakeForManager;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Outcome;
use App\Workflow\Path;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Маршрут на карточке оффера: наши исходы, отмена шага и возврат на пройденный шаг; вывоз — задачей логистики. */
class RouteController
{
    public function exit(Request $request, Offer $offer, Outcome $exit, TakeExit $take, ScheduleOffer $schedule)
    {
        // «Выставить в продажу» маршрута — с выбором слота, как кнопка редактора: в слот — маршрут догонят часы
        // (`ChangeOfferState` в 16:00 сам найдёт выход в «Приём»), сейчас — шаг как обычно.
        // Модератор ведёт сделку целиком (24.11.2026, владелец: «всё по сделке»): отказ поставщика, закрытие, «Оплата получена / не
        // поступила», отказ за менеджера. Выставить в продажу — нет: цена и показ у админа (`Outcome::publishes`); тупик до сделки
        // («Подтверждений нет» на выборе подтверждения) — тоже решение по продаже.
        abort_if(! $request->user()->canManageCrm() && ($exit->loadMissing('to.block')->publishes()
            || (! $offer->deal?->isActive() && $exit->to?->block?->isDeadEnd())), 403);
        // Шаг «Новая цена продажи» (20.12.2026) — только кнопками плашки: цена не ниже закупочной (`SetNewPrice`) или отказ
        // (`RefuseDeal::drop`); голый выход выставил бы по прежней цене.
        if ($exit->loadMissing('from')->from?->name === \App\Workflow\Stage::NEW_PRICE) {
            throw ValidationException::withMessages(['route' => 'Новая цена продажи: «Новая цена…» или «Отказаться…» в плашке сверху']);
        }
        // «Беру в работу» за менеджера (и «Уже согласился») сразу — админ (07.12.2026, `User::takesForManager`); модератор просит
        // админа согласовать (`Offers\TakeApprovals`, шторка `x-route.take-approval-sheet` шлёт сюда же с комментарием) — ниже,
        // когда поля шага собраны. Менеджер с `staff_takes` (Сахиб) — модератор жмёт сам, «Вы уверены?» спросил вид.
        $taking = ($request->input('for') === 'manager' && $exit->takes()) || $request->boolean('then_take');
        $approval = $taking && ! $request->user()->takesForManager($offer->deal?->isActive() ? $offer->deal->buyer : null);
        $when = Slots::when($request->input('when'), $request->input('day'), Slots::NOW);
        // Выход в продажу из черновика — с решением об эксклюзиве за оценку (`Exclusive::undecided`), и сейчас, и слотом; решение —
        // одной транзакцией с выходом: не вышло (нет фото) — и решения нет, шторка спросит снова.
        $publishes = $exit->to?->offer_state === OfferState::Open && in_array($offer->state, [OfferState::Draft, OfferState::Gallery], true);
        if ($when !== Slots::NOW && $publishes) {
            $offer = DB::transaction(function () use ($request, $offer, $when, $schedule) {
                Exclusive::decideFrom($request, $offer);

                return $schedule($offer, $when, $request->user(), until: Slots::urgentUntil($request->input('urgent_until')));
            });

            return back(fallback: "/offers/{$offer->number}")->with('toast', $offer->isUrgent()
                ? 'Срочно в продаже, приём до '.Ago::day($offer->bids_close_at, true)
                : 'Выйдет '.Slots::phrase($offer->slot_at));
        }
        // На оплату поставщику менеджером — только со счётом поставщика (`SupplierInvoice`, шторка «Счёт поставщика»).
        if ($request->input('for') !== 'manager' && SupplierInvoice::needs($offer->deal?->isActive() ? $offer->deal : null, $exit)) {
            throw ValidationException::withMessages(['exit' => 'Сначала нужен счёт поставщика: менеджер платит по нему']);
        }
        // Свободное время поставщика — шторкой слотов (`OfferSigningSlots`), время за менеджера — выбором (`PickSigningTime`).
        if (Signing::slotsExit($exit)) {
            throw ValidationException::withMessages(['exit' => 'Нужно время, что предложил поставщик']);
        }
        // «Запись подтверждена» — с временем, что подтвердил поставщик (шторка, `ConfirmSigning`).
        if (Signing::confirmExit($exit) && ! $offer->deal?->signing_at) {
            throw ValidationException::withMessages(['exit' => 'Нужно время записи']);
        }
        if (Signing::pickExit($exit) && ! $offer->deal?->signing_at && ! ($offer->deal && (Signing::named($offer->deal) || Signing::declined($offer->deal)->isNotEmpty()))) {
            throw ValidationException::withMessages(['exit' => 'Сначала нужно время']);
        }
        // Владелец списком контактов (`x-route.contacts`, 17.11.2026): первый — в поля имени и телефона шага, все — в шаг и машине.
        $cf = Handover::contactFields($exit->to);
        // Номер сотрудника поставщика — ошибкой, а не молча (`SupplierPhones`, 03.12.2026).
        foreach ([...(array) $request->input('contacts', []), ...array_map(fn ($v) => ['phone' => $v], (array) $request->input('fields', []))] as $c) {
            foreach (SupplierPhones::inText(is_array($c) && is_scalar($c['phone'] ?? null) ? (string) $c['phone'] : '') as $n) {
                throw ValidationException::withMessages(['contacts' => 'Это телефон '.SupplierPhones::whose($n).', владельцу его не пишем']);
            }
        }
        $contacts = $cf && $request->has('contacts') ? OwnerContacts::clean((array) $request->input('contacts')) : null;
        if ($contacts !== null) {
            // Обязательные имя и телефон шага — ошибкой блока контактов: полей `fields.*` в шторке нет, их ошибку не видно.
            $byKey = collect($exit->staffFields())->keyBy('key');
            if ((($byKey[$cf['name']]['required'] ?? false) && ! ($contacts[0]['name'] ?? null)) || (($byKey[$cf['phone']]['required'] ?? false) && ! ($contacts[0]['phone'] ?? null))) {
                throw ValidationException::withMessages(['contacts' => 'Нужны ФИО и телефон']);
            }
            $request->merge(['fields' => [...(array) $request->input('fields', []), $cf['name'] => $contacts[0]['name'] ?? '', $cf['phone'] => $contacts[0]['phone'] ?? '']]);
        }
        $payload = [];
        foreach ($exit->staffFields() as $field) {
            $value = trim((string) $request->input("fields.{$field['key']}", ''));
            if ($value === '' && ($field['required'] ?? false)) {
                throw ValidationException::withMessages(["fields.{$field['key']}" => 'Нужно заполнить']);
            }
            if ($value !== '') {
                // Дата со временем — словами, как её прочтёт менеджер: «20 октября, 10:00».
                $value = match ($field['type'] ?? '') {
                    'datetime' => Ago::day(Carbon::parse($value), true),
                    'date' => ($field['out'] ?? false) ? Carbon::parse($value)->translatedFormat('j F Y') : $value,
                    default => $value,
                };
                // Платёжка нашей оплаты — подписью в «Историю», не в поля следующего этапа (`Outcome::staffFields`).
                if ($field['out'] ?? false) {
                    $payload['out'][$field['label']] = $value;
                } else {
                    $payload[$field['key']] = $value;
                }
            }
        }
        // «За менеджера» (28.10.2026, владелец: «он мне уже устно подтвердил»): исход менеджера жмёт сотрудник — просьба
        // закрывается его ответом, в «Истории» «за менеджера». «Уже согласился» у «Спросить менеджера» (`then_take`) — наш
        // исход и сразу за менеджера его «Беру в работу» (у гаражной — «Забираю в гараж») одной транзакцией.
        if (count($contacts ?? []) > 1) {
            $payload['contacts'] = $contacts;
        }
        // «Оплата получена» на «Проверке оплаты подбора» (25.12.2026): отмечает только принимающий оплату подбора (`FeeTakers`), и это
        // запись оплаты, а не только шаг — дальше сделка идёт сама (`FeeGate::release`).
        if (FeeTakers::paidExit($exit) && ($feeDeal = $offer->deal()->first()) && FeeGate::holds($feeDeal)) {
            app(TakeFee::class)($feeDeal, $exit, $request->user());

            return back(fallback: "/offers/{$offer->number}")->with('toast', $exit->label);
        }
        if ($approval) {
            abort_unless($request->user()->canEditDeals(), 403);
            $consent = $request->boolean('then_take') && $exit->to?->asksConsent();
            $skipped = $consent && $request->boolean('skip_precheck') ? (bool) $offer->deal()->first()?->needsPrecheck() : false;
            TakeApprovals::ask($offer, $consent ? TakeApproval::CONSENT : TakeApproval::EXIT, $exit, $request->user(),
                $request->string('approval_note')->value(), $consent ? ['payload' => $payload, 'skipped' => $skipped] : []);

            return back(fallback: "/offers/{$offer->number}")->with('toast', 'Попросили '.TakeApprovals::whom().' согласовать');
        }
        $offer = DB::transaction(function () use ($request, $offer, $exit, $take, $payload, $contacts, $publishes) {
            if ($publishes) {
                Exclusive::decideFrom($request, $offer);
            }
            if ($request->input('for') === 'manager') {
                abort_unless($request->user()->canEditDeals(), 403);

                return app(TakeForManager::class)->exit($offer, $exit, $request->user());
            }
            // Подтверждённые контакты — машине: их читают логистика и CRM (`OwnerContacts`). Очистили все — владельца нет.
            if ($contacts !== null) {
                app(UpdateOffer::class)($offer, OwnerContacts::fields($contacts), $request->user(), ['why' => $exit->label]);
                $offer->refresh();
            }
            $skipped = $request->boolean('skip_precheck') && $exit->to?->asksConsent() ? $offer->deal()->first()?->needsPrecheck() : false;
            // «Уже согласился»: наш исход и сразу за менеджера «Беру в работу» (`TakeForManager::consent`).
            if ($request->boolean('then_take') && $exit->to?->asksConsent()) {
                return app(TakeForManager::class)->consent($offer, $exit, $request->user(), $payload, (bool) $skipped);
            }
            $offer = $take($offer, $exit, Actor::Staff, $request->user(), $payload);
            // «Сразу спросить менеджера» без доп. запроса ПТС и осмотра, который он просит (`Deal::needsPrecheck`) — строкой «Истории».
            if ($skipped) {
                $offer->log(OfferEventType::Note, $request->user(), ['text' => 'Сразу спросили менеджера, без доп. запроса ПТС и осмотра']);
            }

            return $offer;
        });
        if ($request->input('for') === 'manager' || $request->boolean('then_take')) {
            TakeForManager::prompt($offer, $request->user());
            Signing::promptLetter($offer, $request->user());

            return back(fallback: "/offers/{$offer->number}")->with('toast', 'За менеджера: «'.($request->boolean('then_take') ? 'Беру в работу' : $exit->label).'»')
                ->with('toast-undo', (bool) StepBack::undoable($offer, $exit->from->workflow->track));
        }

        // Поставщик просит реквизиты, а они полные (10.11.2026; с 18.11.2026 шаг один — «Письмо с реквизитами») — сразу письмо
        // (вопрос перед черновиком, `LetterPrompt`), как после «Принять». Неполные — письмо не открываем: в шаге покупатель.
        $now = $offer->fresh()->stage();
        if (($exit->to?->asks === Asks::Buyer || $exit->to?->isRequisitesStep()) && $now?->isRequisitesStep() && $offer->deal()->first()?->requisitesGap() === null
            && in_array($offer->fresh()->position()?->letterStatus(), ['unsent', null], true) && ($url = $offer->fresh()->vendorLetterUrl($now))) {
            LetterPrompt::ask($request->user(), $offer, $url.'&then=close');
        }
        // Встали на «Запись на подписание» («Договор готов» и пожелание менеджера) — письмо только из редактора (08.12.2026).
        Signing::promptLetter($offer, $request->user());

        // Туда же, откуда нажали: страница сделки, редактор или карточка строки (DetailBack), а не всегда в редактор.
        // Шаг можно отменить — в тосте «Отменить».
        // «Письмо поставщика пришло» — по сути вопрос менеджеру ушёл (18.11.2026): тост — что сделали.
        return back(fallback: "/offers/{$offer->number}")->with('toast', $exit->label === SupplierLetterWait::EXIT ? 'Спросили менеджера' : $exit->label)
            ->with('toast-undo', (bool) StepBack::undoable($offer, $exit->from->workflow->track));
    }

    /** «Запросить реквизиты» (18.11.2026): покупателя нет или у него ничего не внесено — менеджеру снова в чат сделки. */
    public function askBuyer(Request $request, Offer $offer, AskBuyer $ask)
    {
        $deal = $offer->deal()->first();
        abort_unless($deal?->isActive() && $deal->buyer_id, 404);
        DB::transaction(fn () => $ask->nudge($deal, $request->user()));

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Запросили у менеджера');
    }

    /** «Вернуть на этот шаг» у пройденного блока пути: назад — только туда, где предложение уже было. */
    public function place(Request $request, Offer $offer, PlaceOnStage $place)
    {
        $stage = Stage::with('block', 'workflow')->findOrFail($request->validate(['stage_id' => ['required', 'integer']])['stage_id']);
        abort_unless($stage->workflow->vendor_id === $offer->vendor_id, 403);
        // Маршрут гаражной сделки кончился машиной в гараже — назад его ведёт «Отдали по ошибке», не шаг пути.
        abort_if($offer->state === OfferState::Garage, 422);
        $passed = Path::for($offer, $stage->workflow->track)->where('state', Path::DONE)->pluck('block.id')->all();
        abort_unless(in_array($stage->block_id, $passed, true), 422);
        abort_if(Stage::dealLocked($offer, $stage), 422);
        $place($offer, $stage, $request->user(), back: true);

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Снова «'.$stage->block->name.'»');
    }

    /** «Отменить шаг» в текущем шаге пути: назад туда, откуда увёл последний выход (`StepBack`). */
    public function back(Request $request, Offer $offer, StepBack $back)
    {
        $track = Track::from($request->validate(['track' => ['required', 'string']])['track']);
        $undo = StepBack::undoable($offer, $track);
        $back($offer, $track, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', $undo['label'] ? 'Отменено «'.$undo['label'].'»' : 'Снова «'.$undo['to']->name.'»');
    }

    /** «Продлить срок» шага: +1 день, +3 дня или до даты (`ExtendDeadline`). */
    /**
     * Перед черновиком письма шага — вопрос (10.11.2026, начальник): «Написать письмо» (редактор в том же окне), «Без письма —
     * сообщили сами» (`SkipLetter`), «Отмена». Окно писем открывает его вместо редактора (`LetterPrompt::ask`).
     */
    public function letterAsk(Request $request, Offer $offer)
    {
        $to = (string) $request->query('to');
        abort_unless(str_starts_with($to, '/work/mail/new?'), 404);

        return view('admin.offers.letter-ask', ['offer' => $offer, 'to' => $to, 'position' => $offer->position(Track::Sale)]);
    }

    public function letterSkip(Request $request, Offer $offer, SkipLetter $skip)
    {
        // Документы поставщику (Совкомбанк) ответа не ждут — шаг проходит сам (`PassSupplierDocs`).
        $toast = $offer->position(Track::Sale)?->stage?->isSupplierDocs()
            ? 'Без письма: документы отмечены отправленными'
            : 'Без письма: ждём ответа поставщика';
        // «Реквизиты уже отправлены» — засчитать ушедшее письмо, если оно есть (`SkipLetter::sentSince`).
        $credit = $request->boolean('credit');
        $was = $offer->position(Track::Sale)?->stage_id;
        $position = $skip($offer, $request->user(), $credit);
        if ($credit) {
            $toast = isset($position->payload['letter_id'])
                ? 'Засчитано письмо '.\App\Support\Ago::at(\Illuminate\Support\Carbon::parse($position->payload['letter_at']), time: true, words: false)
                : 'Отмечено: реквизиты отправили не письмом';
        }
        // Счёт уже пришёл — шаг прошёл сразу (`SyncSupplierStep`, 11.12.2026): сказать, где сделка, а не «засчитано письмо».
        if ($credit && (int) $position->stage_id !== (int) $was) {
            $toast = 'Счёт поставщика уже пришёл, шаг «'.$position->stage->name.'»';
        }
        if ($request->header('Turbo-Frame') === 'letters-frame') {
            return response()->view('admin.offers.letter-ask-done', ['toast' => $toast]);
        }

        return back(fallback: "/offers/{$offer->number}")->with('toast', $toast);
    }

    /** Письмо поставщику о вывозе — сообщили не письмом (`Logistics\PickupLetters`). */
    public function pickupLetterSkip(Request $request, Offer $offer)
    {
        $kind = $request->validate(['kind' => ['required', 'in:date,act']])['kind'];
        $due = PickupLetters::due($offer);
        // Акта среди документов не узнали (`waitsAct`) — отметить руками можно и так.
        $trip = $due && $due['kind'] === $kind ? $due['transport'] : ($kind === 'act' ? PickupLetters::waitsAct($offer) : null);
        abort_unless((bool) $trip, 409, 'Письмо уже отмечено или не нужно');
        app(MarkPickupLetter::class)($trip, $kind, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Без письма: отмечено');
    }

    /** «Прочитано» у письма поставщика о вывозе в дорожке «Вывоз» (01.12.2026, `Logistics\PickupMail`). */
    public function pickupLetterDone(Request $request, Offer $offer, NoteSupplierLetter $note)
    {
        abort_unless($request->user()->leadsLogistics(), 403);
        $t = $offer->pickup() ?? abort(404);
        $letter = $t->supplier_wrote_message_id;
        $note->settle($t, $request->user());
        // То же письмо на разборе сделки — разобрано вместе с ним (22.12.2026).
        $letter && \App\Offers\ReplyReview::finish(\App\Offers\ReplyReview::where('message_id', $letter), $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Письмо прочитано');
    }

    public function deadline(Request $request, Offer $offer, ExtendDeadline $extend)
    {
        $data = $request->validate(['track' => ['required', Rule::enum(Track::class)], 'days' => ['nullable', 'integer', 'min:1', 'max:60'], 'until' => ['nullable', 'date']]);
        $position = $offer->position(Track::from($data['track'])) ?? abort(404);
        $until = ExtendDeadline::untilFrom($position, $data);
        $extend($position, $until, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Срок до '.Ago::day($until, true));
    }

    /**
     * «Вывезти» и «Кто вывозит» в CRM (17.10.2026): вывоз — задача логистики (`OpenPickup`), исполнителя выбирает админ —
     * логист (регионы), менеджер сделки или наши (`AssignExecutor`); пусто — задача ждёт в логистике «Без исполнителя».
     * Отвечает туда, откуда нажали: редактор, окошко строки.
     */
    public function pickup(Request $request, Offer $offer, OpenPickup $open, AssignExecutor $assign, SetRoute $route)
    {
        // Тумблер «Забирает сам» у менеджера (13.11.2026, `x-logistics.assign-form`): «Кто вывозит» и «Куда везти» тогда скрыты.
        if ($request->boolean('self')) {
            $request->merge(['channel' => Channel::Manager->value]);
        }
        $request->validate(['channel' => ['nullable', Rule::enum(Channel::class)]]);
        $pick = AssignExecutor::fromRequest($request, self: true);
        // Окно «Кто вывозит» — и куда везти, дальность, комментарий (18.10.2026); «Вывезти» без окна их не шлёт. Забирает
        // сам — везёт к себе, точка встаёт сама (`AssignExecutor`).
        $self = $pick && $pick[0] === Channel::Manager;
        $data = $pick && ! $self ? $request->validate(SetRoute::rules(), SetRoute::messages()) : null;
        $by = $request->user();
        $t = DB::transaction(function () use ($offer, $pick, $by, $open, $assign, $route, $data) {
            $t = Transport::openFor($offer) ?? $open($offer, $by, quiet: $pick !== null);
            if (! $pick) {
                return $t;
            }
            $t = $assign($t, $pick[0], $pick[1], $by, $pick[2]);

            return $data === null ? $t : $route($t->fresh(), $data, $by);
        });

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Вывоз: '.($t->carrier() ?? 'ждёт исполнителя'));
    }

    /** «Отменить «шаг»» вывоза из дорожки «Вывоз» — то же, что в логистике (`Logistics\Actions\StepBack`). */
    public function pickupBack(Request $request, Offer $offer, TransportStepBack $back)
    {
        $t = $offer->pickup() ?? abort(404);
        $step = TransportStepBack::last($t);
        $back($t, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Вывоз: отменено «'.(TransportEvent::STEPS[$step] ?? 'шаг').'»');
    }

    /**
     * «Забрал» за менеджера, что забирает сам (30.11.2026, владелец по Sitrak 536849/2026: «как прожать, что вывоз осуществлён») —
     * то же, что его «Забрал» на сайте (`SelfPickup`): машина у него, гараж — в подготовку, шаг сделки проходит сам.
     */
    public function pickupSelf(Request $request, Offer $offer, SelfPickup $self)
    {
        abort_unless($request->user()->canEditDeals(), 403);
        $t = $offer->pickup() ?? abort(404);
        abort_unless($t->isSelfPickup() && $t->executor && ! $t->state->picked(), 409, '«Забрал» уже отмечено или вывоз отменён');
        $self($offer, $t->executor, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', $t->executor->shortName().' забрал ТС')->with('toast-undo', 'transport');
    }

    /** «Уже вывезли» из дорожки «Вывоз» — то же, что в логистике (`Logistics\Actions\Backdate`): ТС уже не у владельца. */
    public function pickupBackdate(Request $request, Offer $offer, Backdate $backdate)
    {
        $t = $offer->pickup() ?? abort(404);
        $backdate($t, $request->validate(Backdate::rules(), Backdate::messages()), $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Отмечена вывезенной')->with('toast-undo', 'transport');
    }

    /** «Вывоз не нужен»: задача в логистике отменена с причиной (уже везут — нельзя). */
    public function dropPickup(Request $request, Offer $offer, CancelTransport $cancel)
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $open = Transport::openFor($offer);
        if ($open?->taken()) {
            throw ValidationException::withMessages(['exit' => 'ТС уже везут: сначала «Привёз» или отмена в логистике']);
        }
        if ($open) {
            $cancel($open, $request->user(), $reason);
        }

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Вывоз отменён');
    }
}
