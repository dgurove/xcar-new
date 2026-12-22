{{-- Кто сейчас действует на шаге пути — строкой дела (`x-route.task-row`), как строки письма и ожидания поставщика (16.11.2026,
     владелец: «глянь, как на других этапах — привести к единству»): значок, что происходит («Ждём менеджера», «Ждём счёт»,
     «Поставщик ответил», «Письмо поставщику не отправлено», «Наш ход»), ниже серым срок или дата; просрочено — красной точкой у
     значка; письмо — нажатием строки. На странице у менеджера и водителя — аватар вместо значка (`named`), в окне менеджер — в шапке.
     told — кто и что ответил, уже сказано письмом над строкой (`x-route.reply-letter inside`, 22.12.2026): строки хода нет, кнопки — есть.
     Слот `acts` — кнопки за менеджера под строкой во всю ширину шага. Под подпунктом «сейчас» в `x-route.path`. --}}
@props(['position', 'offer', 'deal' => null, 'named' => true, 'merged' => false, 'head' => null, 'mark' => null, 'state' => null, 'bare' => false, 'calm' => false, 'one' => false, 'told' => false])
@php
    use App\Support\Ago;
    use App\Workflow\WaitsFor;
    $waits = $position->waitsFor();
    $invoice = $position->awaitsInvoice();
    $letter = $invoice ? null : $position->letterStatus();
    $letters = '/offers/'.$offer->number.'/letters';
    // Письмо поставщику — строка поставщика, даже когда ход наш (не отправлено, ответил).
    $side = match (true) {
        $letter !== null => 'supplier',
        $position->carried(), $invoice, $waits === WaitsFor::Us => 'us',
        $waits === WaitsFor::Manager => 'manager',
        $waits === WaitsFor::Supplier => 'supplier',
        default => null,
    };
    $manager = $side === 'manager' ? $deal?->buyer : null;
    // Менеджер забирает сам, а контакта не видел — ход наш (25.11.2026, `ContactDue`): вместо «Ждём менеджера» — дело «Показать
    // контакты менеджеру» со шторкой (`x-deal.contact-shown`), кнопки за менеджера — под ним, как были.
    // `merged` — в шаге пути есть строка «что видит менеджер» (`x-deal.reply-review line`, 27.11.2026, вариант В2): контакт — в ней.
    // В строке «что видит менеджер» ход тоже наш: «Наш ход», а не «Ждём менеджера» (30.11.2026, `ContactDueTest`).
    // С 04.12.2026 такой шаг — ход наш (`EnterStage`), поэтому и сторона `us`.
    $contactDue = in_array($side, ['manager', 'us'], true) && $deal && auth()->user()?->canEditDeals() && \App\Offers\ContactDue::due($deal);
    $contact = ! $merged && $contactDue;
    $manager = $merged && $contactDue ? null : $manager;
    // Менеджер забирает сам и уже видит контакт — строкой под ходом, над кнопками за него (25.11.2026): поправить и показать ещё.
    $contactSeen = ! $merged && ! $contact && $deal?->isActive() && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals()
        && $deal->buyerPicksUp() && ! $offer->pickedUp();
    $timer = fn (string $mode, $at) => '<span class="nums" data-controller="timer" data-timer-'.$mode.'-value="'.$at->toIso8601String().'" data-timer-coarse-value="true"'.($mode === 'until' ? ' data-timer-done-value="-" data-timer-word-value=""' : '').'></span>';
    $overdue = $position->isOverdue();
    $since = $position->block_entered_at ?? $position->entered_at;
    // Шаг оплаты со счётом — сколько должен и срок счёта (`DealDebt`), как в «Оплате» и строке «Ждём менеджера».
    $debt = $side === 'manager' && $deal && $position->stage->isPayStep() ? \App\Billing\DealDebt::of($deal) : null;
    $debt = $debt && ! $debt->paid() ? $debt : null;
    // Шаг оплаты поставщику по его счёту («страховой напрямую», ДКП, 16.11.2026, владелец по Mazda 2610152114: «Менеджер должен
    // 98 000» — это наш счёт подбора, а шаг — про 1 632 000 страховой): строкой — кому и сколько платит менеджер.
    $toSupplier = $side === 'manager' && $deal && $deal->paysSupplierOn($position->stage)
        ? 'Менеджер платит '.($offer->vendor?->name ?? 'поставщику').' '.\App\Support\Money::rub((int) $deal->supplierPayment()) : null;
    $debt = $toSupplier ? null : $debt;
    // Спросили менеджера и он молчит (10.11.2026, начальник по Volvo 01527: «он пока не ответил — почему это нигде не видно») —
    // только у вопроса «Берёте в работу?»: «Заберите автомобиль» — дело, а не вопрос, там «ждём 7 д · до 05.11».
    $asked = $manager && ! $debt && ! $position->carried() && $position->stage->asksConsent()
        ? \App\Workflow\Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->latest('id')->first()
        : null;
    $asked = $asked && $asked->created_at >= $position->entered_at->copy()->subMinute() ? $asked : null;
    // Везёт наша логистика (10.11.2026, владелец: «„везёт логистика“ — непонятно, что это значит»): кто везёт — водитель или логист
    // с аватаром, состояние — что с вывозом его словами.
    $trip = $position->carried() ? \App\Logistics\Transport::openFor($offer) : null;
    $driver = $trip?->executor ?? $trip?->logist;
    $tripState = match (true) {
        ! $trip => 'вывоз не заведён',
        $trip->state === \App\Logistics\TransportState::New => 'водителя ещё не назначили',
        $trip->state === \App\Logistics\TransportState::Logist => 'ищет водителя',
        $trip->taken() => 'забрал, везёт '.mb_strtolower(mb_substr((string) $trip->routeLabel(), 0, 1)).mb_substr((string) $trip->routeLabel(), 1),
        $trip->awaitsDocs() => 'ждёт документы',
        (bool) $trip->pickup_at => 'заберёт '.$trip->pickupDay('d.m'),
        default => 'договаривается с владельцем',
    };
    // Одним видом — строкой дела (16.11.2026, владелец: «глянь, как на других этапах — привести к единству»; за образец — вариант А
    // «Ждём счёт / 2д 17ч»): значок, что происходит, ниже серым срок; просрочено — красной точкой у значка, не цветом текста;
    // нажимается — открывает письмо. [значок, заголовок, вторая строка (html), просрочено, адрес письма]
    $sinceHtml = fn ($at) => $at ? $timer('since', $at) : null;
    $askText = $side === 'manager' && $deal ? \App\Workflow\Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->latest('id')->value('title') : null;
    $late = fn () => $position->deadline_at ? '<span class="whitespace-nowrap">просрочено '.$timer('since', $position->deadline_at).'</span>' : null;
    // Приём подтверждений (11.12.2026, владелец по VW 2610162184: после отказа менеджера «Ждём менеджера» — «мы уже менеджера точно не
    // ждём»): не ход менеджера, а показ — «Опубликовано (повторно) до 18.12 17:00», справа сколько осталось; строки менеджера нет.
    $intakeEnd = $position->stage->offer_state === \App\Offers\OfferState::Open ? ($position->deadline_at ?? $offer->bids_close_at) : null;
    $intakeAgain = $intakeEnd && $offer->events()->where('type', \App\Offers\OfferEventType::StateChanged)->where('payload->to', 'open')->count() > 1;
    // Что ждём от поставщика — по выходам этапа (`SupplierWait`): письмо ушло или ждём его без нашего письма.
    $what = $side === 'supplier' && ($letter === 'sent' || $letter === null) ? \App\Workflow\SupplierWait::what($position->stage) : null;
    $waitLetter = $letter === 'sent' && empty($position->payload['letter_by_hand']) ? $letters.(isset($position->payload['letter_id']) ? '?at='.$position->payload['letter_id'] : '') : null;
    // Секцией шага (01.12.2026, владелец выбрал макет «шаг одним языком»): подзаголовок — что ждём, значок за ним, справа срок; ниже
    // строка — кто (менеджер с аватаром, поставщик логотипом, водитель), под именем — что просили или сколько платит.
    // [значок секции, подзаголовок, справа (html), просрочено, адрес письма, строка [кто, имя, под именем (html)] или null]
    $user = $deal?->buyer;
    $vendorRow = $offer->vendor ? ['vendor' => $offer->vendor, 'name' => $offer->vendor->name, 'sub' => null] : null;
    $managerRow = fn (?string $under = null) => $user ? ['user' => $user, 'name' => $user->name, 'sub' => $under] : null;
    $debtWord = $debt ? 'должен '.$debt->amount().($debt->word() ? ', '.$debt->word() : '') : null;
    // «Ждём оплату» — строкой тот, кто платит по счёту, а не менеджер (04.12.2026, владелец: «это не Роман должен, а покупатель его»):
    // плательщик — менеджер — его строка с аватаром; покупатель — его имя; платят двое (подбор менеджер, ТС покупатель) — две строки.
    $payerRows = $debt && ! $toSupplier ? \App\Billing\DealDebt::byPayer($deal)->map(function ($p) use ($user) {
        [$party, $d] = $p;
        $under = e($d->amount().($d->word() ? ', '.$d->word() : ''));

        return $user && $party && $party->id === $user->party_id
            ? ['user' => $user, 'name' => $user->name, 'sub' => $under]
            : ['icon' => 'person', 'name' => $party?->title() ?? 'Покупатель', 'sub' => $under];
    })->all() : [];
    [$mk, $title, $sub, $danger, $open, $row] = match (true) {
        $letter === 'unsent' => ['need', 'Письмо поставщику не отправлено', null, $overdue, null, $vendorRow],
        $letter === 'failed' => ['need', 'Письмо поставщику не ушло', null, true, null, $vendorRow],
        $letter === 'bounced' => ['need', 'Письмо поставщику не доставлено', null, true, null, $vendorRow],
        // Письмо о покупке не нужно — переписка с поставщиком была до сделки (07.12.2026): строка поставщика, ход наш.
        $letter === 'talked' => ['check', 'Письмо о покупке не нужно', e('переписка с '.(\App\Offers\InterestLetter::skipped($position)['at']?->copy()->timezone('Europe/Moscow')->format('d.m') ?? '…')), false,
            $letters.(($id = \App\Offers\InterestLetter::skipped($position)['id'] ?? null) ? '?at='.$id : ''), $vendorRow],
        $letter === 'replied' => ['check', 'Поставщик ответил', Ago::html($position->replyAt(), true, words: false), false, $letters, $vendorRow],
        (bool) $what => ['wait', 'Ждём '.$what, $sinceHtml($letter === 'sent' ? $position->letterAt() : $since), $overdue, $waitLetter, $vendorRow],
        // Чего не хватает словом (07.12.2026, владелец по 819056): вознаграждение не назначено — сначала оно; счёт есть — не отправлен.
        // Не отправлена только ссылка на оплату подбора — ссылкой, а не счётом (08.12.2026, владелец: «почему „Счётом“, если это ссылка»;
        // как `DealDebt`: не документ — ссылка).
        $invoice => ['need', match ($position->gap()) { 'commission' => 'Вознаграждение не назначено',
            'send' => $deal && ($unsent = \App\Billing\PayOffer::unsent($deal))->isNotEmpty() && $unsent->every(fn ($i) => ! $i->isDocument()) ? 'Ссылка на оплату не отправлена' : 'Счёт не отправлен',
            default => 'Счёт не выставлен' }, $overdue ? $late() : null, $overdue, null, null],
        $position->carried() => ['wait', 'Ждём вывоз', null, false, null, ['user' => $driver, 'icon' => 'logistics', 'name' => $driver?->name ?? 'Водитель не назначен', 'sub' => e($tripState)]],
        (bool) $toSupplier => ['wait', 'Ждём оплату', $sinceHtml($since), $overdue, null, $managerRow('платит '.e(($offer->vendor?->name ?? 'поставщику').' '.\App\Support\Money::rub((int) $deal->supplierPayment())))],
        (bool) $debt => ['wait', 'Ждём оплату', $sinceHtml($since), $debt->late(), null, $payerRows[0] ?? $managerRow(e($debtWord))],
        (bool) $asked => ['wait', 'Ждём ответ менеджера', $sinceHtml($asked->created_at), $overdue, null, $managerRow()],
        $merged && $contactDue => ['us', 'Наш ход', $sinceHtml($since), $overdue, null, null],
        // Приём кончился (ждут подтверждения или часы ещё не закрыли) — «Приём закрыт 18.12 17:00», без красного: никто не опоздал.
        (bool) $intakeEnd => $intakeEnd->isPast()
            ? ['check', 'Приём закрыт '.\App\Support\Ago::at($intakeEnd, true, words: false), null, false, null, null]
            : ['wait', ($intakeAgain ? 'Опубликовано повторно до ' : 'Опубликовано до ').\App\Support\Ago::at($intakeEnd, true, words: false), 'осталось '.$timer('until', $intakeEnd), false, null, null],
        // Что именно у него просили (01.12.2026): просьба шага — под именем.
        $side === 'manager' => ['wait', 'Ждём менеджера', $sinceHtml($since), $overdue, null, $managerRow($askText ? e($askText) : null)],
        // Наша оплата поставщику — секундомер с прихода денег, без срока и красного (04.12.2026, владелец: «не таймер, а секундомер —
        // сколько прошло с момента оплаты»; `Stage::deadlineFrom`).
        $side === 'us' && $position->stage->paysOut() => ['us', 'Наш ход', 'с оплаты '.$timer('since', $deal?->paid_in_at ?? $since), false, null, null],
        $side === 'us' => ['us', 'Наш ход', $position->deadline_at ? ($overdue ? $late() : 'осталось '.$timer('until', $position->deadline_at)) : null, $overdue, null, null],
        default => ['wait', 'Ждём', $sinceHtml($since), $overdue, null, null],
    };
    // Менеджер отложил вопрос («Напомнить через…», `RemindAsks`, 19.11.2026) — сотруднику видно, когда ему напомним.
    $remindAt = $side === 'manager' && $deal ? (\App\Offers\ExtraAsk::holding($deal)?->remind_at ?? $deal->openRequirement?->remind_at) : null;
    if ($remindAt?->isFuture() && $row) {
        $row['sub'] = trim(($row['sub'] ?? '').(($row['sub'] ?? '') !== '' ? ', ' : '').'напомним '.e(\App\Workflow\Actions\RemindAsks::when($remindAt)));
    }
    // Шаг сам говорит, чего ждёт (подписанный договор — `x-route.path`): свой подзаголовок, значок и время, строки — слотом `rows`.
    // Ждём от поставщика — одной строкой «Ждём договор от АльфаСтрахование» (01.12.2026, владелец выбрал вариант А: строка
    // поставщика крупным значком под подзаголовком «очень странно выглядела»); письмо — нажатием имени.
    if ($what && $head === null && ($row['vendor'] ?? null) && empty($row['sub'])) {
        // Без логотипа (01.12.2026, вариант 2 владельца: главная строка шага крупно, «Ждём договор от АльфаСтрахование»).
        $who = e($row['name']);
        $who = $open ? '<button type="button" class="step-check-who" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="'.e($open).'">'.$who.'</button>'
            : '<span class="step-check-who">'.$who.'</span>';
        $head = new \Illuminate\Support\HtmlString(e($title).' от '.$who);
        $row = null;
    }
    $title = $head ?? $title;
    $mk = $mark ?? $mk;
    $sub = $state ?? $sub;
    // Свой срок у строки (`calm`: ждём согласования «Беру в работу», 07.12.2026) — просрочка шага её не красит.
    $danger = $calm ? false : $danger;
    $row = $bare ? null : $row;
    // `one` — ход менеджера одной строкой: аватар, имя, под ним «ждём 3д» (14.12.2026, шаг «Подписание» с карточкой встречи, вариант Б
    // владельца: «Ждём менеджера» секцией и «Подписание договора 16.12 14:00» под именем повторяли карточку).
    $oneRow = $one && $side === 'manager' && $row && ! $contact && $head === null;
    if ($oneRow) {
        $waitWords = 'ждём'.($sub ? ' '.$sub : '').($remindAt?->isFuture() ? ', напомним '.e(\App\Workflow\Actions\RemindAsks::when($remindAt)) : '');
        $row['sub'] = $danger ? '<span class="text-danger">'.$waitWords.'</span>' : $waitWords;
    }
    $hasActs = isset($acts) && $acts->hasActualContent();
    $hasRows = isset($rows) && $rows->hasActualContent();
    $turnShown = ! (! $named && $trip && $trip->state !== \App\Logistics\TransportState::Delivered) && ! $contact && ! $told && ($side || $what);
