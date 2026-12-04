{{-- 09.11.2026 (владелец: «с вёрсткой пиздец»): в строке заголовка — только действия; сумма — строкой фактов под названием,
     файлы — плашкой «Документы» (`closing-side`), иначе строка переносилась второй строкой вправо.
     Действия документа в строке заголовка страницы (05.11.2026, владелец: «шапку вообще убрать: там 4 кнопки и сумма,
     номер, без НДС и сколько — необязательно; компактно, чтобы спокойно смотреть содержание»): сумма, «Отправить» и
     «Отправили сами» (у отправленного — «Оплачен» и «Отправить снова»; «Отправить» сначала спрашивает — `closing-send`), файлы счёта и акта (просмотр в шторке документов,
     скачать — в её полосе), «···». Состояние — словом у заголовка (`closing-page`). --}}
@php
    use App\Support\Money; use App\Support\Ago; use App\Billing\InvoiceState;
    $d = $doc; $i = $invoice; $manage = auth()->user()->canManagePark();
    $shown = $i ?? $draft;
    $monthWord = mb_strtolower($d->month->translatedFormat($d->month->isSameYear(now()) ? 'F' : 'F Y'));
    $closingKey = $d->month->format('Y-m').'|'.$d->group;
    $mailUrl = $d->live() ? '/mail/new?'.http_build_query(['closing' => $closingKey]) : '/mail/new?invoice='.$i->id;
    $reviseMail = $d->drift && $i->paid == 0 && $d->group ? '/mail/new?'.http_build_query(['closing' => $closingKey, 'replaces' => $i->id]) : null;
    $issued = $i && $i->state === InvoiceState::Issued;
    // Документы по ЭДО (04.12.2026, `vendors.billing_edo`, Альфа Москва — Сергей подписывает сам): финальное письмо страховой не
    // предлагается, вместо «Отправили сами» — «Подписали в ЭДО» (день, номер; `sent_via = edo`).
    $edo = (bool) $d->vendor?->billing_edo;
    $fixLabel = $edo ? 'Подписали в ЭДО' : 'Отправили сами';
@endphp
@if ($manage && in_array($d->state, ['send', 'review', 'answered'], true) && $d->live())
    @include('park.money.closing-send', ['label' => $edo ? 'На сверку' : 'Отправить', 'class' => 'btn btn-s btn-accent', 'edo' => $edo, 'accountant' => (bool) $d->group && ! str_starts_with((string) $d->what, 'покупатель') && (bool) $shown?->vat])
    <span data-controller="sheet" class="contents">
        <button type="button" class="btn btn-s btn-quiet" data-action="sheet#open"><x-ui.icon name="check" class="size-4"/>{{ $fixLabel }}</button>
        <x-ui.sheet :id="'fix-'.$d->key" :title="$fixLabel">@include('park.money.closing-fix', ['replaces' => null, 'edo' => $edo])</x-ui.sheet>
    </span>
@elseif ($manage && in_array($d->state, ['accountant', 'upd'], true))
    {{-- У бухгалтера на УПД (04.12.2026): пришёл ответ с PDF — «Отправить страховой» лаймовая, письмо с его УПД, нашим счётом и
         актом (`?upd=1`), отправка ставит `sent_at`; ещё не пришёл — та же кнопка серой, без УПД. --}}
    @php $insurerMail = '/mail/new?'.http_build_query(['closing' => $closingKey, 'replaces' => $i->id, 'send' => 'both'] + ($d->state === 'upd' ? ['upd' => 1] : [])); @endphp
    <button type="button" class="btn btn-s {{ $d->state === 'upd' ? 'btn-accent' : 'btn-quiet' }}" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $insurerMail }}"><x-ui.icon name="send" class="size-4"/>Отправить страховой</button>
    <span data-controller="sheet" class="contents">
        <button type="button" class="btn btn-s btn-quiet" data-action="sheet#open"><x-ui.icon name="check" class="size-4"/>Отправили сами</button>
        <x-ui.sheet :id="'fix-a-'.$d->key" title="Отправили страховой сами">@include('park.money.closing-fix', ['replaces' => $i])</x-ui.sheet>
    </span>
@elseif ($manage && $d->state === 'resend')
    {{-- Исправлен сам по датам ТС, страховой не ушёл (`ReviseAfterDates`): «Отправить» — письмо с файлами этой редакции,
         отправка ставит `sent_at` (`FixClosingDocument`). --}}
    @include('park.money.closing-send', ['label' => $edo ? 'На сверку' : 'Отправить исправленный', 'class' => 'btn btn-s btn-accent', 'edo' => $edo, 'mailUrl' => '/mail/new?'.http_build_query(['closing' => $closingKey, 'replaces' => $i->id])])
    <span data-controller="sheet" class="contents">
        <button type="button" class="btn btn-s btn-quiet" data-action="sheet#open"><x-ui.icon name="check" class="size-4"/>{{ $fixLabel }}</button>
        <x-ui.sheet :id="'fix-r-'.$d->key" :title="$edo ? 'Исправленный подписали в ЭДО' : 'Исправленный отправили сами'">@include('park.money.closing-fix', ['replaces' => $i, 'edo' => $edo])</x-ui.sheet>
    </span>
@elseif ($manage && $i)
    @if ($issued)
        <span data-controller="sheet" class="contents">
            <button type="button" class="btn btn-s btn-accent" data-action="sheet#open"><x-ui.icon name="check" class="size-4"/>Оплачен</button>
            <x-ui.sheet :id="'paid-'.$i->id" :title="'Оплата по счёту '.$i->label()"><x-billing.pay-form :invoice="$i" :action="'/money/invoices/'.$i->id.'/payments'" :sources="$sources" sheet/></x-ui.sheet>
        </span>
    @endif
    @include('park.money.closing-send', ['label' => 'Отправить снова', 'class' => 'btn btn-s btn-quiet'])
@endif
@include('park.money.closing-menu', ['button' => 'btn btn-s btn-quiet btn-round'])
