{{-- Покупатель сделки в CRM — выбирает менеджер, админ может за него (20.10.2026, владелец: «пока менеджер не укажет покупателя, мы
     не можем закрыть сделку»; «такой же удобный выбор и создание покупателя»): та же шторка `x-people.pick`, что у менеджера, —
     сам менеджер, его покупатели, «+ Новый покупатель» (встаёт в «Покупатели» менеджера и в сделку); нет данных — их шторка со
     сканом паспорта; у ПРАЙМ — кто платит по счёту. Строками внутри `.list`: в ДКП (`x-deal.contract`) и в «Покупателе для
     счёта» поставщика (`x-deal.invoice-buyer`, 03.11.2026). --}}
{{-- `capped` (18.11.2026, владелец: «Покупатель» и состояние — подписью над плашкой, в плашке имя, «в CRM тоже»): своя группа
     `.list` с подписью над ней; строка с именем открывает данные покупателя (там «Другой покупатель»), не выбран — выбор. --}}
{{-- `note` — пункт шага пути (05.12.2026, вид В3): подписи над строкой нет, состояние — второй строкой под именем («покупатель,
     данные есть»), без покупателя — строка «Покупатель / не выбран». --}}
{{-- `key` — второй экземпляр на той же странице (шаг письма с реквизитами в пути, 26.11.2026): свои шторки, иначе событие открывало
     две сразу. --}}
