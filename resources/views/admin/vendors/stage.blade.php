@php
    use App\Workflow\{Track, WaitsFor, DeadlineSource, Asks, Actor};
    use App\Offers\{OfferState, CarPlace};
    $w = $workflow;
    $back = "/settings/vendors/{$w->vendor_id}?pill=routes&track={$w->track->value}";
    $m = $stage->limit_minutes;
    [$limitValue, $limitUnit] = $m === null ? [null, 'hours'] : ($stage->limit_workdays ? [intdiv($m, 1440), 'workdays'] : ($m % 1440 === 0 ? [$m / 1440, 'days'] : ($m % 60 === 0 ? [$m / 60, 'hours'] : [$m, 'minutes'])));
    $source = old('deadline_source', $stage->deadline_source?->value ?? 'own');
    $occupied = $stage->exists ? \App\Workflow\Actions\RetimeStage::occupied($stage) : 0;
    $types = ['text' => 'Строка', 'number' => 'Число', 'date' => 'Дата', 'textarea' => 'Текст'];
@endphp
<x-ui.cabinet :title="$stage->exists ? $stage->name : 'Новый этап'" :back="[$w->vendor->name, $back]">
    {{-- На телефоне это имя уже стоит заголовком экрана (h1 кабинета), на ПК h1 нет — только тут. --}}
    <h2 class="text-xl max-md:hidden">{{ $stage->exists ? $stage->name : 'Новый этап' }}</h2>
    <form method="post" action="{{ $stage->exists ? '/settings/workflows/stages/'.$stage->id : '/settings/workflows/'.$w->id.'/stages' }}" id="stage-form" class="flex flex-col gap-4" data-controller="save-bar" data-save-bar-dirty-value="{{ $errors->any() || ! $stage->exists ? 'true' : 'false' }}">
        @csrf @if ($stage->exists) @method('put') @endif

        <x-ui.card title="Этап" data-controller="reveal">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field name="name" label="Название" :value="$stage->name" required class="sm:col-span-2"/>
                <x-ui.field name="block_id" label="Блок" :options="$w->blocks->pluck('name', 'id')" :value="$stage->block_id"/>
                <x-ui.field name="waits_for" label="Чей ход" :options="WaitsFor::options()" :value="$stage->waits_for?->value" data-action="change->reveal#choose"/>
                {{-- «Кто делает» (13.12.2026): задача шага «Ждём нас», у которого нет своего вида дела (`App\Tasks\Owners`); никого — по
                     «Кто что делает», «Всё нераспределённое». Только у хода «Ждём нас». --}}
                <div class="sm:col-span-2" data-reveal-target="pane" data-reveal-key="us" @if (($stage->waits_for?->value ?? 'us') !== 'us') hidden @endif>
                    <div class="field-label mb-2">Кто делает</div>
                    <input type="hidden" name="performer_ids[]" value="">
                    <x-task.people :staff="\App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get()" name="performer_ids" :value="old('performer_ids', $stage->performer_ids ?? [])" none="По «Кто что делает»"/>
                </div>
                @if ($w->track === Track::Sale)
                    <x-ui.field name="offer_state" label="Что становится с предложением" :options="collect(OfferState::options())->except(OfferState::Garage->value)" placeholder="Не меняется" :value="$stage->offer_state?->value"/>
                @else
                    <x-ui.field name="car_place" label="Где ТС" :options="CarPlace::options()" placeholder="Не меняется" :value="$stage->car_place?->value"/>
                @endif
            </div>
        </x-ui.card>

        {{-- Срок (19.01.2027): «Откуда срок» открывает своё поле (`reveal#choose`): свой — «Сколько ждём» с рабочими днями и галкой
             «Применить к N сделкам на этапе» (`RetimeStage`); срок приёма — сколько дней приёма, если его возобновят; срок страховой
             — ничего. Все сроки разом — «Настройки → Таймеры». --}}
        <x-ui.card title="Срок" data-controller="reveal">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field name="deadline_source" label="Откуда срок" :options="DeadlineSource::options()" :value="$source" data-action="change->reveal#choose"/>
                <div class="field" data-reveal-target="pane" data-reveal-key="own" @if ($source !== 'own') hidden @endif>
                    <label class="field-label" for="f-limit_value">Сколько ждём</label>
                    <div class="flex gap-2">
                        <input id="f-limit_value" name="limit_value" value="{{ old('limit_value', $limitValue) }}" class="field-input" inputmode="numeric" placeholder="—">
                        <select name="limit_unit" class="field-input !w-auto">
                            @foreach (['minutes' => 'мин', 'hours' => 'ч', 'days' => 'дн', 'workdays' => 'раб. дн'] as $k => $l)<option value="{{ $k }}" @selected(old('limit_unit', $limitUnit) === $k)>{{ $l }}</option>@endforeach
                        </select>
                    </div>
                    @error('limit_value')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field" data-reveal-target="pane" data-reveal-key="bids_close" @if ($source !== 'bids_close') hidden @endif>
                    <label class="field-label" for="f-limit_days">Приём при возобновлении, дн</label>
                    <input id="f-limit_days" name="limit_value" value="{{ old('limit_value', $m ? max(1, intdiv($m, 1440)) : null) }}" class="field-input" inputmode="numeric" placeholder="3">
                    <input type="hidden" name="limit_unit" value="days">
                </div>
                @if ($occupied)
                    <div class="sm:col-span-2" data-reveal-target="pane" data-reveal-key="own" @if ($source !== 'own') hidden @endif>
                        <input type="hidden" name="retime" value="0">
                        <x-ui.check name="retime" :checked="true">Новый срок и {{ $occupied }} {{ \App\Support\Plural::of($occupied, ['сделке', 'сделкам', 'сделкам']) }} на этапе</x-ui.check>
                    </div>
                @endif
            </div>
        </x-ui.card>

        @if ($w->track === Track::Sale)
        <x-ui.card title="Просьба к менеджеру" data-controller="repeater">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field name="ask_title" label="Заголовок" :value="$stage->ask_title" placeholder="Нужно подтвердить сделку" class="sm:col-span-2"/>
                <x-ui.field name="ask_text" label="Текст уведомления" type="textarea" :value="$stage->ask_text" class="sm:col-span-2"/>
                <x-ui.field name="asks" label="Что приложить" :options="Asks::options()" :value="$stage->asks?->value ?? 'nothing'"/>
            </div>
            <div class="mt-4 flex flex-col gap-2" data-repeater-target="list">
                @foreach ($fields as $i => $field)
                    <div class="flex gap-2" data-row>
                        <input type="hidden" name="fields[{{ $i }}][key]" value="{{ $field['key'] ?? '' }}">
                        <input name="fields[{{ $i }}][label]" value="{{ $field['label'] ?? '' }}" class="field-input flex-1" placeholder="Подпись поля">
                        <select name="fields[{{ $i }}][type]" class="field-input !w-auto">@foreach ($types as $k => $l)<option value="{{ $k }}" @selected(($field['type'] ?? 'text') === $k)>{{ $l }}</option>@endforeach</select>
                        <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                    </div>
                @endforeach
            </div>
            <template data-repeater-target="template">
                <div class="flex gap-2" data-row>
                    <input name="fields[__i__][label]" class="field-input flex-1" placeholder="Подпись поля">
                    <select name="fields[__i__][type]" class="field-input !w-auto">@foreach ($types as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                    <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                </div>
            </template>
            <x-ui.button type="button" variant="ghost" size="sm" class="mt-2" data-action="repeater#add"><x-ui.icon name="add" class="size-4"/> Поле менеджера</x-ui.button>
        </x-ui.card>

        @if ($templates->isNotEmpty())
        <x-ui.card title="Письмо вендору">
            <x-ui.field name="template_id" label="Шаблон" :options="$templates" placeholder="Не пишем" :value="$stage->template_id"/>
        </x-ui.card>
        @endif
        @endif

        <x-ui.card title="Что вписываем мы на входе" data-controller="repeater">
            <div class="flex flex-col gap-2" data-repeater-target="list">
                @foreach ($staffFields as $i => $field)
                    <div class="flex gap-2" data-row>
                        <input type="hidden" name="staff_fields[{{ $i }}][key]" value="{{ $field['key'] ?? '' }}">
                        <input name="staff_fields[{{ $i }}][label]" value="{{ $field['label'] ?? '' }}" class="field-input flex-1" placeholder="Подпись поля">
                        <select name="staff_fields[{{ $i }}][type]" class="field-input !w-auto">@foreach ($types as $k => $l)<option value="{{ $k }}" @selected(($field['type'] ?? 'text') === $k)>{{ $l }}</option>@endforeach</select>
                        <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                    </div>
                @endforeach
            </div>
            <template data-repeater-target="template">
                <div class="flex gap-2" data-row>
                    <input name="staff_fields[__i__][label]" class="field-input flex-1" placeholder="Подпись поля">
                    <select name="staff_fields[__i__][type]" class="field-input !w-auto">@foreach ($types as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                    <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                </div>
            </template>
            <x-ui.button type="button" variant="ghost" size="sm" class="mt-2" data-action="repeater#add"><x-ui.icon name="add" class="size-4"/> Поле</x-ui.button>
        </x-ui.card>

        <x-ui.card title="Исходы" data-controller="repeater">
            <div class="flex flex-col gap-3" data-repeater-target="list">
                @foreach ($exits as $i => $exit)
                    <div class="box-nested grid gap-2 sm:grid-cols-[1fr_auto]" data-row>
                        @if (!empty($exit['id']))<input type="hidden" name="exits[{{ $i }}][id]" value="{{ $exit['id'] }}">@endif
                        <input name="exits[{{ $i }}][label]" value="{{ $exit['label'] ?? '' }}" class="field-input" placeholder="Надпись на кнопке">
                        <div class="flex gap-2">
                            <select name="exits[{{ $i }}][actor]" class="field-input !w-auto">@foreach (Actor::options() as $k => $l)<option value="{{ $k }}" @selected(($exit['actor'] ?? 'staff') === $k)>{{ $l }}</option>@endforeach</select>
                            <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                        </div>
                        <select name="exits[{{ $i }}][to_stage_id]" class="field-input sm:col-span-2">
                            <option value="">Куда ведёт</option>
                            @foreach ($targets as $id => $label)<option value="{{ $id }}" @selected((string) ($exit['to_stage_id'] ?? '') === (string) $id)>{{ $label }}</option>@endforeach
                        </select>
                        <input name="exits[{{ $i }}][confirm]" value="{{ $exit['confirm'] ?? '' }}" class="field-input sm:col-span-2" placeholder="Вопрос перед нажатием, если нужен">
                    </div>
                @endforeach
            </div>
            <template data-repeater-target="template">
                <div class="box-nested grid gap-2 sm:grid-cols-[1fr_auto]" data-row>
                    <input name="exits[__i__][label]" class="field-input" placeholder="Надпись на кнопке">
                    <div class="flex gap-2">
                        <select name="exits[__i__][actor]" class="field-input !w-auto">@foreach (Actor::options() as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                        <button type="button" class="btn btn-ghost px-2 text-ink-muted" data-action="repeater#remove" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button>
                    </div>
                    <select name="exits[__i__][to_stage_id]" class="field-input sm:col-span-2">
                        <option value="">Куда ведёт</option>
                        @foreach ($targets as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                    <input name="exits[__i__][confirm]" class="field-input sm:col-span-2" placeholder="Вопрос перед нажатием, если нужен">
                </div>
            </template>
            <x-ui.button type="button" variant="ghost" size="sm" class="mt-3" data-action="repeater#add"><x-ui.icon name="add" class="size-4"/> Исход</x-ui.button>
        </x-ui.card>
    </form>

    <x-ui.action-bar>
        <x-ui.button form="stage-form" class="min-w-0 flex-1" data-save-bar-button data-save-bar="stage-form" hidden>{{ (! $stage->exists) ? 'Сохранить' : 'Сохранить изменения' }}</x-ui.button>
        @if ($stage->exists)
            <form method="post" action="/settings/workflows/stages/{{ $stage->id }}" data-turbo-confirm="Удалить этап «{{ $stage->name }}»?">@csrf @method('delete')<x-ui.button variant="danger"><x-ui.icon name="delete" class="size-5"/></x-ui.button></form>
        @endif
    </x-ui.action-bar>
</x-ui.cabinet>
