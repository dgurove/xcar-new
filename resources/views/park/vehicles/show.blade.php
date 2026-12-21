{{-- Дело ТС одной страницей: шапка чипами, прошедшие фазы строками с раскрытием, текущая заявка — одна форма
     (поля ТС + этап), справа на ПК факты (фото, бумаги, документы, деньги, история). Плашка — глагол этапа и «⋯».
     Письма — блоком над таймлайном (letters-card) и окном (x-mail.window); после приёма и выдачи окно открыто с черновиком вендору.
     07.10.2026: поля строками (.fields), кнопка .sheet-foot. --}}
@php
    use App\Park\{RequestType, RequestState, VehicleState, PhotoStage};
    use App\Park\Actions\{UndoIntake, UndoRelease, UnwindVehicle};
    use App\Support\{Money, Surface};
    $state = $vehicle->state;
    // Деньги дела (счета, начисления, долг, ставка) — управляющему и администратору, не приёмщику (`User::parkMoney`).
    $money = auth()->user()->parkMoney();
    // Принять, выдать, «Покупатель» — и приёмщику (`User::parkHandles`, 27.10.2026).
    $handles = auth()->user()->parkHandles();
    $open = $req !== null;
    $cur = App\Park\Timeline::current($steps);
    // Машина заведена — данные сводкой под фото (`x-car.summary`), правка шторкой; без марки и модели — полями слева.
    $carAside = $vehicle->brand_id && $vehicle->model_id;
    // Перевозка в логистике (10.10.2026) — строкой шапки: ход, кто везёт, прибытие. Ссылка — тому, кому логистика открыта.
    $transport = \App\Logistics\Transport::openFor($vehicle);
    $transportLine = $transport ? implode(', ', array_filter([$transport->next(), $transport->carrier(), $transport->destinationLabel()])) : null;