@props(['deal', 'contract' => null, 'autoOpen' => true, 'capped' => false, 'key' => '', 'note' => null, 'noteTone' => 'muted'])
@php
    $contract ??= \App\Offers\DealContract::for($deal)->loadMissing(['buyer.party']);
    $manager = $deal->buyer;
    $buyer = $contract->buyer;
    // Параллельная (07.11.2026) — тоже живая: её покупателя смотрят и заполняют за менеджера так же.
    // Покупатель с гаражом (24.11.2026) — его клиента выбираем и заводим за него так же, как покупателя менеджера.
    $live = $deal->holderEditable() && ! $deal->isDirect() && ($manager?->isManager() || $deal->forGarageBuyer() || $deal->staffLed());
    $isManager = $buyer && $buyer->id === $deal->buyer_id;
    $ready = $buyer?->party?->readyAsBuyer();
    $gap = $buyer?->party?->gapWord();
    // Строка (06.11.2026, владелец: «Покупатель  Гамидов Та…» — подпись слева съедала ФИО): имя во всю строку, под ним состояние;
    // у ИП и организации — вид словом. Без аватара и с формой коротко — «ООО …» (16.11.2026, владелец: «зачем здесь аватарка»).
    // Человек — имя и фамилия без отчества (18.11.2026, владелец), организация и ИП — коротко по названию (`User::buyerLabel`).
    $who = $buyer ? $buyer->buyerLabel() : null;
    // Менеджер оформляет на себя (13.11.2026, `Deal::selfBuy`) — словом в строке, а не «, менеджер» у имени.
    // Реквизиты менеджера — на другого человека (`User::partyOtherName`) — его ФИО: «на себя: Минакова Марина Валерьевна, данные есть».
    $selfWord = $isManager ? 'на себя'.(($other = $buyer->partyOtherName()) ? ': '.$other : '').', ' : '';
    $kindWord = match ($buyer?->party?->kind) { \App\Billing\PartyKind::Entrepreneur => 'ИП, ', \App\Billing\PartyKind::Company => 'юр. лицо, ', default => '' };
    $dataSheet = 'deal-buyer-data-'.$deal->id.$key;
    $pickEvent = 'deal-buyer-pick-'.$deal->id.$key;
    $chooseSheet = 'deal-buyer-choose-'.$deal->id.$key;
    // Сменить покупателя можно (26.11.2026, владелец: «когда прикрепили покупателя, его невозможно убрать»): сделка держателя не
    // закрыта, покупателя выбирают (`Deal::picksBuyer`: гаражная ПРАЙМ «платит менеджер» — нет), договор не подписан, по счёту не
    // платили (`Deal::buyerLocked`).
    $canChange = $live && ($deal->picksBuyer() || ! $buyer) && ! ($buyer && $deal->buyerLocked());
    // Покупатель платит поставщику или собственнику сам — он и «Плательщик» блока «Поставщику» (16.11.2026).
    $paysSupplier = in_array($deal->schemeOf(), [\App\Offers\DealScheme::Insurer, \App\Offers\DealScheme::OwnerDkp], true);
    $rowLabel = 'Покупатель';
    // Прямая сделка (ДКП собственника): договор — пустой бланк, покупатель по желанию (18.12.2026, владелец) — пустая строка серым
    // «не обязательно», а не красным «не выбран».
    $optional = $deal->isDkp() && ! $deal->needsBuyer();
    $emptyWord = $optional ? 'не обязательно' : 'не выбран';
    // «Заполнить» / «Заполнить за менеджера» из шага пути и «Ваш ход» (`?buyer=1`, 06.11.2026: ссылка на `#invoice-buyer` только
    // прокручивала к карточке — шторку надо было ещё найти): данных нет — сразу их шторка, покупателя нет — его выбор.
    // Покупатели параллельных на той же странице сами не открываются (`autoOpen` = false): `?buyer=1` — про главную сделку.
    $ask = $autoOpen && $live && request()->boolean('buyer') && ! $ready;
    // Без договора (поставщик выставит счёт на покупателя, 03.11.2026) — «данные для счёта».
    $for = $deal->hasContract() ? 'договора' : 'счёта';
    // Скан паспорта одним PDF — посмотреть и скачать (05.11.2026, владелец: «когда менеджер заполняет данные покупателя, их
    // невозможно посмотреть и скачать в админке»).
    $scanPdf = $buyer?->party?->needsPassportScan() && $buyer->party->getMedia('passport')->isNotEmpty()
        ? ['url' => '/parties/'.$buyer->party->id.'/passport.pdf', 'type' => 'pdf', 'name' => \App\Billing\Documents\PassportPdf::fileName($buyer->party), 'label' => 'Паспорт'] : null;
    // Прежние «Реквизиты фотографией» (10–13.11.2026, «Карточка фирмы»): снимки, что прислал менеджер, — здесь же, чтобы внести
    // данные с них (13.11.2026, Тужиков прислал реквизиты фото, а в CRM их не было видно нигде: «не вижу ни в чате, ни в сделке»).
    $cards = $buyer?->party ? $buyer->party->getMedia('card') : collect();
    // Телефон покупателя (02.12.2026) — вносит и видит только CRM: строкой под именем, номер `x-ui.tel` (нажатие — «Скопировать /
    // Позвонить»); нет — строки нет. Менеджеру на сайте не показывается.
    $phone = auth()->user()?->canEditDeals() ? ($buyer?->party?->phoneList() ?? []) : [];
    // Покупателем вписано наше юрлицо (17.11.2026: Корабельников — «ООО «Р.О.С.»», чтобы Альфа выставила счёт на Р.О.С.): это
    // схема «Через Р.О.С.», а не покупатель. Строкой с причиной, админу — «Перевести через Р.О.С.».
    $ours = $buyer?->party ? (\App\Billing\Party::ours($buyer->party->inn) ?? ($buyer->party->is_self ? $buyer->party->seller : null)) : null;
    $toRos = $ours && $deal->schemeOf() !== \App\Offers\DealScheme::Ros && $deal->moneyEditable() && auth()->user()?->canEditDeals()
        && in_array(\App\Offers\DealScheme::Ros, \App\Offers\DealScheme::casesFor($deal->offer->vendor, $deal->offer), true);
@endphp
@if ($capped)
    <div class="list-cap !px-0 flex justify-between gap-3"><span>Покупатель</span>@if ($buyer)<span @class(['text-open' => $ready, 'text-danger' => ! $ready])>{{ $ready ? $selfWord.$kindWord.'данные есть' : ($gap ?? 'нужны данные') }}</span>@endif</div>
    <div class="list list-solo">
