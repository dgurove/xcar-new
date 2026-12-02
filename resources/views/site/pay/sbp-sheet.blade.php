{{-- Шторка «Оплата по СБП» (02.12.2026, владелец: «как сделали бы нормальные люди» — как Ozon, WB, ЮKassa): «Оплатить» по СБП
     не уводит со страницы (`pay_controller`). Телефон — список банков НСПК (`SbpBanks`) с поиском; нажатие открывает приложение
     банка ссылкой попытки, шторка ждёт оплату: банк, «Открыть …», «Другой банк». Компьютер — QR попытки и сумма. Оплата пришла
     (опрос `/pay/{code}/status`) — страница перечитывается на «Оплачено». Поясняющих фраз нет (владелец: нейрослоп). --}}
<x-ui.sheet id="pay-sbp" title="Оплата по СБП" class="pay-sbp" data-pay-target="dialog">
    {{-- Панели меняются сдвигом, высота шторки едет плавно (`pay#show`, владелец: «как Apple Pay»). --}}
    <div class="pay-sbp-panes">
    <div data-pay-target="banks" hidden>
        {{-- Поиск не уезжает: листается шторка, «Найти банк» липнет под заголовком (`--pay-bar` ставит `pay#show`). --}}
        <div class="pay-bank-search-wrap">
            <label class="pay-bank-search">
                <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
                <input type="search" placeholder="Найти банк" autocomplete="off" enterkeyhint="search" data-pay-target="search" data-action="input->pay#search">
            </label>
        </div>
        <div class="list pay-banks" data-pay-target="list">
            @foreach (\App\Billing\Acquiring\SbpBanks::all() as $bank)
                <button type="button" class="row pay-bank" data-schema="{{ $bank['schema'] }}" data-name="{{ $bank['name'] }}" @if ($bank['web'] ?? null) data-web="{{ $bank['web'] }}" @endif data-action="pay#pick">
                    <span class="pay-bank-logo" aria-hidden="true">{{ mb_substr($bank['name'], 0, 1) }}<img src="/pay/banks/{{ $bank['schema'] }}.png" alt="" width="36" height="36" loading="lazy"></span>
                    <span class="min-w-0 flex-1 truncate text-left">{{ $bank['name'] }}</span>
                    <x-ui.chevron/>
                </button>
            @endforeach
        </div>
        <p class="py-6 text-center text-ink-muted" data-pay-target="none" hidden>Не нашли</p>
    </div>
    {{-- Ждём оплату (03.12.2026, владелец выбрал «как карточка в App Store»): иконка банка, название, крутилка iOS «Ждём оплату»,
         справа пилюля «Открыть» (если приложение закрыли), под линией «Другой банк ›». Без суммы, получателя, колец и крупного
         заголовка — до того был логотип 72 по центру и две большие кнопки («кринж», «не Apple Pay way»). --}}
    <div class="pay-sbp-wait" data-pay-target="wait" hidden>
        <div class="pay-wait-app">
            <span class="pay-bank-logo pay-bank-logo--app" aria-hidden="true"><span data-pay-target="bankLetter"></span><img alt="" width="64" height="64" data-pay-target="bankLogo"></span>
            <span class="pay-wait-tx">
                <h3 data-pay-target="bankName"></h3>
                <span class="pay-wait-st"><span class="pay-spokes" aria-hidden="true">@for ($i = 0; $i < 8; $i++)<i style="--i: {{ $i }}"></i>@endfor</span>Ждём оплату</span>
            </span>
            <a href="#" class="pay-open-pill" data-pay-target="open" data-action="pay#reopen">Открыть</a>
        </div>
        {{-- Приложение не открылось (03.12.2026: банка нет на телефоне или его сборка не знает ссылку; `pay#missed`; владелец выбрал
             вариант Б) — QR этой оплаты: сохранить и оплатить по QR из галереи в приложении любого банка. Долгое нажатие на картинку —
             то же «Скачать». «Ждём оплату» над ним не меняется: красное «Не открылось» владелец счёл враждебным. --}}
        <div class="pay-wait-missed" data-pay-target="missed" data-controller="qr-file" data-qr-file-name-value="QR оплаты по СБП.png" hidden>
            <span class="pay-wait-q">Приложение не открывается?</span>
            <img alt="QR-код оплаты по СБП" width="148" height="148" data-pay-target="saveQr" data-qr-file-target="image">
            <button type="button" class="pay-wait-save" data-action="qr-file#share"><x-ui.icon name="download" class="size-[17px]"/>Скачать QR-код</button>
        </div>
        <button type="button" class="pay-wait-other" data-action="pay#banks"><span>Другой банк</span><x-ui.chevron/></button>
    </div>
    {{-- Компьютер (владелец выбрал макет «как Apple Pay»): не оплата, а переход на телефон — призыв заголовком, сумма, QR на эту
         же страницу со знаком XCAR в центре, крутилка «Ждём оплату», «Отмена». --}}
    <div class="pay-sbp-qr" data-pay-target="qr" hidden>
        <h3 class="pay-qr-title">Отсканируйте QR-код на мобильном устройстве</h3>
        <span class="pay-qr-sum nums">{{ \App\Support\Money::exact($amount) }}</span>
        <span class="pay-qr-card"><span data-pay-target="code"></span><span class="pay-qr-logo" aria-hidden="true"><img src="/pwa/site/icon-192.png" alt="" width="44" height="44"></span></span>
        <span class="pay-qr-wait"><span class="pay-spin" aria-hidden="true"></span>Ждём оплату</span>
        <button type="button" class="btn btn-quiet btn-block" data-action="sheet#close">Отмена</button>
    </div>
    {{-- Оплата пришла — «Готово», как у Apple Pay: та же живая отметка, что на экране «Оплачено», через 1,5 с — он сам. --}}
    <div class="pay-sbp-done" data-pay-target="done" hidden>
        <span class="pay-mark-big pay-mark-big--ok">
            <span class="pay-mark-ring" aria-hidden="true"></span>
            <svg class="pay-mark-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
        </span>
        <h3 class="pay-done-title">Оплачено</h3>
        <span class="pay-qr-sum nums">{{ \App\Support\Money::exact($amount) }}</span>
    </div>
    </div>
</x-ui.sheet>
