{{-- Кнопки оплаты ссылкой под вопросом шага в чате (11.12.2026, владелец выбрал В1 из макетов): «Оплатить» — страница оплаты
     (другой хост — полным переходом), «Копировать ссылку» со значком — ссылка в буфер для покупателя. `staff` — сотруднику только
     копирование: платит менеджер, а ссылку переслать могут и сами. Ссылка — `PayOffer::stepLink`. --}}
@props(['link', 'staff' => false])
<div @class(['msg-step-keys', 'is-pay' => ! $staff]) data-controller="copy" data-copy-text-value="{{ $link->url() }}" data-copy-done-value="Ссылка на оплату в буфере">
    @unless ($staff)
        {{-- Новой вкладкой: из установленного приложения (XCAR Chat, CRM) страница другого хоста иначе заменяла бы чат. --}}
        <a href="{{ $link->url() }}" class="btn btn-block msg-step-out" target="_blank" rel="noopener" data-turbo="false">Оплатить</a>
    @endunless
    <button type="button" class="btn btn-block msg-step-icon" data-action="copy#copy"><x-ui.icon name="copy" class="size-4 shrink-0"/>Копировать ссылку</button>
</div>