@endif
@if ($ours)
    <div class="row flex-col items-stretch gap-2">
        <p class="text-danger">{{ \App\Billing\Party::oursMessage($ours) }}</p>
        @if ($toRos)
            <form method="post" action="/work/deals/{{ $deal->id }}/scheme" data-turbo-confirm="Перевести сделку через Р.О.С.?" data-turbo-confirm-text="Покупатель заплатит Р.О.С. по счёту с НДС, Р.О.С. заплатит поставщику. Покупателем нужно вписать того, кто покупает">
                @csrf<input type="hidden" name="scheme" value="ros"><input type="hidden" name="scheme_ok" value="1">
                <button class="btn btn-s btn-accent">Перевести через Р.О.С.</button>
            </form>
        @endif
    </div>
@endif
{{-- Покупатель по договору — строкой «Продажи» (16.11.2026, владелец: «там „Платит“, а там „Плательщик“, и выглядят по-разному»):
     в «страховой напрямую» и ДКП он и платит поставщику или собственнику — «Плательщик — имя ›», как у блока ПРАЙМ; в ПРАЙМ —
     «Покупатель». Кто платит по счёту ПРАЙМ — строкой «Плательщик» над счётом (`x-deal.payer`). --}}
{{-- Гаражная Совкомбанка (`namesBuyer`) и «платит менеджер» без нашего договора — покупателя называет менеджер, сменить его можно
     (22.11.2026, 01.12.2026); гаражная ПРАЙМ «платит менеджер» — нет (`Deal::picksBuyer`). --}}
