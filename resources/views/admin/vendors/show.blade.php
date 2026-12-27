{{-- Карточка вендора в CRM — продажа предложений. Имя с чипами фактов и «Изменить» круглой кнопкой одной строкой,
     пилюли Обзор, Предложения (15.10.2026), Запросы (16.10.2026, бейдж — номера к отправке), Контакты, Маршруты лентой. Шторка «Продажа»: имя и тип (общие с парковкой), условия сделки, почта
     продажи. Реквизиты, хранение, прайс, деньги, заявки на приёмку — на парковке, ссылкой в обзоре.
     07.10.2026: поля строками (.fields), кнопка .sheet-foot. --}}
@php use App\Vendors\{DealFormat, Kind, Parser}; @endphp
<x-ui.cabinet :title="$vendor->name" :back="['Вендоры', '/settings/vendors']" :phone-heading="false">
    <div data-controller="sheet">
        <div class="flex items-start gap-3">
            <div class="min-w-0 flex-1">
                <h1 class="text-2xl leading-tight"><x-vendor.name :vendor="$vendor"/></h1>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    <x-ui.state :tone="$vendor->is_active ? 'plain' : 'closed'">{{ $vendor->is_active ? $vendor->kind->label() : 'выключен' }}</x-ui.state>
                    <span class="text-sm text-ink-muted">{{ mb_strtolower($vendor->deal_format->label()) }}</span>
                    @if ($vendor->silence_means_buy)<x-ui.state tone="urgent">молчание = покупка</x-ui.state>@endif
                </div>
            </div>
            <button type="button" class="btn btn-quiet btn-round shrink-0" data-action="sheet#open" aria-label="Изменить"><x-ui.icon name="edit" class="size-5"/></button>
        </div>
        <x-ui.sheet id="vendor-form" title="Продажа" wide tall>
            <form method="post" action="{{ $base }}" enctype="multipart/form-data" class="flex flex-col gap-3">
                @csrf @method('put')
                <x-vendor.logo-field :vendor="$vendor"><x-ui.field name="name" label="Название" :value="$vendor->name" required/></x-vendor.logo-field>
                <div class="fields">
                    <x-ui.field name="kind" label="Тип" :options="Kind::options()" :value="$vendor->kind->value"/>
                </div>
                <x-ui.check name="is_active" :checked="$vendor->is_active">Работаем</x-ui.check>
                <div class="list-head">Сделка</div>
                <div class="fields">
                    <x-ui.field name="deal_format" label="Формат сделки" :options="DealFormat::options()" :value="$vendor->deal_format->value"/>
                    <x-ui.field name="answer_hours" label="Ответ, часов" :value="$vendor->answer_hours"/>
                    <x-ui.field name="binding_days" label="Срок предложения, дней" :value="$vendor->binding_days"/>
                    <x-ui.field name="sale_days" label="Приём, дней" :value="$vendor->sale_days" :placeholder="(string) config('xcar.bids_window_days')"/>
                </div>
                {{-- Волны показа его предложений, у которых нет своих: группы менеджеров и люди, через сколько. --}}
                <x-audience.field :value="$vendor->audience_rules ? json_encode($vendor->audience_rules) : ''" :rules="$vendor->audience_rules" inline/>
                <x-ui.check name="silence_means_buy" :checked="$vendor->silence_means_buy">Молчание означает покупку</x-ui.check>
                {{-- НДС поставщика ставкой (20.11.2026): умолчание его предложений, в счёте за ТС по договору комиссии — она. --}}
                @php $vatOptions = ['' => 'не указан'] + collect(\App\Billing\Vat::RATES)->mapWithKeys(fn ($r) => [$r => \App\Billing\Vat::label($r)])->all(); @endphp
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field type="select" name="supplier_vat" label="НДС поставщика" :value="$vendor->supplier_vat" :options="$vatOptions"/>
                    {{-- Грузовым — своя (20.11.2026: Альфа о НДС пишет только после продажи, а грузовики у неё почти все с НДС). --}}
                    <x-ui.field type="select" name="supplier_vat_heavy" label="Грузовые" :value="$vendor->supplier_vat_heavy" :options="['' => 'как все'] + array_slice($vatOptions, 1, null, true)"/>
                </div>
                {{-- Сумма страховой — оценочная (Альфа): закупочная от неё по правилу `Offers\Pricing`, в CRM поле «Оценочная». --}}
                <x-ui.check name="floor_by_value" :checked="$vendor->floor_by_value">Закупочная от оценочной</x-ui.check>
                {{-- Наценка к оценочной — условиями B2B (01.12.2026: условия ставим мы, страховая выбирает; первое — по умолчанию). --}}
                <a href="/settings/b2b/{{ $vendor->id }}" class="flex items-center gap-2 px-1 text-sm">
                    <span class="flex-1">Наценка к оценочной</span>
                    <span class="truncate text-ink-muted">{{ \App\Offers\Pricing::rulesLabel(\App\Offers\Pricing::rulesFor($vendor)) }}</span>
                    <x-ui.chevron/>
                </a>
                <x-ui.check name="to_gallery" :checked="$vendor->to_gallery">Черновики в галерею на {{ config('xcar.gallery_days') }} дня</x-ui.check>
                {{-- Новый лот с номером этого вендора — черновик сам (`Offers\Intake\MigtorgDrafts`, 26.10.2026). --}}
                <x-ui.check name="drafts_from_migtorg" :checked="$vendor->drafts_from_migtorg">Черновики с Мигторга</x-ui.check>
                <x-ui.check name="letters_to_telegram" :checked="$vendor->letters_to_telegram">Письма на deal@ админам в Telegram</x-ui.check>
                {{-- Вывозим каждую машину (Совкомбанк, 17.10.2026): задача в логистике встаёт вместе с предложением из письма. --}}
                <x-ui.check name="pickup_on_arrival" :checked="$vendor->pickup_on_arrival">Вывоз каждого ТС из письма</x-ui.check>
                {{-- Письма о вывозе (Совкомбанк, 23.11.2026, `Logistics\PickupLetters`): дата вывоза и акт после — делом письма. --}}
                <x-ui.check name="pickup_letters" :checked="$vendor->pickup_letters">Письма о вывозе: дата и акт</x-ui.check>
                <x-ui.check name="claim_ref_optional" :checked="$vendor->claim_ref_optional">Бывает без номера убытка</x-ui.check>
                {{-- Срок продажи (06.12.2026, `SaleTerm`): приём по умолчанию, машина на нашей стоянке — 2 недели (до 21.12.2026 — до заявки
                     на выдачу), после отказа менеджера сутки и «не актуально» — только у кого так договорились (Т-Страхование). --}}
                <x-ui.check name="sale_park_open" :checked="$vendor->sale_park_open">На нашей стоянке продаётся 2 недели</x-ui.check>
                <x-ui.check name="refusal_not_actual" :checked="$vendor->refusal_not_actual">Сутки после отказа менеджера, потом «не актуально»</x-ui.check>
                {{-- Т-Страхование и похожие (27.12.2026, `SupplierLetterWait::OFFER_SQL`): до письма отдавать машину рано — «Ждём поставщика». --}}
                <x-ui.check name="waits_letter" :checked="$vendor->waits_letter">Отдавать менеджеру только после письма поставщика</x-ui.check>
                {{-- Метки по умолчанию (11.10.2026, начальник): черновик вендора получает их сам, у одного предложения их можно
                     снять. Та же связь — «Ставится вендорам» в «Настройках → Метки». --}}
                @php $mine = $vendor->defaultTags->pluck('id')->all(); @endphp
                <div class="field">
                    <span class="field-label">Метки по умолчанию</span>
                    <input type="hidden" name="_tags" value="1">
                    <div class="flex flex-wrap gap-1.5">
                        @foreach (\App\Offers\Tag::orderBy('sort')->get() as $t)
                            <label class="choice choice-tag" style="{{ \App\Offers\Tag::style($t->color) }}"><input type="checkbox" name="tags[]" value="{{ $t->id }}" @checked(in_array($t->id, $mine, true))><span>{{ $t->name }}</span></label>
                        @endforeach
                    </div>
                </div>
                {{-- Филиал для подписания договора (11.11.2026, `Offers\Signing::office`): адрес по умолчанию в шторке слотов, рабочие
                     дни — чипы дней покупателя, часы — проверка времени, контакты — строками в шаге записи. Заполняет и письмо
                     «Договор готов», пока пусто. --}}
                @php $office = $vendor->signing_office ?? []; $officeDays = $office['days'] ?? [1, 2, 3, 4, 5]; @endphp
                <div class="list-head">Подписание договора</div>
                <input type="hidden" name="_office" value="1">
                <div class="fields">
                    <x-ui.field name="office_address" label="Адрес филиала" :value="$office['address'] ?? null" placeholder="Москва, Золоторожский Вал, д. 11, стр. 38"/>
                    <x-ui.field name="office_from" label="Работает с" :value="$office['from'] ?? '09:00'" placeholder="09:00"/>
                    <x-ui.field name="office_to" label="До" :value="$office['to'] ?? '18:00'" placeholder="18:00"/>
                    <x-ui.field name="office_contacts" label="Контакты, по одному в строке" type="textarea" :value="collect($office['contacts'] ?? [])->map(fn ($c) => trim($c['name'].($c['ext'] ? ', вн. '.$c['ext'] : '').($c['phone'] ? ', '.$c['phone'] : ''), ', '))->implode(PHP_EOL)" placeholder="Ткаченко Евгений, вн. 600428"/>
                </div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ([1 => 'пн', 2 => 'вт', 3 => 'ср', 4 => 'чт', 5 => 'пт', 6 => 'сб', 7 => 'вс'] as $d => $name)
                        <label class="choice"><input type="checkbox" name="office_days[]" value="{{ $d }}" @checked(in_array($d, $officeDays))><span>{{ $name }}</span></label>
                    @endforeach
                </div>
                <x-ui.check name="office_by_appointment" :checked="$office['by_appointment'] ?? false">Только по записи</x-ui.check>
                <div class="list-head">Почта</div>
                <div class="fields">
                    <x-ui.field name="mail_account_id" label="Отвечаем с ящика" :options="$accounts" placeholder="Первый активный" :value="$vendor->mail_account_id"/>
                    <x-ui.field name="senders" label="Предложения приходят от: домены и адреса, по одному в строке" type="textarea" :value="implode(PHP_EOL, $vendor->senders ?? [])" placeholder="alfastrah.ru"/>
                    <x-ui.field name="parser" label="Разбор предложений" :options="Parser::options()" :value="$vendor->parser->value"/>
                </div>
                <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
            </form>
        </x-ui.sheet>
    </div>
    <x-ui.segments class="mb-5 mt-5">
        @foreach ($pills as $key => $label)
            <x-ui.seg :href="$base.($key === 'overview' ? '' : '?pill='.$key)" :current="$pill === $key" data-turbo-action="replace">{{ $label }}@if ($key === 'offers' && $offersTotal) <span class="nums">{{ $offersTotal }}</span>@endif @if ($key === 'requests' && $pendingCount)<span class="badge nums">{{ $pendingCount }}</span>@endif</x-ui.seg>
        @endforeach
    </x-ui.segments>
    @include('admin.vendors.'.$pill)
</x-ui.cabinet>
