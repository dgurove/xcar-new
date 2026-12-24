{{-- Шаг «Дополнительная просьба» в пути сделки (18.11.2026, владелец по Z691/046/13570/26: «пока активна доп. просьба, ход сделки
     замораживается — временно этап не „Подтверждение покупки“, а „Дополнительная просьба“»; `Offers\ExtraAsk`). Встаёт на место
     текущего этапа, этап ждёт следом серым без кнопок — как «Переоценка». Строкой — что попросили и письмо; ниже только то, что
     делать сейчас: ждём поставщика («Ответили не письмом» в «⋯»), «Показать менеджеру» и «Вопрос не решён» (ответ пустой —
     «отсутствую на рабочем месте»), менеджер решает — его кнопки за него. Осмотр до «Беру в работу» и после — один модуль (владелец),
     разница — подписи кнопок (`ExtraAsk::labels`). Сделанное — серой строкой, что впереди — «Потом: …».
     Менеджер сам попросил «Доп. запрос…» (27.11.2026, `Offers\ExtraWant`, вариант 4б по макетам): шаг «Доп. запрос менеджера» — что
     отметил, кто и когда, его комментарий; «Написать доп. запрос» — окно письма с его галками, «Не запрашивать…» — ему в чат почему. --}}
{{-- now, tasks — задача машины (22.12.2026, `Workflow\Now`): срок с исполнителями у шага и «⋯» с передачей. --}}
@props(['ask', 'deal', 'now' => null, 'tasks' => []])
@php
    use App\Offers\ExtraAsk;
    use App\Support\Ago;
    $offer = $deal->offer;
    $n = $offer->number;
    $phase = $ask->phase();
    $buyer = $deal->buyer;
    $labels = ExtraAsk::labels($deal);
    $menu = 'extra-more-'.$ask->id;
    $letters = fn (?int $id) => '/offers/'.$n.'/letters'.($id ? '?at='.$id : '');
    $pending = \App\Offers\ReplyReview::pending()->where('deal_id', $deal->id)->exists();
    // Ждёт письмо о покупке (`ExtraWant::stageLetter`): просьба менеджера уходит им же, а ушла раньше отдельно — письмо шага дослать.
    $stageLetter = \App\Offers\ExtraWant::stageLetter($offer);
    $later = array_values(array_filter([
        $phase === ExtraAsk::WANTED ? 'ответ поставщика' : null,
        $ask->asks_manager && in_array($phase, [ExtraAsk::WANTED, ExtraAsk::SUPPLIER], true) ? 'показать ответ менеджеру' : null,
        $ask->asks_manager && $phase !== ExtraAsk::MANAGER ? (in_array($phase, [ExtraAsk::WANTED, ExtraAsk::SUPPLIER], true) ? 'его решение' : 'решение менеджера') : null,
    ]));
