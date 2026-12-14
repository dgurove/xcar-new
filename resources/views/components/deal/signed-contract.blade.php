{{-- Подписанный договор, сделанный вне системы (15.11.2026, владелец: «ОБЯЗАТЕЛЬНО возможность прикрепить подписанный договор
     сразу, без покупателя» — и менеджеру на сайте, и сотрудникам в CRM): файлы сделки (`signed_contract`) строками с ×, ниже —
     «Приложить подписанный договор» (есть файлы — «Приложить ещё»): выбор файлов, отправка сразу. Первый файл — «договор
     подписан» (`AttachSignedContract`). base — адрес сделки на этой поверхности (`/deals/5`, `/work/deals/5`); bare — строки без
     своей группы и заголовка (внутри группы «Деньги» CRM), файл подписан «подписанный договор»; card — карточкой, как «Договор»
     окна модератора. --}}
{{-- `docTitle` — название строки файла: в «Продаже» CRM одна строка «Договор» («подписан 14.11» второй строкой, 18.11.2026,
     владелец: «по несколько раз одно и то же» — готовый договор тогда не рисуется). --}}
{{-- `own` — менеджеру на сайте (04.12.2026, владелец: «должны видеть, что прикреплено, и убирать»): каждый лист своей строкой с «⋯ → Убрать»
     (`x-deal.own-file`), а не одним сшитым PDF. --}}
@props(['deal', 'base', 'bare' => false, 'card' => false, 'label' => 'Подписанный договор', 'ask' => false, 'docTitle' => 'Подписанный договор', 'own' => false])
@php
    // Все листы — и приложенные к сделке, и ответ менеджера на шаг договора — одним PDF (17.11.2026, владелец: «как с платёжкой:
    // не фотками, а единым PDF в „Продаже“»; `SignedContractPdf`).
    $files = \App\Offers\Documents\SignedContractPdf::files($deal);
    $can = \App\Offers\Actions\AttachSignedContract::allows($deal);
@endphp
@if ($ask && $files->isEmpty() && $can)
    {{-- Менеджеру на сайте — вопросом своей карточкой (16.11.2026, владелец: «договор и счёт сформируем мы по данным
         покупателя, а если уже подписали — можно приложить, разделить эти понятия, а то будут просить скинуть договор»). --}}
    <section {{ $attributes->class(['list deal-form min-w-0']) }}>
        <x-deal.attach-signed :deal="$deal" :base="$base" button="row sale-row signed-add">
            <x-slot:trigger><span class="sale-row-label">Договор уже подписан?</span><span class="sale-row-value text-accent-text">Приложить</span><x-ui.icon name="attach" class="size-5 shrink-0 text-ink-dim"/></x-slot:trigger>
        </x-deal.attach-signed>
        @error('files')<p class="field-error">{{ $message }}</p>@enderror
        @error('files.*')<p class="field-error">{{ $message }}</p>@enderror
    </section>
@elseif ($files->isNotEmpty() || $can)
    @php ob_start(); @endphp
        @if ($files->isNotEmpty() && $own)
            @foreach ($files as $m)
                <x-deal.own-file :media="$m" :deal="$deal" :action="$base.($m->collection_name === 'signed_contract' ? '/signed/' : '/files/').$m->id" class="row"/>
            @endforeach
            @if ($can)<div class="send-under"><x-deal.attach-signed :deal="$deal" :base="$base" wide/></div>@endif
        @elseif ($files->isNotEmpty() && auth()->user()?->canEditDeals() && str_starts_with($base, '/work/'))
            {{-- В CRM каждый файл своей строкой: имя как приложили, кто и когда, «⋯» с «Удалить» и «Не тот файл, попросить заново…»
                 (11.12.2026, владелец про AUT-26-1153557: «непонятно, что это что-то, что он приложил, надо бы подписывать в строке»). --}}
            @foreach ($files as $f)<x-route.manager-file :media="$f" :deal="$deal" class="row"/>@endforeach
            @if ($files->count() > 1)<a href="{{ $base }}/signed-contract.pdf" target="_blank" class="step-check-link step-check-link--plain" data-doc="pdf" data-doc-name="Подписанный договор">Открыть одним PDF</a>@endif
            @if ($can)<div class="send-under"><x-deal.attach-signed :deal="$deal" :base="$base" wide/></div>@endif
        @elseif ($files->isNotEmpty())
            {{-- Одной строкой: «Подписанный договор от 17.11», PDF из всех листов; «Добавить лист» — скрепкой справа (17.11.2026). --}}
            <x-deal.doc-row :href="$base.'/signed-contract.pdf'" :title="$docTitle" :name="\App\Offers\Documents\SignedContractPdf::fileName($deal)" :file="\App\Offers\Documents\SignedContractPdf::fileName($deal)">
                {{-- Дата и число листов — второй строкой: в названии на телефоне дата резалась до «от 1…». --}}
                <span class="nums">{{ $docTitle !== 'Подписанный договор' ? 'подписан ' : '' }}{{ \App\Support\Ago::day(\App\Offers\Documents\SignedContractPdf::at($deal)) }}{{ $files->count() > 1 ? ', листов '.$files->count() : '' }}</span>
            </x-deal.doc-row>
            {{-- «Добавить лист» — не скрепкой в строке, а кнопкой «Приложить ещё» под ней (19.11.2026, владелец: «пусть она не уходит,
                 просто называется „Приложить ещё“»). --}}
            @if ($can)<div class="send-under"><x-deal.attach-signed :deal="$deal" :base="$base" wide/></div>@endif
        @endif
        @if ($can && $files->isEmpty())
            {{-- Строкой «Продажи» «Подписанный договор — Приложить» (16.11.2026, `x-deal.sale-row`); нажатие — выбор фото и файлов,
                 дальше шторка «Приложить» (`x-deal.attach-signed`, 24.11.2026). --}}
            <x-deal.attach-signed :deal="$deal" :base="$base" :button="$bare ? 'row sale-row signed-add' : 'row signed-add'">
                <x-slot:trigger>
                    @if ($bare)
                        {{-- «Приложить» зелёным по краю значений других строк, серая скрепка — на месте «›» (16.11.2026, владелец). --}}
                        <span class="sale-row-label">{{ $label }}</span><span class="sale-row-value text-accent-text">Приложить</span><x-ui.icon name="attach" class="size-5 shrink-0 text-ink-dim"/>
                    @else
                        <x-ui.icon name="attach" class="size-5 shrink-0"/>
                        <span class="min-w-0 flex-1">Приложить</span>
                    @endif
                </x-slot:trigger>
            </x-deal.attach-signed>
        @endif
    @php $rows = ob_get_clean(); @endphp
    @if ($bare)
        {!! $rows !!}
    @elseif ($card || $ask)
        <x-ui.card title="Подписанный договор" {{ $attributes }}>
            <div class="list">{!! $rows !!}</div>
        </x-ui.card>
    @else
        <section {{ $attributes->class(['min-w-0']) }}>
            <h2 class="list-head lg:pt-0">Подписанный договор</h2>
            <div class="list">{!! $rows !!}</div>
            @error('files')<p class="field-error">{{ $message }}</p>@enderror
            @error('files.*')<p class="field-error">{{ $message }}</p>@enderror
        </section>
    @endif
@endif