@if ($canChange)
    @php
        // «Под себя» (`Deal::ownSale`) — менеджера нет: только «+ Новый покупатель».
        $rows = $manager ? \App\Support\People::contractBuyers($manager, $manager->name, 'на себя, нужен паспорт', 'на себя, данные есть') : collect();
    @endphp
    <form method="post" action="/work/deals/{{ $deal->id }}/contract" class="contents">
        @csrf @method('put')
        <x-people.pick data-action="{{ $pickEvent }}:open@window->sheet#open" name="buyer_id" kind="buyer" passport :people="$rows" :value="$isManager ? 'me' : $buyer?->id" title="Покупатель" :deal="$deal->id" link autosubmit :kinds="'buyer-new-'.$deal->id.$key"
            :placeholder="'не выбран'" :label="$rowLabel" finish="Выбрать" :variant="$capped || ! $buyer ? 'none' : 'row'"/>
        {{-- Покупателя нет — сначала вид (30.11.2026, владелец: «жму „Новый покупатель“ — какой нахуй паспорт, это юрлицо»): та же
             шторка, что «Другой покупатель», — плитки «Физ. лицо / ИП / Юр. лицо» и «Из покупателей менеджера». --}}
        @if (! $buyer)
            @if ($capped)
                <button type="button" class="row w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $chooseSheet }}:open">@if ($note !== null)<x-ui.row-icon name="person"/><span class="min-w-0 flex-1"><span class="block">Покупатель</span><span class="row-sub step-check-state--{{ $noteTone }}">{{ $note }}</span></span>@else<x-ui.icon name="person" class="size-5 shrink-0 text-ink-dim"/><span @class(['min-w-0 flex-1', 'text-danger' => ! $optional, 'text-ink-muted' => $optional])>{{ $emptyWord }}</span>@endif<x-ui.chevron/></button>
            @else
                <x-deal.sale-row :label="$rowLabel" :value="$emptyWord" :tone="$optional ? null : 'danger'" class="w-full text-left" data-controller="emit" data-action="emit#send" :data-emit-event-param="$chooseSheet.':open'"/>
            @endif
        @endif
    </form>
    {{-- «ИП» / «Юр. лицо» из панели «Новый покупатель» списка (`x-people.new-pane kinds`): те же плитки вида, формами вне формы договора. --}}
    @foreach (['ip', 'company'] as $kindNew)
        <form method="post" action="/work/deals/{{ $deal->id }}/buyer-new" id="buyer-new-{{ $deal->id }}{{ $key }}-{{ $kindNew }}" class="hidden">@csrf<input type="hidden" name="kind" value="{{ $kindNew }}"></form>
    @endforeach
    @error('buyer_id')<p class="field-error px-4 py-2">{{ $message }}</p>@enderror
    @if ($canChange)
        {{-- Выбор покупателя за менеджера: новый — плитками вида (черновик, шторка «Новый покупатель» с адресом CRM), текущий — его
             данные, из покупателей менеджера — список с поиском. --}}
        <div class="contents" data-controller="sheet" data-action="{{ $chooseSheet }}:open@window->sheet#open">
            <x-ui.sheet :id="$chooseSheet" title="Покупатель" :open="$ask && ! $buyer">
                <div class="list-cap !px-0">Новый покупатель</div>
                <x-deal.buyer-kind :deal="$deal" :base="'/work/deals/'.$deal->id"/>
                @if ($buyer)<div class="list-cap !px-0 mt-4">Сейчас</div>@endif
                {{-- Черновик нового покупателя (паспорт или реквизиты из чата, `FileToDeal`; плитку нажали, не сохранив) — его строкой, как на сайте. --}}
                @php $draftParty = $key === '' ? \App\Offers\DealContract::for($deal)->draftParty : null; @endphp
                @if ($draftParty)
                    <div class="list mt-4">
                        <button type="button" class="row w-full text-left" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="deal-buyer-new-{{ $deal->id }}:open">
                            <x-ui.icon :name="$draftParty->kind?->icon() ?? 'person'" class="size-5 shrink-0 text-ink-muted"/>
                            <span class="min-w-0 flex-1"><span class="block truncate">{{ filled($draftParty->name) ? $draftParty->name : 'Новый покупатель, '.$draftParty->kind->label() }}</span><span class="row-sub text-danger">не сохранён</span></span>
                            <x-ui.chevron/>
                        </button>
                    </div>
                @endif
                <div @class(['list', 'mt-4' => ! $buyer])>
                    @if ($buyer)
                    <button type="button" class="row w-full text-left" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="{{ $dataSheet }}:open">
                        <x-ui.icon :name="$buyer->buyerIcon()" class="size-5 shrink-0 text-ink-muted"/>
                        <span class="min-w-0 flex-1"><span class="block truncate">{{ $who }}</span><span @class(['row-sub', 'text-open' => $ready, 'text-danger' => ! $ready])>{{ $ready ? 'данные есть' : ($gap ?? 'нужны данные') }}</span></span>
                        <span class="shrink-0 text-sm text-accent-text">Данные</span><x-ui.chevron/>
                    </button>
                    @endif
                    <button type="button" class="row w-full text-left" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="{{ $pickEvent }}:open">
                        <x-ui.row-icon name="people" size="s"/><span class="min-w-0 flex-1">Из покупателей менеджера</span><x-ui.chevron/>
                    </button>
                </div>
            </x-ui.sheet>
        </div>
    @endif
    {{-- «Новый покупатель» после плитки — шторка черновика с адресом CRM (одна на страницу: у второго экземпляра её нет). --}}
    @if ($canChange && $key === '')
        @include('cabinet.deals.buyer-draft', ['deal' => $deal, 'draftBase' => '/work/deals/'.$deal->id, 'draftSheet' => 'deal-buyer-new-'.$deal->id])
    @endif