@endphp
@php
    // Письмо поставщика строкой шага — второй строкой что с ним сделать по задаче «Разобрать ответ» (14.12.2026): «Показать
    // менеджеру», «Прочитать», «Ответить»; блока задач над ходом больше нет.
    if ($row && ($row['vendor'] ?? null) && empty($row['sub']) && auth()->user()?->canEditDeals()
        && ($replyTask = \App\Tasks\Task::openOnCar($offer->id)->firstWhere('kind', \App\Tasks\Kind::Reply))) {
        $row['sub'] = e(\App\Http\Tasks\TaskController::short($replyTask) ?: $replyTask->title);
    }
@endphp
@unless (! $named && $trip && $trip->state !== \App\Logistics\TransportState::Delivered)
    {{-- Окно: шаг везёт наша логистика — рейс со всем, что о нём, в дорожке «Вывоз» рядом; второй раз не пишем (12.11.2026). --}}
    @if ($contact)
        <div class="step-checks" {{ $attributes }}>
            <x-route.step-check lead mark="us" label="Наш ход" :state="$sinceHtml($since) ? new \Illuminate\Support\HtmlString($sinceHtml($since)) : null" :tone="$overdue ? 'late' : null">
                <x-deal.contact-shown :deal="$deal" as="task"/>
            </x-route.step-check>
        </div>
    @elseif ($oneRow)
        <div class="step-checks" {{ $attributes }}>
            <x-route.task-row icon="person" :avatar="$row['user'] ?? null" static>
                {{ $row['name'] }}
                <x-slot:sub>{!! $row['sub'] !!}</x-slot:sub>
            </x-route.task-row>
            @if ($contactSeen)<x-deal.contact-shown :deal="$deal" as="task"/>@endif
            @if ($hasRows){{ $rows }}@endif
        </div>
    @elseif (! $told && ($side || $what))
        <div class="step-checks" {{ $attributes }}>
            <x-route.step-check lead :mark="$mk" :label="$title" :state="$sub ? new \Illuminate\Support\HtmlString($sub) : null" :tone="$danger ? 'late' : null">
                @if ($row)
                    <x-route.task-row :icon="$row['icon'] ?? 'person'" :avatar="$row['user'] ?? null" :vendor="$row['vendor'] ?? null" :emit="$open" :static="! $open">
                        {{ $row['name'] }}
                        @if ($row['sub'] ?? null)
                            <x-slot:sub>{!! $row['sub'] !!}</x-slot:sub>
                        @endif
                    </x-route.task-row>
                @endif
                @if ($row && $title === 'Ждём оплату')
                    @foreach (array_slice($payerRows, 1) as $more)
                        <x-route.task-row :icon="$more['icon'] ?? 'person'" :avatar="$more['user'] ?? null" static>
                            {{ $more['name'] }}
                            <x-slot:sub>{!! $more['sub'] !!}</x-slot:sub>
                        </x-route.task-row>
                    @endforeach
                @endif
                @if ($contactSeen)<x-deal.contact-shown :deal="$deal" as="task"/>@endif
                @if ($hasRows){{ $rows }}@endif
            </x-route.step-check>
        </div>
    @endif
@endunless
@if ($contactSeen && ! $turnShown)
    <x-deal.contact-shown :deal="$deal" as="task"/>
@endif
@if ($hasActs)
    <div class="step-acts step-acts--stack mt-3">{{ $acts }}</div>
@endif