@endphp
<x-ui.shell :title="$vehicle->titleWithYear()" copy-title cache="no-cache">
    {{-- Шапка — дверью шелла, как страница машины CRM (20.12.2026, владелец: «в CRM одни стили, в park другие… к единым дверям»;
         до того своя сетка `park-head`): «‹» по `Nav::backFor`, значок типа, название, госномер и ключи (`badge`), «Поделиться»
         круглой кнопкой справа (`actions`), под названием ряд капсул `.car-head` — коды, тревоги, продажа. «⋯» — плашкой действий
         справа снизу, как «Сделка» CRM. Карточка срока и строки выдачи — верхом правой колонки, на телефоне сразу под шапкой. --}}
    @php
        $shares = auth()->user()->sharesPark() && $vehicle->photos()->isNotEmpty();
    @endphp
    <x-slot:lead><x-ui.cat-icon :category="$vehicle->category"/></x-slot:lead>
    <x-slot:badge><x-car.title-marks :plate="$vehicle->plate" :keys="$vehicle->keys_count" keys-label :vehicle="$vehicle"/></x-slot:badge>
    @if ($shares)
        <x-slot:actions class="!w-auto ml-auto max-md:!order-1"><x-ui.share :subject="\App\Offers\Share\Subject::vehicle($vehicle)" icon/></x-slot:actions>
    @endif
    <x-slot:sub class="car-head flex flex-wrap items-center gap-1.5">
        <x-car.codes :vendor-id="$vehicle->vendor?->id" :ref="$vehicle->ref" :vin="$vehicle->vin" pill><x-park.alerts :vehicle="$vehicle" :skip="[\App\Park\Alerts::DOCS, 'Город не определён']" :place="false" pill/></x-car.codes>
        <x-park.sale :vehicle="$vehicle"/>
    </x-slot:sub>
    @php ob_start(); @endphp
        @php
                    // Выдача по сделке XCAR (18.10.2026): получателя решает менеджер в сделке — здесь не правится; сделка идёт, а
                    // забирать ещё нельзя — словом, чтобы парковка знала, что машину ждёт наш покупатель.
                    $dealPass = $vehicle->dealPass();
                    $saleDeal = ! $vehicle->sold_at && in_array($vehicle->state, [\App\Park\VehicleState::Stored, \App\Park\VehicleState::Expected], true) ? $vehicle->offer?->deal : null;
                @endphp
                <x-park.city-pick :vehicle="$vehicle"/>
                @if ($saleDeal)
                    {{-- «Идёт сделка» — пилюлей продажи рядом (админу CRM); здесь — что это значит для выдачи. --}}
                    <p class="text-sm text-ink-muted">Выдача по сделке XCAR, когда по ней разрешат забирать</p>
                @endif
                {{-- «На выдачу с …, кто заберёт» — только пока ТС ещё у нас (09.11.2026, владелец: «зачем спрашиваем, кто заберёт,
                     если уже выдано»); выданной — кто забрал, словом. --}}
                @if ($vehicle->sold_at && ! $vehicle->state->isFinal())
                    <p class="text-sm">
                        <span class="nums text-urgent">На выдачу с {{ \App\Support\Ago::html($vehicle->sold_at, words: false) }}</span>@if ($vehicle->pickup_name || $handles)<span class="text-ink-muted">, </span>@endif
                        {{-- Одной строкой разметки: перевод строки между кусками давал пробел перед запятой («кто заберёт , забор»). «Не забирают N д» — меткой в ряду кодов. --}}
                        @if ($dealPass)<span>заберёт {{ $vehicle->pickup_name }}, по сделке XCAR</span>@elseif ($handles)<button type="button" class="underline decoration-dotted decoration-ink-dim underline-offset-4" data-controller="emit" data-action="emit#send" data-emit-event-param="sold:open">{{ $vehicle->pickup_name ? 'заберёт '.$vehicle->pickup_name : 'кто заберёт' }}</button>@elseif ($vehicle->pickup_name)<span>заберёт {{ $vehicle->pickup_name }}</span>@endif{{ "" }}@if ($vehicle->pickup_phone)<x-ui.tel :value="$vehicle->pickup_phone" class="ml-1"/>@endif{{ "" }}@if ($vehicle->state === \App\Park\VehicleState::Stored)<span class="text-ink-muted">, забор </span><x-park.pickup :vehicle="$vehicle" key="head" class="nums underline decoration-dotted decoration-ink-dim underline-offset-4"/>@endif
                    </p>
                @elseif ($vehicle->state === \App\Park\VehicleState::Released && $vehicle->pickup_name)
                    <p class="text-sm text-ink-muted">Забрал {{ $vehicle->pickup_name }}@if ($vehicle->pickup_phone) <x-ui.tel :value="$vehicle->pickup_phone"/>@endif</p>
                @endif
                @if ($transport)
                    <p class="text-sm">
                        @if (Surface::Logistics->opensFor(auth()->user()))<a href="{{ Surface::Logistics->url('/transports/'.$transport->id) }}" class="text-accent-text" data-turbo="false">Логистика</a>@else<span>Логистика</span>@endif<span class="text-ink-muted">, {{ $transportLine }}</span>
                    </p>
                @endif
    @php $lines = trim(ob_get_clean()); @endphp
    @if ($errors->any())<p class="field-error -mt-3 mb-4">{{ $errors->first() }}</p>@endif

    <x-car.columns>
    <x-slot:main>
        {{-- Что сейчас — сверху (20.10.2026): письма, что ждут ответа, и текущий шаг с его кнопками. --}}
        @if (($asks ?? collect())->isNotEmpty())<div class="-mt-3">@include('park.vehicles.now', ['asks' => $asks, 'tasks' => [], 'page' => true])</div>@endif
        @if ($cur)@include('park.vehicles.now-step')@endif
        {{-- Машина — страницей, действие — окном (`x-park.act-window`, 12.10.2026): приём, письмо вендору и выдача
             открываются кнопкой текущего шага; поля ТС — своей формой с «Сохранить изменения». --}}
        {{-- Заведённая машина (марка и модель есть) — сводкой под фото справа, правка — шторкой «Данные ТС» в этой форме (23.11.2026,
             владелец: «на парковке данные по ТС тоже завернуть в блок под фото, как в CRM»); без марки — полями, как было. --}}
        @if ($canManage && ! $state->isFinal())
            <form method="post" action="/cars/{{ $vehicle->id }}" id="vehicle-form" @class(['contents' => $carAside, 'flex flex-col gap-4' => ! $carAside]) data-controller="vin save-bar draft next empty-blocks" data-save-bar-dirty-value="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf @method('put')
                @if ($carAside)
                    @php $parkKeys = [...\App\Cars\CarFields::names(\App\Park\Vehicle::class, ...\App\Park\VehicleFields::BLOCKS), 'value', 'storage_rate']; @endphp
                    <x-car.edit-sheet :id="'vehicle-edit-'.$vehicle->id" form="vehicle-form" :open="$errors->hasAny($parkKeys)">
                        <x-car.blocks :lane="$vehicle" :blocks="\App\Park\VehicleFields::BLOCKS" as="section" :required="['brand_id']"/>
                        @include('park.vehicles.storage-block', ['fold' => null, 'as' => 'section'])
                    </x-car.edit-sheet>
                @else
                    @include('park.vehicles.fields-block')
                @endif
            </form>
        @endif
        @if ($letters)@include('park.vehicles.letters-card')@endif
        <x-ui.steps-fold title="Ход дела">@include('park.vehicles.timeline')</x-ui.steps-fold>
        @foreach ($others as $r)
            <a href="/cars/{{ $vehicle->id }}?req={{ $r->id }}" class="row !py-2.5"><span class="chip bg-accent-soft text-accent-text">{{ $r->type->label() }}</span><span class="text-sm text-ink-muted">ещё открыта</span></a>
        @endforeach
        {{-- «Сделано» у каждого ждущего письма — своей формой. --}}
        @foreach ($asks ?? [] as $a)<form method="post" action="/cars/{{ $vehicle->id }}/letters/{{ $a->id }}/done" id="reply-form-{{ $a->id }}">@csrf</form>@endforeach
        @if ($byQr ?? false)
            <form method="post" action="/cars/{{ $vehicle->id }}/buyer/confirm" id="buyer-confirm-form">@csrf</form>
        @endif
        @if (($intakePass ?? null)?->isLive())
            <form method="post" action="/cars/{{ $vehicle->id }}/buyer/confirm" id="owner-confirm-form">@csrf<input type="hidden" name="kind" value="intake"></form>
        @endif
        {{-- Даты приёма и выдачи в шагах таймлайна (`x-park.date-edit`): их формы — здесь, вне формы текущего шага. --}}
        <x-park.date-forms :vehicle="$vehicle"/>

        {{-- На телефоне факты дела идут под формой; на ПК — правая колонка (ниже). --}}
    </x-slot:main>
    <x-slot:aside>
        {{-- Срок стоянки, долг и строки выдачи — верхом колонки, на телефоне сразу под шапкой (были в шапке, 12.11.2026). --}}
        <div class="order-first flex min-w-0 flex-col gap-2">
            @if ($stay['debt'] > 0)<a href="/money?preset=all&car={{ $vehicle->id }}" class="detail-alert">Долг {{ Money::rub($stay['debt']) }}</a>@endif
            <x-park.stay :vehicle="$vehicle" :total="$stay['total']" :debt="$stay['debt']" :unbilled="$stay['unbilled']" light/>
            @if ($lines !== '')<div class="flex flex-col gap-2">{!! $lines !!}</div>@endif
        </div>
        @if (($byQr ?? false) && $vehicle->vendor?->usesQr() && ! ($pass ?? null)?->isDeal() && $vehicle->state === \App\Park\VehicleState::Stored)@include('park.vehicles.pickup-card', ['kind' => 'release'])@endif
        @if (($dropoff ?? false) && $vehicle->state === \App\Park\VehicleState::Expected)@include('park.vehicles.pickup-card', ['kind' => 'intake', 'pass' => $intakePass ?? null])@endif
        {{-- Документы — над фото: их обычно немного. Строками; «+ Добавить» лаймом в строке подписи справа, как в CRM (23.11.2026),
             как «+ Фото» у пустых блоков кадров (20.10.2026). --}}
        <section class="box" data-controller="photos" data-photos-url-value="/cars/{{ $vehicle->id }}/media" data-photos-collection-value="papers">
            <x-car.papers-head/>
            @include('park.vehicles.papers')
        </section>
        {{-- Кадры стадиями: от страховой, при приёме, при выдаче. Та, что сейчас снимается, стоит в ленте шага. Кадры
             письма ещё прикрепляются (ImportThreadFiles) — строка хода и заглушки в «От страховой», attach_controller
             переспрашивает их. --}}
        <div class="contents" data-controller="attach" data-attach-url-value="/cars/{{ $vehicle->id }}/attach" data-attach-car-value="{{ $vehicle->car_id }}">
        <x-mail.attach-line :model="$vehicle"/>
        {{-- Пачками по стадии, как в CRM (23.11.2026, владелец: «на парковке развёрнутая плитка всех»): от страховой и (после приёма)
             при приёме — всегда с добавлением, даже пустые: машина одна, кадры к ней кладут и в CRM, и тут (владелец, 05.10.2026). --}}
        <x-ui.card class="!pb-3">
            @include('park.vehicles.detail-photos', ['root' => 'case-photos', 'mode' => 'case'])
            @if ($carAside)<x-car.summary :lane="$vehicle" :sheet="'vehicle-edit-'.$vehicle->id" :codes="false" :edit="$canManage && ! $state->isFinal()"/>@endif
        </x-ui.card>
        </div>

        @if ($money && ($vehicle->invoices->isNotEmpty() || $pendingCharges->isNotEmpty() || $vehicle->accepted_at))
        <x-ui.card title="Оплаты" data-controller="sheet">
            {{-- Одна плашка строками: условия (открывают шторку «Условия»), что набежало и не выставлено (ведёт в счёт),
                 с какого дня платит покупатель, по какой день выставлено; ниже — счета и невыставленные начисления. --}}
            @php $unbilledBy = collect($accrued)->filter(fn ($a) => $a['amount'] > 0); @endphp
            <div class="list">
                <button type="button" class="row justify-between w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="contract:open">
                    <span class="min-w-0"><span class="block">{{ $vehicle->contract_kind === 'commission' ? 'Комиссия' : 'Хранение' }}</span><span class="nums block text-sm text-ink-muted">{{ $vehicle->contract_kind === 'commission' ? ($vehicle->assigned_price ? Money::rub($vehicle->assigned_price) : 'Условия не заданы') : ($storageRate ?: 'Ставка не задана') }}</span></span>
                    <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                </button>
                @foreach ($unbilledBy as $payer => $a)
                    <a href="/cars/{{ $vehicle->id }}/invoices/new?payer={{ $payer }}" class="row justify-between">
                        <span class="min-w-0"><span class="block">Не отправлено{{ $unbilledBy->count() > 1 ? ', '.mb_strtolower(\App\Billing\Accrual::payerLabel($payer)) : '' }}</span><span class="block text-sm text-ink-muted">за {{ $a['days'] }} дн</span></span>
                        <span class="flex shrink-0 items-center gap-1"><span class="nums font-semibold">{{ Money::rub($a['amount']) }}</span><x-ui.icon name="next" class="size-4 text-ink-dim"/></span>
                    </a>
                @endforeach
                @if ($buyerFrom)
                    <div class="row justify-between"><span class="{{ $buyerFrom->isPast() ? 'text-danger' : 'text-ink-muted' }}">Покупатель платит с {{ \App\Support\Ago::html($buyerFrom, words: false) }}</span><span class="nums">{{ Money::rub($buyerRate) }}/д</span></div>
                @endif
                {{-- До какого дня хранение выставлено: дальше счёт считается с этого дня, и это единственное место, где видно. --}}
                @if ($vehicle->storage_billed_until)
                    <div class="row justify-between"><span class="text-ink-muted">Отправлено по</span>{{ \App\Support\Ago::html($vehicle->storage_billed_until, words: false) }}</div>
                @endif
                @if ($vehicle->contract_kind === 'commission')
                    <x-ui.doc :doc="['url' => '/acts/'.$vehicle->id.'/contract', 'type' => 'html', 'name' => 'Договор комиссии']" class="row justify-between"><span>Договор комиссии</span><x-ui.icon name="document" class="size-4 shrink-0 text-ink-dim"/></x-ui.doc>
                    <x-ui.doc :doc="['url' => '/acts/'.$vehicle->id.'/handover', 'type' => 'html', 'name' => 'Акт приёма-передачи']" class="row justify-between"><span>Акт приёма-передачи</span><x-ui.icon name="document" class="size-4 shrink-0 text-ink-dim"/></x-ui.doc>
                @endif
            </div>
            @if ($vehicle->invoices->isNotEmpty() || $registries->isNotEmpty() || $pendingCharges->isNotEmpty())
                <div class="list mt-3">
                    @foreach ($vehicle->invoices as $inv)
                        <a href="/money/invoices/{{ $inv->id }}" class="row justify-between">
                            <span class="flex min-w-0 items-center gap-2.5"><x-billing.light :invoice="$inv"/><span class="min-w-0"><span class="block truncate">{{ $inv->isOwed() ? 'Мы должны' : \Illuminate\Support\Str::ucfirst($inv->label()) }}</span><span class="block truncate text-sm text-ink-muted"><x-vendor.name :party="$inv->party"/></span></span></span>
                            <span class="nums shrink-0 font-semibold">{{ Money::rub($inv->remaining() > 0 ? $inv->remaining() : $inv->total) }}</span>
                        </a>
                    @endforeach
                    @foreach ($registries as $inv)
                        @php $share = \App\Billing\Ledger::shareOf($inv, $vehicle->id); @endphp
                        <a href="/money/invoices/{{ $inv->id }}" class="row justify-between">
                            <span class="flex min-w-0 items-center gap-2.5"><x-billing.light :invoice="$inv"/><span class="min-w-0"><span class="block truncate">Реестр {{ $inv->label() }} за {{ mb_strtolower($inv->month->translatedFormat('F')) }}</span><span class="block truncate text-sm text-ink-muted"><x-vendor.name :party="$inv->party"/></span></span></span>
                            <span class="nums shrink-0 font-semibold">{{ Money::rub($share['remaining'] > 0 ? $share['remaining'] : $share['total']) }}</span>
                        </a>
                    @endforeach
                    @foreach ($pendingCharges as $c)
                        <form method="post" action="/cars/{{ $vehicle->id }}/charges/{{ $c->id }}" data-turbo-confirm="Снять начисление «{{ $c->title }}»?">@csrf @method('delete')
                            <button class="row justify-between w-full text-left"><span class="min-w-0"><span class="block truncate">{{ $c->title }}</span><span class="block text-sm text-ink-muted">не отправлено</span></span><span class="flex shrink-0 items-center gap-2"><span class="nums">{{ Money::rub($c->amount) }}</span><x-ui.icon name="close" class="size-4 text-ink-dim"/></span></button>
                        </form>
                    @endforeach
                </div>
            @endif
            <div class="mt-3 grid grid-cols-2 gap-2">
                <button type="button" class="btn btn-quiet btn-s" data-action="sheet#open"><x-ui.icon name="add" class="size-4"/>Начислить</button>
                @if ($vehicle->accepted_at || $pendingCharges->isNotEmpty())<a href="/cars/{{ $vehicle->id }}/invoices/new" class="btn btn-quiet btn-s">Счёт на ТС</a>@endif
            </div>
            <x-ui.sheet id="charge" title="Начислить">
                <form data-ready method="post" action="/cars/{{ $vehicle->id }}/charges" class="flex flex-col gap-3" data-controller="price" data-price-prices-value="{{ json_encode((object) $chargePrices) }}">
                    @csrf
                    <div class="fields">
                        <x-ui.field name="kind" label="За что" :options="$chargeKinds" data-price-target="kind" data-action="change->price#sync"/>
                        @if (count($payers) > 1)<x-ui.field name="party_id" label="Кому" :options="$payers" :value="array_key_first($payers)"/>@endif
                        <x-ui.field name="qty" label="Сколько" value="1"/>
                        <x-ui.field name="price" label="Цена, ₽" required data-price-target="price"/>
                        <x-ui.field name="title" label="Название в счёте"/>
                    </div>
                    <x-ui.sheet-foot>Начислить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </x-ui.card>
        @endif

        <x-ui.card title="История">
            <form method="post" action="/cars/{{ $vehicle->id }}/note" class="mb-3 flex gap-2">@csrf
                <input name="text" class="field-input flex-1" placeholder="Заметка" required>
                <x-ui.button size="sm" variant="secondary">Записать</x-ui.button>
            </form>
            {{-- Лента — одна с окном и CRM (`x-car.history`, `LaneHistory::ofVehicle`): связь с продажей — только админу CRM. --}}
            <x-car.history :events="\App\Cars\LaneHistory::ofVehicle($vehicle, auth()->user())"/>
        </x-ui.card>
    </x-slot:aside>
    </x-car.columns>

    {{-- Шторки: даты приёма и выдачи, договор, продано, действия «⋯», отмена заявки. --}}
    @if ($canManage)
        <div data-controller="sheet" data-action="contract:open@window->sheet#open" class="contents">
            <x-ui.sheet id="contract" title="Условия" tall>
                <form method="post" action="/cars/{{ $vehicle->id }}" class="flex flex-col gap-3">
                    @csrf @method('put')
                    <div class="fields">
                        <x-ui.field name="contract_kind" label="Основание" :options="['storage' => 'Хранение', 'commission' => 'Договор комиссии']" :value="$vehicle->contract_kind"/>
                        <x-ui.field name="contract_no" label="Номер договора" :value="$vehicle->contract_no" :placeholder="$vehicle->ref"/>
                        <x-ui.field name="contract_at" label="Дата" type="date" :value="$vehicle->contract_at?->toDateString()"/>
                        <x-ui.field name="assigned_price" label="Назначенная цена, ₽" :value="$vehicle->assigned_price"/>
                        <x-ui.field name="owner_party_id" label="Комитент" :options="$owners" placeholder="—" :value="$vehicle->owner_party_id"/>
                        <x-ui.field name="billing_cadence" label="Счёт за хранение" :options="\App\Billing\Cadence::options()" :placeholder="'Как у вендора'.($vehicle->vendor ? ': '.mb_strtolower($vehicle->vendor->billing_cadence->label()) : '')" :value="$vehicle->billing_cadence?->value"/>
                    </div>
                    <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @endif
    @if ($state === VehicleState::Stored)@include('park.vehicles.move-sheet')@endif
    @include('park.vehicles.release-sheets', ['formId' => null, 'handles' => $handles, 'money' => $money])

    @if ($handles && ($intakePass ?? null)?->isLive())
        <div data-controller="sheet" data-action="owner-reject:open@window->sheet#open" class="contents">
            <x-ui.sheet id="owner-reject" title="Не тот человек">
                {{-- Страховая ответила, что привезёт другой: пропуск гаснет, прежняя ссылка отключается, страховой сама уходит новая. --}}
                <form method="post" action="/cars/{{ $vehicle->id }}/buyer/reject" class="flex flex-col gap-3" data-ready>
                    @csrf
                    <input type="hidden" name="kind" value="intake">
                    <div class="list">
                        <div class="row justify-between"><span class="min-w-0"><span class="block truncate">{{ $intakePass->bringer() }}</span><span class="block text-sm text-ink-muted">анкета {{ \App\Support\Ago::html($intakePass->submitted_at, true, words: false) }}</span></span></div>
                    </div>
                    <x-ui.field name="reason" label="Что ответила страховая" type="textarea" required data-rule="filled"/>
                    <x-ui.sheet-foot variant="danger">Погасить и отправить новую ссылку</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @endif
    @if ($handles && ($pass ?? null)?->isLive() && ! $pass->isConfirmed())
        <div data-controller="sheet" data-action="buyer-reject:open@window->sheet#open" class="contents">
            <x-ui.sheet id="buyer-reject" title="Не покупатель">
                {{-- Страховая не подтвердила: пропуск гаснет, прежняя ссылка отключается, страховой сама уходит новая
                     (21.12.2026). Сверху — чья анкета, чтобы не погасить не того. --}}
                <form method="post" action="/cars/{{ $vehicle->id }}/buyer/reject" class="flex flex-col gap-3" data-ready>
                    @csrf
                    <div class="list">
                        <div class="row justify-between"><span class="min-w-0"><span class="block truncate">{{ $pass->name }}</span><span class="block text-sm text-ink-muted">анкета {{ \App\Support\Ago::html($pass->submitted_at, true, words: false) }}</span></span></div>
                    </div>
                    <x-ui.field name="reason" label="Что ответила страховая" type="textarea" required data-rule="filled"/>
                    <x-ui.sheet-foot variant="danger">Погасить и отправить новую ссылку</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @endif


    <div data-controller="sheet" data-action="actions:open@window->sheet#open" class="contents">
        <x-ui.sheet id="vehicle-actions" title="Транспортное средство">
            <div class="flex flex-col gap-2">
                {{-- Пока ТС не принята: одна отмена — ТС и заявка исчезают, письма снова ждут в «Из писем». --}}
                @php $hadLetters = $vehicle->requests->contains(fn ($r) => $r->thread_id) || $letters; @endphp
                @if ($canManage && ($state->isBefore() || UnwindVehicle::allowed($vehicle)))
                    <form method="post" action="/cars/{{ $vehicle->id }}" data-turbo-confirm="{{ $hadLetters ? 'Отменить заявку? ТС исчезнет, письма вернутся в «Из писем»' : 'Отменить заявку? ТС и заявка исчезнут' }}">@csrf @method('delete')<x-ui.button variant="secondary" block>Отменить заявку</x-ui.button></form>
                @endif
                @if ($state === VehicleState::Stored)
                    @php $elsewhere = $canManage ? \App\Park\City::transferTargets($vehicle) : []; @endphp
                    @if ($elsewhere)
                        {{-- Перевод в другой город (Питер → база в Москве): ТС та же, город меняется — управляющий этого города её больше не видит. --}}
                        <form method="post" action="/cars/{{ $vehicle->id }}/transfer" class="flex flex-col gap-2" data-turbo-confirm="Перевести ТС в другой город? Здесь она перестанет числиться">@csrf
                            <div class="fields">
                                <x-ui.field name="to" label="В другой город" :options="$elsewhere"/>
                                <x-ui.field name="day" label="Когда" type="date" :value="now()->toDateString()" :min="$vehicle->accepted_at?->toDateString()" :max="now()->toDateString()"/>
                            </div>
                            <x-ui.button variant="ghost" block>Перевести</x-ui.button>
                        </form>
                    @endif
                @endif
                {{-- Запросили осмотр по телефону — заявка «Осмотр» руками (13.11.2026); из письма она заводится сама. --}}
                @if ($state === VehicleState::Stored && ! $vehicle->requests->contains(fn ($r) => $r->type === \App\Park\RequestType::Inspect && $r->isOpen()))
                    <form method="post" action="/requests">@csrf<input type="hidden" name="type" value="inspect"><input type="hidden" name="vehicle_id" value="{{ $vehicle->id }}"><x-ui.button variant="secondary" block>Запросили осмотр</x-ui.button></form>
                @endif
                {{-- Логистика (10.10.2026): перевод в другой город и любая перевозка ТС — перевозкой на logistics.xcar.ru; идущая — в шапке. --}}
                @if (! $transport && $canManage && in_array($state, [VehicleState::Stored, VehicleState::Expected], true))
                    <x-ui.button type="button" variant="secondary" block data-controller="emit" data-action="emit#send" data-emit-event-param="logistics:open">В логистику</x-ui.button>
                @endif
                @if ($canManage && UndoIntake::allowed($vehicle))
                    <form method="post" action="/cars/{{ $vehicle->id }}/undo-intake" data-turbo-confirm="Отменить приём? ТС снова будет ожидаться">@csrf<x-ui.button variant="ghost" block>Принята по ошибке</x-ui.button></form>
                @endif
                @if ($canManage && UndoRelease::allowed($vehicle))
                    <form method="post" action="/cars/{{ $vehicle->id }}/undo-release" data-turbo-confirm="Отменить выдачу? ТС вернётся на парковку">@csrf<x-ui.button variant="ghost" block>Выдана по ошибке</x-ui.button></form>
                @endif
            </div>
        </x-ui.sheet>
    </div>
    @if ($canManage && ! $transport && in_array($state, [VehicleState::Stored, VehicleState::Expected], true))
        <div data-controller="sheet" data-action="logistics:open@window->sheet#open" class="contents">
            <x-ui.sheet id="vehicle-logistics" title="В логистику">
                <form method="post" action="/cars/{{ $vehicle->id }}/logistics" class="flex flex-col gap-4">
                    @csrf
                    <div class="fields">
                        <x-ui.field name="to_yard_id" id="vehicle-{{ $vehicle->id }}-to-yard" label="На парковку" :options="\App\Park\Yard::withoutGlobalScopes()->where('is_active', true)->where('id', '!=', $vehicle->yard_id)->orderBy('name')->pluck('name', 'id')" placeholder="Не выбрана"/>
                        <x-ui.field name="to_address" id="vehicle-{{ $vehicle->id }}-to-address" label="Или по адресу"/>
                    </div>
                    <x-ui.sheet-foot>Отправить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @endif
    <x-mail.window :url="$window" :title="$vehicle->titleWithYear()"/>
    {{-- Открыли камерой телефона QR покупателя (?pass=) — окно выдачи сразу со сканом. --}}
    <x-park.act-window :url="$scannedPass && $state === VehicleState::Stored ? '/cars/'.$vehicle->id.'/window/release?pass='.urlencode($scannedPass) : null"/>
    {{-- «⋯» дела — плашкой действий справа снизу, как «Сделка» на странице машины CRM (20.12.2026; был в шапке у названия): отмены,
         перевод, логистика — управляющему, приёмщику пустой шторки не показываем. Капсула «···» 60×44 — дверь `.action-bar .btn-round`. --}}
    @if ($canManage)
        {{-- «Сохранить изменения» данных ТС — в той же плашке, как у CRM (`data-save-bar` формы): своей полосой она легла бы под «···». --}}
        <x-ui.action-bar>
            @if (! $state->isFinal() && $carAside)<x-ui.button form="vehicle-form" class="min-w-0 flex-1" data-save-bar-button data-save-bar="vehicle-form" hidden>Сохранить изменения</x-ui.button>@endif
            <button type="button" class="btn btn-lg btn-quiet btn-round" data-controller="emit" data-action="emit#send" data-emit-event-param="actions:open" aria-label="Действия"><x-ui.icon name="more" class="size-6"/></button>
        </x-ui.action-bar>
    @endif
</x-ui.shell>
