{{-- «Ваш аккаунт заморожен» (01.12.2026, владелец выбрал из макетов вариант Б «Ледяная глыба» и «самая долгая и ещё N»):
     окно поверх всего у замороженного менеджера на сайте (`Freezes::here`, шелл). Падает куском льда: трещины, блик, внутри
     снег, снизу растут сосульки; за окном идёт снег. Открывается само раз на новый набор заморозок (отпечаток `print` в
     localStorage), по flash `ice` (сервер не пустил подтверждение, `DebtFreezeGate`) и по нажатию на лёд (`.ice-zone`,
     `[data-ice-open]`). Сделка — самая долгая, нажатие — её страница; «и ещё N» — «Сделки», где эти сверху. --}}
@php
    $user = auth()->user();
    $s = \App\Offers\Debts\Freezes::summary($user);
@endphp
@if ($s)
    @php
        $top = $s['top'];
        $offer = $top->offer;
        $since = $top->waiting_since ?? $top->frozen_at;
    @endphp
    <div class="contents" data-controller="ice" data-ice-print-value="{{ $s['print'] }}" @if (session('ice')) data-ice-now-value="1" @endif>
        <dialog class="ice" data-ice-target="dialog" data-action="cancel->ice#cancel" aria-labelledby="ice-title">
            <canvas class="ice-snow" data-ice-target="snow" aria-hidden="true"></canvas>
            <div class="ice-card" data-ice-target="card">
                <span class="ice-glass" aria-hidden="true"><canvas data-ice-target="inner"></canvas><svg class="ice-cracks" data-ice-target="cracks"></svg></span>
                <span class="ice-cube" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="4.5" y="10.5" width="15" height="10" rx="3" fill="currentColor" fill-opacity=".15"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/><circle cx="12" cy="15.5" r="1.4" fill="currentColor"/></svg>
                </span>
                <h2 id="ice-title" class="ice-title">Ваш аккаунт заморожен</h2>
                <p class="ice-lead">Подтверждать предложения можно будет, когда будут закрыты долги по сделкам</p>
                @if ($offer && $top->deal)
                    <a href="{{ $top->deal->href() }}" class="ice-debt">
                        <span class="row-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="44px"/></span>
                        <span class="min-w-0">
                            <span class="block truncate font-medium">{{ $offer->titleWithYear() }}</span>
                            <span class="ice-task">{{ $s['checking'] ? 'Оплата на проверке' : \App\Users\Wording::mine($top->task) }}</span>
                        </span>
                        @if ($since)<span class="ice-since nums">{{ \App\Support\Ago::since($since, hours: true) }}</span>@endif
                    </a>
                @endif
                @if ($s['more'] > 0)
                    <a href="/deals" class="ice-more">и ещё {{ $s['more'] }} {{ \App\Support\Plural::of($s['more'], ['сделка', 'сделки', 'сделок']) }}<x-ui.icon name="chevron-right" class="size-3.5"/></a>
                @endif
                <button type="button" class="ice-ok" data-action="ice#close">Понял</button>
                <span class="ice-icicles" aria-hidden="true"><svg data-ice-target="icicles"></svg></span>
            </div>
        </dialog>
    </div>
@endif
