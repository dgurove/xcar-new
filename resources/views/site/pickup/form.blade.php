{{-- Анкета по ссылке от страховой — по шагам, как настройка в iOS 26 (21.12.2026, владелец выбрал вариант «В» по макетам
     `notes/mockups/park-qr-steps-*-2026-12-21.html`): один вопрос на экран, крупный заголовок, «Далее» внизу под пальцем,
     «‹» стеклянным кружком. Собственник (`kind=intake`): кто привезёт, собственник или представитель, водитель (только если
     везёт водитель), день. Покупатель (`release`): кто заберёт, день. После подтверждения страховой покупатель меняет
     только день. Шаги переключает `stepper_controller` без перезагрузки; ошибка сервера открывает шаг с полем. Согласие —
     строкой над «Получить QR-код». Дальше — QR-код на экране и на почте, страховой — кто приедет. --}}
@php
    $intake = $kind === 'intake';
    $today = now()->startOfDay();
    $who = old('who', $pass ? ($pass->driver_name ? 'driver' : 'self') : null);
    $day = old('pickup_on', $pass?->pickup_on?->toDateString());
    $submit = $pass ? 'Сохранить' : 'Получить QR-код';
    // ФИО из пропуска — по полям: фамилия, имя, остальное — отчество.
    $fio = function (string $field) use ($pass): array {
        $w = preg_split('/\s+/u', trim((string) $pass?->{$field}), 3, PREG_SPLIT_NO_EMPTY);

        return [$w[0] ?? null, $w[1] ?? null, $w[2] ?? null];
    };
