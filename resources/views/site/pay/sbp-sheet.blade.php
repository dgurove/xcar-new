{{-- Шторка «Оплата по СБП» (02.12.2026, владелец: «как сделали бы нормальные люди» — как Ozon, WB, ЮKassa): «Оплатить» по СБП
     не уводит со страницы (`pay_controller`). Телефон — список банков НСПК (`SbpBanks`) с поиском; нажатие открывает приложение
     банка ссылкой попытки, шторка ждёт оплату: банк, «Открыть …», «Другой банк». Компьютер — QR попытки и сумма. Оплата пришла
     (опрос `/pay/{code}/status`) — страница перечитывается на «Оплачено». Поясняющих фраз нет (владелец: нейрослоп). --}}
<x-ui.sheet id="pay-sbp" title="Оплата по СБП" class="pay-sbp" data-pay-target="dialog">
    <div data-pay-target="banks" hidden>
        <label class="pay-bank-search">
            <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
            <input type="search" placeholder="Найти банк" autocomplete="off" enterkeyhint="search" data-pay-target="search" data-action="input->pay#search">
        </label>
        <div class="list pay-banks" data-pay-target="list">
            @foreach (\App\Billing\Acquiring\SbpBanks::all() as $bank)
                <button type="button" class="row pay-bank" data-schema="{{ $bank['schema'] }}" data-name="{{ $bank['name'] }}" data-action="pay#pick">
                    <span class="pay-bank-logo" aria-hidden="true">{{ mb_substr($bank['name'], 0, 1) }}<img src="/pay/banks/{{ $bank['schema'] }}.png" alt="" width="36" height="36" loading="lazy"></span>
                    <span class="min-w-0 flex-1 truncate text-left">{{ $bank['name'] }}</span>
                    <x-ui.chevron/>
                </button>
            @endforeach
        </div>
        <p class="py-6 text-center text-ink-muted" data-pay-target="none" hidden>Не нашли</p>
    </div>
    <div class="pay-sbp-wait" data-pay-target="wait" hidden>
        <span class="flex items-center justify-center gap-3"><span class="pay-bank-logo pay-bank-logo--big" aria-hidden="true"><span data-pay-target="bankLetter"></span><img alt="" width="40" height="40" data-pay-target="bankLogo"></span><span class="text-lg" data-pay-target="bankName"></span></span>
        <span class="pay-waiting"><span class="pay-waiting-dot" aria-hidden="true"></span>Ждём оплату</span>
        <a href="#" class="btn btn-accent btn-block" data-pay-target="open">Открыть</a>
        <button type="button" class="text-accent-text" data-action="pay#banks">Другой банк</button>
    </div>
    <div class="pay-sbp-qr" data-pay-target="qr" hidden>
        <span class="pay-sum nums">{{ \App\Support\Money::exact($amount) }}</span>
        <span class="pay-qr-code pay-qr-code--on" data-pay-target="code"></span>
        <span class="pay-waiting"><span class="pay-waiting-dot" aria-hidden="true"></span>Ждём оплату</span>
    </div>
</x-ui.sheet>