@endphp
@php $mine = $now && $now->task->kind === \App\Tasks\Kind::Extra; @endphp
<div class="step step--current" @if ($mine) data-now="{{ $now->todo }}" @endif>
    <span class="step-dot"></span>
    <div class="step-body">
        <div class="step-head !flex-nowrap !items-start">
            <span class="step-title min-w-0 flex-1">{{ $phase === ExtraAsk::WANTED ? 'Доп. запрос менеджера' : 'Дополнительная просьба' }}</span>
            @if ($mine)<x-task.owner :tasks="[$now->task]"/>@endif
            @if ($mine || $phase !== ExtraAsk::WANTED)
            <x-ui.more :id="$menu" class="ml-auto mt-0.5 shrink-0">
                @if ($mine)<x-task.menu :tasks="$tasks" :offer="$offer"/>@endif
                @if ($phase !== ExtraAsk::WANTED)<div class="menu-group">
                    @if ($ask->message_id)
                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $letters($ask->message_id) }}"><x-ui.icon name="mail" class="size-4"/>Письмо с просьбой</button>
                    @endif
                    @if ($phase === ExtraAsk::SUPPLIER)
                        {{-- Шторкой с «Что ответили» (24.11.2026): иначе потом не узнать, что сказали по телефону. --}}
                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="extra-phone-{{ $ask->id }}:open"><x-ui.icon name="phone" class="size-5"/>Ответили не письмом</button>
                    @else
                        <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/reopen" class="contents">@csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="undo" class="size-5"/>Вопрос не решён</button></form>
                    @endif
                </div>@endif
            </x-ui.more>
            @endif
        </div>
        @if ($phase === ExtraAsk::SUPPLIER)
            <div class="contents" data-controller="sheet" data-action="extra-phone-{{ $ask->id }}:open@window->sheet#open">
                <x-ui.sheet :id="'extra-phone-'.$ask->id" title="Ответили не письмом">
                    <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/phone" class="flex flex-col gap-4">
                        @csrf
                        <div class="fields"><x-ui.field name="phone_answer" :id="'extra-phone-answer-'.$ask->id" label="Что ответили" type="textarea"/></div>
                        <x-ui.sheet-foot>Ответили</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endif

        @if ($phase === ExtraAsk::WANTED)
            {{-- Что он отметил — главной строкой, ниже кто и когда, его комментарий; дальше — письмо с его галками или «Не запрашивать…». --}}
            @php $wanter = $ask->wanter; @endphp
            <p class="reprice-line">{{ \App\Offers\ExtraWant::words($ask) }}</p>
            @if ($wanter)
                <div class="step-who">
                    <x-ui.avatar :user="$wanter" :size="32"/>
                    <div class="min-w-0">
                        <div class="truncate">{{ $wanter->shortName() }}</div>
                        <x-ui.state tone="plain" class="nums">просит с {{ Ago::at($ask->asked_at, true, words: false) }}</x-ui.state>
                    </div>
                </div>
            @endif
            @if ($ask->comment)<p class="reprice-decided">«{{ $ask->comment }}»</p>@endif
            <div class="reprice-acts">
                <x-mail.window-button :url="\App\Offers\ExtraWant::letterUrl($ask, $offer)" :label="$stageLetter ? 'Написать поставщику' : 'Написать доп. запрос'" icon="mail" class="btn-s btn-accent"/>
                {{-- «Уже написали» (24.12.2026): после просьбы поставщику ушло обычное письмо — засчитать его, а не слать второе. --}}
                @if ($wroteLetter = \App\Offers\ExtraWant::letterSince($ask))
                    <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/credit" class="contents" data-turbo-confirm="Засчитать письмо {{ Ago::at($wroteLetter->sent_at ?? $wroteLetter->date_at, time: true, words: false) }}?" data-turbo-confirm-text="{{ \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', $wroteLetter->replyText())), 140) }}" data-turbo-confirm-label="Засчитать">@csrf<x-ui.button size="sm" variant="secondary">Уже написали</x-ui.button></form>
                @endif
                <div class="contents" data-controller="sheet">
                    <x-ui.button size="sm" variant="secondary" type="button" data-action="sheet#open" aria-controls="extra-skip-{{ $ask->id }}">Не запрашивать…</x-ui.button>
                    <x-ui.sheet :id="'extra-skip-'.$ask->id" title="Не запрашивать">
                        <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/skip" class="flex flex-col gap-4">
                            @csrf
                            <div class="fields"><x-ui.field name="skip_text" :id="'extra-skip-text-'.$ask->id" label="Что ответить менеджеру" type="textarea" placeholder="ПТС уже есть в документах"/></div>
                            <x-ui.sheet-foot>Не запрашивать</x-ui.sheet-foot>
                        </form>
                    </x-ui.sheet>
                </div>
            </div>
        @else
        {{-- Что попросили — главной строкой; под ней серым письмо, ответ и сколько ждём — одним рядом. --}}
        <p class="reprice-line">{{ \Illuminate\Support\Str::ucfirst($ask->phrase()) }}</p>
        <p class="reprice-meta nums">
            @if ($ask->message_id)
                <button type="button" class="reprice-letter" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $letters($ask->message_id) }}">письмо {{ Ago::html($ask->asked_at, words: false) }} <x-ui.icon name="next" class="chev-inline size-[.75em]"/></button>
            @else
                <span>просьба {{ Ago::html($ask->asked_at, words: false) }}</span>
            @endif
            @if ($phase === ExtraAsk::SUPPLIER)
                <span>ждём ответа {{ Ago::since($ask->since_at, hours: true) }}</span>
            @elseif ($phase === ExtraAsk::MANAGER && $ask->answer_message_id)
                <button type="button" class="reprice-letter" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $letters($ask->answer_message_id) }}">ответ {{ Ago::html($ask->answered_at, words: false) }} <x-ui.icon name="next" class="chev-inline size-[.75em]"/></button>
            @elseif ($phase === ExtraAsk::MANAGER)
                <span>ответили не письмом {{ Ago::html($ask->answered_at, words: false) }}</span>
            @endif
        </p>

        {{-- Что ответили не письмом (24.11.2026, `phone_answer`) — тёмной строкой под просьбой. --}}
        @if ($ask->phone_answer && $ask->answered_at && ! $ask->answer_message_id)
            <p class="reprice-decided">Ответили: {{ $ask->phone_answer }}</p>
        @endif
        @endif

        {{-- Доп. запрос ушёл отдельным письмом, а письмо шага («Выражаем интерес…») — нет (30.11.2026, Beiben Z691/046/08214/26):
             иначе шаг за просьбой не виден до её решения. --}}
        @if ($phase !== ExtraAsk::WANTED && $stageLetter && ($stageUrl = $offer->vendorLetterUrl($stageLetter)))
            <p class="reprice-done">{{ $stageLetter->name }}: письмо не отправлено</p>
            <div class="reprice-acts">
                <x-mail.window-button :url="$stageUrl" label="Написать поставщику" icon="send" class="btn-s btn-accent"/>
            </div>
        @endif

        {{-- Что делать сейчас: ответ пришёл — письмо строкой «Показать менеджеру?» и «Вопрос не решён»; показали — менеджер решает. --}}
        @if ($phase === ExtraAsk::SHOW)
            @if ($pending)
                <x-deal.reply-review :deal="$deal" line :manual="false"/>
            @elseif (! $ask->answer_message_id)
                <p class="reprice-done nums">Ответили не письмом, {{ Ago::html($ask->answered_at, words: false) }}</p>
            @endif
            {{-- «Вопрос решён» (25.11.2026, владелец: «прислали ПТС — где „Вопрос решён“, а не только „не решён“»): окно «Что видит
                 менеджер» из ответа — его файлы отмечены, текст в сообщении; показали — решает менеджер (`SettleExtraAsk::shown`). --}}
            <div class="reprice-acts">
                @php $answer = $ask->answer_message_id ? \App\Mail\Message::find($ask->answer_message_id) : null; @endphp
                <x-deal.manager-view :deal="$deal" :id="'extra-solved-'.$ask->id" :letter="$answer">
                    <x-ui.button size="sm" type="button" data-action="sheet#open">Вопрос решён</x-ui.button>
                </x-deal.manager-view>
                <form method="post" action="/offers/{{ $n }}/extra-asks/{{ $ask->id }}/reopen" class="contents">@csrf<x-ui.button size="sm" variant="secondary">Вопрос не решён</x-ui.button></form>
            </div>
        @endif
        {{-- Решает менеджер или ждём поставщика, а пришло ещё письмо (25.11.2026, Wielton 2610152180: ПТС показан, потом Альфа прислала
             счёт — в «Сделках» «Прочитать ответ поставщика», а в шаге нажать было некуда): «Счёт от … / Показать менеджеру?» и «Менеджер
             видит …» — те же строки, что в шаге пути (`x-deal.reply-review line`). Пока решает менеджер — «Менеджер видит» всегда. --}}
        @if ($phase === ExtraAsk::MANAGER || ($phase === ExtraAsk::SUPPLIER && $pending))
            <x-deal.reply-review :deal="$deal" line :manual="false"/>
        @endif
        @if ($phase === ExtraAsk::MANAGER && $buyer)
            <div class="step-who">
                <x-ui.avatar :user="$buyer" :size="32"/>
                <div class="min-w-0">
                    <div class="truncate">{{ $buyer->shortName() }}</div>
                    <x-ui.state tone="plain" class="nums">решает с {{ Ago::at($ask->shown_at, true, words: false) }}</x-ui.state>
                </div>
                {{-- За него — двумя кнопками в ряд, как «Согласен / Отказался» переоценки. --}}
                <div class="step-who-acts">
                    {{-- «Берёт» за него сразу — админ; модератор у менеджера с `staff_takes` (Сахиб) — с «Вы уверены?»; остальные модераторы —
                         шторкой «Согласовать с Андреем» (07.12.2026, `Offers\TakeApprovals`). Ждём согласования — кнопки нет. --}}
                    @php $approvalOpen = \App\Offers\TakeApprovals::open($deal); @endphp
                    @if ($approvalOpen)
                    @elseif (auth()->user()?->takesForManager($buyer))
                        <form method="post" action="/offers/{{ $n }}/extra-asks/decide" @if (auth()->user()->takesForWarned($buyer)) {{ \App\Offers\Warnings::html(\App\Offers\Warnings::takeFor($buyer), 'Да, беру в работу') }} @else data-turbo-confirm="За менеджера: «{{ $labels['take'] }}»?" data-turbo-confirm-label="Да" @endif>
                            @csrf<input type="hidden" name="decision" value="take"><x-ui.button size="sm" variant="secondary">Берёт</x-ui.button>
                        </form>
                    @elseif (auth()->user()?->canEditDeals())
                        <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="take-approval-{{ $deal->id }}:open" data-emit-url-param="/offers/{{ $n }}/extra-asks/decide" data-emit-label-param="{{ $labels['take'] }}" data-emit-fields-param="decision=take">Берёт</button>
                    @endif
                    <form method="post" action="/offers/{{ $n }}/extra-asks/decide" data-turbo-confirm="За менеджера: «{{ $labels['drop'] }}»?" data-turbo-confirm-text="Сделка отменится, ТС вернётся в продажу" data-turbo-confirm-label="Отменить сделку">
                        @csrf<input type="hidden" name="decision" value="drop"><x-ui.button size="sm" variant="secondary" class="text-danger">Не берёт</x-ui.button>
                    </form>
                </div>
            </div>
        @endif

        {{-- Решает менеджер — заморозка доступа и отсюда (01.12.2026, `Offers\Debts`): этап маршрута сейчас впереди, без кнопок. --}}
        @if ($phase === ExtraAsk::MANAGER)
            <x-deal.freeze :deal="$deal" class="mt-2"/>
        @endif

        @if ($later)
            <p class="reprice-later">Потом: {{ implode(', ', $later) }}</p>
        @endif
    </div>
</div>