@endphp
<x-pickup.layout :title="$intake ? 'Въезд на стоянку' : 'Получение ТС'" :photo="$photo" :name="$vehicle->titleWithYear()" :own-nav="! $closed">
    @if ($closed)
        <div class="pickup-closed"><x-ui.icon name="done-circle" class="size-6 text-closed"/><span>{{ $intake ? 'ТС уже на стоянке' : 'ТС уже не на стоянке' }}</span></div>
    @else
        <form method="post" action="{{ $path }}" class="pickup-form" data-controller="stepper" data-stepper-submit-value="{{ $submit }}" data-action="input->stepper#refresh change->stepper#refresh">
            @csrf
            <input type="text" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
            <input type="hidden" name="consent" value="1">
            <x-pickup.nav class="pickup-form-nav">
                <x-slot:back><button type="button" class="pickup-back" data-stepper-target="back" data-action="stepper#back" aria-label="Назад" hidden><x-ui.icon name="back" class="size-5"/></button></x-slot:back>
                <x-slot:trailing><span class="pickup-count" data-stepper-target="count" hidden></span></x-slot:trailing>
            </x-pickup.nav>

            @unless ($dateOnly)
                @if ($intake)
                    <section class="pickup-step" data-stepper-target="step">
                        <h1 class="pickup-title">Кто привезёт ТС?</h1>
                        <div class="list mt-5">
                            @foreach (['self' => 'Привезу сам', 'driver' => 'Привезёт водитель'] as $value => $label)
                                <label class="row row-check pickup-pick"><span class="min-w-0 flex-1">{{ $label }}</span><span class="check"><input type="radio" name="who" value="{{ $value }}" @checked($who === $value) data-rule="choice"></span></label>
                            @endforeach
                        </div>
                    </section>
                    <section class="pickup-step" data-stepper-target="step" hidden>
                        <h1 class="pickup-title">Собственник или представитель</h1>
                        <div class="list mt-5">
                            @include('site.pickup.field', ['name' => 'last_name', 'label' => 'Фамилия', 'type' => 'text', 'auto' => 'family-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[0], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'first_name', 'label' => 'Имя', 'type' => 'text', 'auto' => 'given-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[1], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'middle_name', 'label' => 'Отчество', 'type' => 'text', 'auto' => 'additional-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[2], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'phone', 'label' => 'Телефон', 'type' => 'tel', 'auto' => 'tel', 'rule' => 'phone', 'placeholder' => '+7', 'extra' => 'inputmode="tel"'])
                            @include('site.pickup.field', ['name' => 'email', 'label' => 'Почта', 'type' => 'email', 'auto' => 'email', 'rule' => 'email', 'placeholder' => 'Сюда придёт QR-код', 'extra' => 'inputmode="email" autocapitalize="none" spellcheck="false"'])
                        </div>
                    </section>
                    <section class="pickup-step" data-stepper-target="step" data-step-if="driver" hidden>
                        <h1 class="pickup-title">Водитель</h1>
                        <div class="list mt-5">
                            @include('site.pickup.field', ['name' => 'driver_last_name', 'label' => 'Фамилия', 'type' => 'text', 'auto' => 'off', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('driver_name')[0], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'driver_first_name', 'label' => 'Имя', 'type' => 'text', 'auto' => 'off', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('driver_name')[1], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'driver_middle_name', 'label' => 'Отчество', 'type' => 'text', 'auto' => 'off', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('driver_name')[2], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'driver_phone', 'label' => 'Телефон', 'type' => 'tel', 'auto' => 'off', 'rule' => 'phone', 'placeholder' => '+7', 'extra' => 'inputmode="tel"'])
                        </div>
                    </section>
                @else
                    <section class="pickup-step" data-stepper-target="step">
                        <h1 class="pickup-title">Кто заберёт ТС?</h1>
                        <div class="list mt-5">
                            @include('site.pickup.field', ['name' => 'last_name', 'label' => 'Фамилия', 'type' => 'text', 'auto' => 'family-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[0], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'first_name', 'label' => 'Имя', 'type' => 'text', 'auto' => 'given-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[1], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'middle_name', 'label' => 'Отчество', 'type' => 'text', 'auto' => 'additional-name', 'rule' => 'word', 'placeholder' => '', 'given' => $fio('name')[2], 'extra' => 'autocapitalize="words"'])
                            @include('site.pickup.field', ['name' => 'phone', 'label' => 'Телефон', 'type' => 'tel', 'auto' => 'tel', 'rule' => 'phone', 'placeholder' => '+7', 'extra' => 'inputmode="tel"'])
                            @include('site.pickup.field', ['name' => 'email', 'label' => 'Почта', 'type' => 'email', 'auto' => 'email', 'rule' => 'email', 'placeholder' => 'Сюда придёт QR-код', 'extra' => 'inputmode="email" autocapitalize="none" spellcheck="false"'])
                        </div>
                    </section>
                @endif
            @endunless

            <section class="pickup-step" data-stepper-target="step" @unless ($dateOnly) hidden @endunless>
                <h1 class="pickup-title">{{ $intake ? 'Дата принятия ТС' : 'Дата выдачи ТС' }}</h1>
                <input type="hidden" name="pickup_on" value="{{ $day }}" data-stepper-target="day" data-rule="day">
                <div class="pickup-cal mt-5 @error('pickup_on') is-invalid @enderror">
                    <calendar-date class="date-cal" locale="ru-RU" first-day-of-week="1" format-weekday="short" value="{{ $day }}"
                        min="{{ $today->toDateString() }}" max="{{ $today->copy()->addMonths(6)->toDateString() }}" data-stepper-target="cal" data-action="change->stepper#pick focusday->stepper#month">
                        <x-ui.icon slot="previous" name="back" class="size-5" aria-label="Прошлый месяц"/>
                        <x-ui.icon slot="next" name="next" class="size-5" aria-label="Следующий месяц"/>
                        <span slot="heading" class="pickup-month" data-stepper-target="month"></span>
                        <calendar-month></calendar-month>
                    </calendar-date>
                    <p class="form-row-error pickup-day-error" data-stepper-target="dayError" @unless ($errors->has('pickup_on')) hidden @endunless>{{ $errors->first('pickup_on') ?: 'Нужна дата' }}</p>
                </div>
                @if ($vehicle->destination())<div class="list mt-5"><x-pickup.yard :yard="$vehicle->destination()"/></div>@endif
            </section>

            <div class="pickup-foot">
                @unless ($pass)<p class="pickup-legal" data-stepper-target="legal" hidden>Нажимая «Получить QR-код», даю <a href="/consent" target="_blank" class="text-accent-text">согласие на обработку персональных данных</a></p>@endunless
                <button type="submit" class="btn btn-accent pickup-next" data-stepper-target="next" data-action="stepper#next">Далее</button>
                @if ($pass)<a href="{{ $path }}" class="pickup-quiet">Назад к QR-коду</a>@endif
            </div>
        </form>
    @endif
</x-pickup.layout>