@endif
{{-- Данные есть — та же шторка: посмотреть, поправить, скан PDF (05.11.2026). --}}
@if ($buyer && $live)
    <div data-controller="sheet" data-action="{{ $dataSheet }}:open@window->sheet#open" class="contents">
        {{-- Данные для договора — своей строкой того же вида, под «Плательщиком» (16.11.2026). --}}
        @if ($capped)
            {{-- Строка открывает выбор «Покупатель» (22.11.2026, владелец: «Кто платит» — сюда, а не в «⋯»): выбор ставит и договор,
                 и счёт (`SetDealPayer`), карандаш у покупателя — эти данные; выбора нет (платили, нет прав) — сразу данные. --}}
            @php $choose = $deal->hasContract() && \App\Offers\Actions\SetDealPayer::editable($deal, auth()->user()); @endphp
            {{-- Без выбора плательщика («страховой напрямую», ДКП) — выбор покупателя (`$chooseSheet`): новый плитками, текущий, из
                 покупателей менеджера (26.11.2026); сменить нельзя — сразу данные. --}}
            @if (! $phone)
            <button type="button" class="row w-full text-left" @if ($choose) data-controller="emit" data-action="emit#send" data-emit-event-param="deal-payer-{{ $deal->id }}:open" @elseif ($canChange) data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $chooseSheet }}:open" @else data-action="sheet#open" @endif><x-ui.avatar :user="$buyer" :size="36"/><span class="min-w-0 flex-1"><span class="block truncate">{{ $who }}</span>@if ($note !== null)<span class="row-sub step-check-state--{{ $noteTone }}">{{ $note }}</span>@endif</span><x-ui.chevron/></button>
            @else
            {{-- Номера — второй строкой под именем через запятую (02.12.2026, владелец выбрал из макетов А: «компактнее»). Строка —
                 не кнопка: ссылка номера в кнопке ломает нажатия; нажатие по строке ловит кнопка имени, растянутая на всю строку
                 (`.buyer-pick::before`), номера — над ней. --}}
            <div class="row buyer-row"><x-ui.avatar :user="$buyer" :size="36"/><span class="min-w-0 flex-1"><button type="button" class="buyer-pick block w-full truncate text-left" @if ($choose) data-controller="emit" data-action="emit#send" data-emit-event-param="deal-payer-{{ $deal->id }}:open" @elseif ($canChange) data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $chooseSheet }}:open" @else data-action="sheet#open" @endif>{{ $who }}</button><span class="row-sub buyer-tels">@if ($note !== null)<span class="step-check-state--{{ $noteTone }}">{{ $note }}</span>, @endif<x-ui.tels :value="$phone"/></span></span><x-ui.chevron/></div>
            @endif
        @else
            <x-deal.sale-row :label="'Реквизиты'" :value="$ready ? trim($kindWord.'есть', ', ') : ($gap ?? 'нужны')" :tone="$ready ? null : 'danger'" class="w-full text-left" data-action="sheet#open"/>
        @endif
        <x-ui.sheet :id="$dataSheet" :title="$ready ? 'Данные покупателя' : 'Данные для '.$for" :open="session('open_sheet') === $dataSheet || ($errors->hasAny(['buyer.*']) && ! preg_match('/^deal-(invoice|contract)-gaps-/', (string) old('_sheet'))) || $ask" tall>
            @php $buyerParty = $buyer->party ?? \App\Billing\Party::forUser($buyer); @endphp
            {{-- Карточка организации файлами — в самих полях (`x-billing.card-files` в `buyer-fields`, 27.11.2026). --}}
            <form method="post" action="/work/deals/{{ $deal->id }}/contract" class="flex flex-col gap-3" id="{{ $dataSheet }}-form">
                @csrf @method('put')
                {{-- Вид у заведённого — только физлицо или ИП того же человека; организация — другой покупатель (26.11.2026). --}}
                <x-billing.buyer-fields :party="$buyerParty" :key="'crm-buyer-'.$deal->id.$key" :scan="$dataSheet.'-form'" :fallback="$buyer->name" :kinds="$buyer->isBuyerDraft() ? null : $buyerParty->sameKinds()" phone>
                    {{-- Скан одним PDF — под плитками скана, а не над видом покупателя (06.11.2026). --}}
                    @if ($scanPdf)
                        <x-slot:scan-after>
                            <div class="list mt-3">
                                <x-ui.doc :doc="$scanPdf" class="row">
                                    <x-ui.file-icon name="skan.pdf"/>
                                    <span class="min-w-0 flex-1">Скан паспорта</span>
                                    <x-ui.chevron/>
                                </x-ui.doc>
                            </div>
                        </x-slot:scan-after>
                    @endif
                </x-billing.buyer-fields>
                <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
            </form>
            {{-- «Отправить реквизиты» поставщику (30.11.2026, владелец: «всегда иметь кнопку в меню „Данные покупателя“») — письмо
                 шаблоном реквизитов (`Deal::requisitesLetterUrl`); не проверены — сначала проверка (`x-deal.buyer-check`). --}}
            @if (($buyerParty->readyForInvoice() || $buyerParty->readyForContract()) && auth()->user()?->canEditDeals() && ($reqUrl = $deal->requisitesLetterUrl()))
                @if ($deal->contract?->needsBuyerCheck())
                    <div class="mt-3"><x-deal.buyer-check :deal="$deal" then="requisites" label="Отправить реквизиты" class="w-full"/></div>
                @elseif (\App\Offers\Actions\ChooseRequisites::offers($deal))
                    {{-- Реквизиты покупателя у поставщика, где выбирают «Р.О.С. или покупатель» (12.12.2026, `ChooseRequisites`): отсюда — это
                         выбор покупателя, схема «Напрямую» железно, потом окно письма. --}}
                    <form method="post" action="/work/deals/{{ $deal->id }}/requisites">
                        @csrf
                        <input type="hidden" name="who" value="buyer">
                        <input type="hidden" name="letters" value="{{ $reqUrl }}">
                        <button class="btn btn-accent btn-s mt-3 w-full gap-2"><x-ui.icon name="send" class="size-4"/>Отправить реквизиты поставщику</button>
                    </form>
                @else
                    <button type="button" class="btn btn-accent btn-s mt-3 w-full gap-2" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $reqUrl }}"><x-ui.icon name="send" class="size-4"/>Отправить реквизиты поставщику</button>
                @endif
            @endif
            @if ($canChange)
                <button type="button" class="btn btn-quiet btn-s mt-3 w-full" data-controller="emit" data-action="sheet#close emit#send" data-emit-event-param="{{ $chooseSheet }}:open">Другой покупатель</button>
            @endif
        </x-ui.sheet>
    </div>
