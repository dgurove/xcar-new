{{-- «Изменить» вендора — одна шторка по группам: основное, реквизиты, договор, хранение, заявки и письма парковки,
     после приёма. Открывается кнопкой в ряду заголовка (событие vendor-form:open). Почта продажи — в CRM.
     07.10.2026: поля строками (.fields), кнопка .sheet-foot. --}}
@php use App\Vendors\Kind; use App\Billing\Cadence; @endphp
<div data-controller="sheet" data-action="vendor-form:open@window->sheet#open" class="contents">
    <x-ui.sheet id="vendor-form" title="Вендор" wide tall>
        <form method="post" action="{{ $base }}" enctype="multipart/form-data" class="flex flex-col gap-3">
            @csrf @method('put')
            <x-vendor.logo-field :vendor="$vendor"><x-ui.field name="name" label="Название" :value="$vendor->name" required/></x-vendor.logo-field>
            <div class="fields">
                <x-ui.field name="kind" label="Тип" :options="Kind::options()" :value="$vendor->kind->value"/>
            </div>
            <x-ui.check name="is_active" :checked="$vendor->is_active">Работаем</x-ui.check>
            {{-- Реквизиты — поля его контрагента (`vendors.party_id`, 29.10.2026): других реквизитов у вендора нет. --}}
            @php $party = $vendor->party; @endphp
            <div class="list-head">Реквизиты</div>
            <div class="fields">
                <x-ui.field name="party[name]" id="party-name" label="Юрлицо" :value="$party?->name"/>
                <x-ui.field name="party[inn]" id="party-inn" label="ИНН" :value="$party?->inn"/>
                <x-ui.field name="party[kpp]" id="party-kpp" label="КПП" :value="$party?->kpp"/>
                <x-ui.field name="party[legal_address]" id="party-legal_address" label="Юр. адрес" :value="$party?->legal_address"/>
                <x-ui.field name="party[bank_name]" id="party-bank_name" label="Банк" :value="$party?->bank_name"/>
                <x-ui.field name="party[account]" id="party-account" label="Расчётный счёт" :value="$party?->account"/>
                <x-ui.field name="party[corr_account]" id="party-corr_account" label="Корр. счёт" :value="$party?->corr_account"/>
                <x-ui.field name="party[bik]" id="party-bik" label="БИК" :value="$party?->bik"/>
                <x-ui.field name="party[payment_purpose]" id="party-payment_purpose" label="Назначение платежа" :value="$party?->payment_purpose"/>
            </div>
            <div class="list-head">Договор</div>
            <div class="fields">
                <x-ui.field name="agreement_number" label="Номер" :value="$vendor->agreement_number"/>
                <x-ui.field name="agreement_date" label="Дата" type="date" :value="$vendor->agreement_date?->toDateString()"/>
                <x-ui.field name="agreement_until" label="Действует до" type="date" :value="$vendor->agreement_until?->toDateString()"/>
                <x-ui.field name="payment_days" label="Оплата, раб. дней" :value="$vendor->payment_days"/>
                {{-- Эвакуация — своим счётом по своему договору (у СОГАЗа — № Э/2/23/3351); пусто — по основному. --}}
                <x-ui.field name="tow_agreement_number" label="Договор эвакуации, номер" :value="$vendor->tow_agreement_number" placeholder="Как основной"/>
                <x-ui.field name="tow_agreement_date" label="Договор эвакуации, дата" type="date" :value="$vendor->tow_agreement_date?->toDateString()"/>
                <x-ui.field name="act_form" label="Акт к счёту" :options="\App\Billing\ActForm::options()" :value="($vendor->act_form ?? \App\Billing\ActForm::Report)->value"/>
            </div>
            <div class="list-head">Хранение</div>
            {{-- Опоздавший покупатель платит только там, где так в договоре: срок за счёт вендора вписывают на самой ТС,
                 множитель нужен только при этой галке. --}}
            <div class="buyer-rule flex flex-col gap-3">
                <div class="fields">
                    <x-ui.field name="storage_payer" label="Платит" :options="['vendor' => 'Вендор', 'owner' => 'Страхователь', 'nobody' => 'Никто']" :value="$vendor->storage_payer"/>
                    <x-ui.field name="billing_cadence" label="Счёт" :options="Cadence::options()" :value="$vendor->billing_cadence->value"/>
                    <x-ui.field name="park_seller" label="Счета от" :options="\App\Billing\Seller::options()" :value="($vendor->park_seller ?? \App\Billing\Seller::Park)->value"/>
                    <x-ui.field name="home_yard_id" label="Парковка" :options="['' => 'По контакту'] + $yards->all()" :value="$vendor->home_yard_id"/>
                </div>
                {{-- Документы по ЭДО (04.12.2026): финальные счёт и акт — «Подписали в ЭДО», не письмом. --}}
                <x-ui.check name="billing_edo" :checked="$vendor->billing_edo">Документы по ЭДО</x-ui.check>
                <x-ui.check name="buyer_pays_late" :checked="$vendor->buyer_pays_late">Опоздавший покупатель платит</x-ui.check>
                <div class="fields" data-late><x-ui.field name="buyer_rate_multiplier" label="Множитель, × прайс" :value="\App\Support\Qty::format($vendor->buyer_rate_multiplier)"/></div>
                <x-ui.check name="release_without_payment" :checked="$vendor->release_without_payment">Выдавать без оплаты</x-ui.check>
                <x-ui.check name="release_by_qr" :checked="$vendor->release_by_qr">Выдача по QR</x-ui.check>
                <x-ui.check name="auto_sale" :checked="$vendor->auto_sale">Сразу в продажу</x-ui.check>
            </div>
            <div class="list-head">Заявки на приёмку</div>
            <div class="fields">
                <x-ui.field name="park_senders" label="Приходят от: домены и адреса, по одному в строке" type="textarea" :value="implode(PHP_EOL, $vendor->park_senders ?? [])" placeholder="alfastrah.ru"/>
                <x-ui.field name="report_template_id" label="Письмо о приёме" :options="$templates" placeholder="«Приём на парковку»" :value="$vendor->report_template_id"/>
                <x-ui.field name="refusal_template_id" label="Письмо об отказе" :options="$templates" placeholder="«Отказ от получения»" :value="$vendor->refusal_template_id"/>
            </div>
            <div class="list-head">После приёма присылаем</div>
            <div class="flex flex-wrap gap-1.5">
                @foreach ($docs as $doc)
                    <label class="choice"><input type="checkbox" switch name="intake_docs[]" value="{{ $doc->value }}" @checked(in_array($doc->value, old('intake_docs', $vendor->intake_docs ?? []), true))><span>{{ $doc->label() }}</span></label>
                @endforeach
            </div>
            {{-- Отчёт о приёме: какие документы уходят сканами вместе с фото (слоты формы отчёта, `x-park.report-form`). --}}
            <div class="list-head">В отчёт о приёме — документы</div>
            <div class="flex flex-wrap gap-1.5">
                @foreach (\App\Park\ReportDoc::listed() as $doc)
                    <label class="choice"><input type="checkbox" switch name="intake_report_docs[]" value="{{ $doc->value }}" @checked(in_array($doc->value, old('intake_report_docs', $vendor->intake_report_docs ?? []), true))><span>{{ $doc->label() }}</span></label>
                @endforeach
            </div>
            <div class="fields">
                <x-ui.field name="intake_note" label="Что ещё просит" type="textarea" :value="$vendor->intake_note"/>
                <x-ui.field name="notes" label="Заметки" type="textarea" :value="$vendor->notes"/>
            </div>
            <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
        </form>
        @if (! $vendor->offers()->exists() && ! $vendor->vehicles()->exists())
            <form method="post" action="{{ $base }}" class="mt-3" data-turbo-confirm="Удалить вендора?">@csrf @method('delete')<x-ui.button variant="danger" block>Удалить</x-ui.button></form>
        @endif
    </x-ui.sheet>
</div>
