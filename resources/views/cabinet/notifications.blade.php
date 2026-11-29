{{-- «Уведомления»: в кабинете CRM и сайта — экран кабинета; в XCAR Tasks (29.11.2026) — дом приложения: «Уведомления» и аватар
     в одном ряду, без «назад», лента уже колонки. --}}
@if (\App\Notifications\TasksView::here())
    <x-ui.shell title="Уведомления" :heading="false" :back="false" narrow>
        <div class="title-row title-row--app"><h1 class="head-title text-xl sm:text-2xl">Уведомления</h1><span class="ml-auto shrink-0"><x-ui.me-menu/></span></div>
        <div class="flex min-w-0 flex-col gap-4">
            @include('cabinet.notifications-feed')
        </div>
    </x-ui.shell>
@else
    <x-ui.cabinet title="Уведомления">
        @include('cabinet.notifications-feed')
    </x-ui.cabinet>
@endif