@elseif ($buyer || ! $live)
    <div class="row">
        <span class="min-w-0 flex-1">@if ($buyer)<span class="block break-words">{{ $who }}</span>@if ($phone)<span class="row-sub"><x-ui.tels :value="$phone"/></span>@endif{{ "" }}@if ($capped)@elseif ($ready)<span class="row-sub text-open">{{ $selfWord }}{{ $kindWord }}данные есть</span>@elseif ($isManager)<span class="row-sub">на себя</span>@endif @else<span class="text-ink-muted">Покупатель не выбран</span>@endif</span>
    </div>
    @if ($scanPdf)
        <x-ui.doc :doc="$scanPdf" class="row">
            <x-ui.file-icon name="skan.pdf"/>
            <span class="min-w-0 flex-1">Скан паспорта</span>
            <x-ui.chevron/>
        </x-ui.doc>
    @endif
@endif
@foreach ($cards as $n => $card)
    <x-ui.doc :doc="\App\Support\Docs::media($card)" class="row">
        {{-- Вес — второй строкой (14.12.2026, в значке его больше нет): «229 КБ  внести данные покупателя», как у `x-ui.file`. --}}
        <x-ui.file-icon :name="$card->file_name" :mime="$card->mime_type"/>
        <span class="min-w-0 flex-1"><span class="block">Карточка организации{{ $cards->count() > 1 ? ' '.($n + 1) : '' }}</span><span class="row-sub"><span class="nums">{{ \App\Support\FileSize::short((int) $card->size) }}</span>@if (! $ready)<span>внести данные покупателя</span>@endif</span></span>
        <x-ui.chevron/>
    </x-ui.doc>
@endforeach
@if ($capped)
    </div>
@endif
