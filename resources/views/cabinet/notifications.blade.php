{{-- «Уведомления»: в кабинете CRM и сайта — экран кабинета; в XCAR Tasks (29.11.2026) — дом приложения, без «назад», лента уже
     колонки. Заголовок с кнопками — в самой ленте, один на все. --}}
@if (\App\Notifications\TasksView::here())
    <x-ui.shell title="Уведомления" :heading="false" :back="false" narrow>
        <div class="flex min-w-0 flex-col gap-4">
            @include('cabinet.notifications-feed')
        </div>
    </x-ui.shell>
@else
    <x-ui.cabinet title="Уведомления" :heading="false">
        @include('cabinet.notifications-feed')
    </x-ui.cabinet>
@endif
