{{-- Выбор человека с созданием на месте (18.10.2026, владелец: «в сделке для ДКП нужно выбрать покупателя, а его ещё нет — и
     приходится идти в кабинет в пользователей, это бред; и так во многом»). Одна шторка на всё приложение: покупатель
     менеджера, исполнитель логиста, логист и водитель админа, заказчик логиста.
     В форме — строка-поле (`variant=field`, в `.fields`) или строка списка (`row`): выбранный аватаром и именем, пусто —
     «Выбрать» лаймом. Шторка постоянной высоты: поиск (от 8), строки `x-people.option`, последней — «+ Новый …»; она
     выезжает второй панелью той же шторки (`x-people.new-pane`, «‹» назад): данными или ссылкой, JSON без перезагрузки,
     готово — данные входа или ссылка тут же, новый встаёт выбранным. `autosubmit` — выбор сразу отправляет форму (ДКП).
     `none` — строка «никто» с пустым значением (исполнитель «Пока никто»). Событие `people:picked` {id, name, address} — для
     соседних полей (заказчик заявки подставляет адрес).
     `only` — без своего списка, одна панель «+ Новый» (кнопка «Добавить покупателя» над списком, строка в списке с галками):
     новый отмеченным в `append` (селектор списка, имя галки — `name`) или `reload` — страница перечитывается; `trigger` —
     вид кнопки: row (строка с плюсом), button (лаймовая кнопка).
     18.11.2026 (владелец про «Кто вывозит»: «в выборе людей нет поиска — самый пиздец», «как в „Кому показывать“»): `search` —
     поле «Найти» всегда, а не от 8; поиск по словам, без «ё» (`people-pick#filter`); у строки `group` — список группами с
     заголовками, группа без совпадений прячется; выбранный — первым в своей группе. --}}
@props(['name', 'label' => null, 'value' => null, 'people' => collect(), 'kind', 'title' => null, 'newLabel' => null, 'link' => false,
    'deal' => null, 'autosubmit' => false, 'none' => null, 'variant' => 'field', 'placeholder' => 'Выбрать', 'required' => false, 'finish' => null,
    'only' => false, 'append' => null, 'reload' => false, 'trigger' => 'row', 'owner' => null, 'open' => false, 'passport' => false, 'search' => null, 'marks' => true,
    'noneHolder' => null, 'noneChosen' => true, 'away' => null, 'kinds' => null])
@php
    $uid = 'pp'.substr(md5($name.$kind.uniqid('', true)), 0, 8);
    $people = collect($people);
    // old() — по точкам: `who[staff]` → `who.staff` (04.12.2026: после ошибки сервера выбранный исполнитель сбрасывался на «Выбрать»).
    $picked = old(trim(preg_replace('/\[([^\]]+)\]/', '.$1', $name), '.'), $value);
    $chosen = $people->first(fn ($p) => (string) $p['id'] === (string) $picked);
    $search ??= $people->count() >= 8;
    // Группы — по полю `group` строк (порядок групп — как пришли); выбранный — первым в своей группе.
    $grouped = $people->contains(fn ($p) => isset($p['group']))
        ? $people->sortBy(fn ($p) => $chosen && (string) $p['id'] === (string) $chosen['id'] ? 0 : 1)->groupBy(fn ($p) => $p['group'] ?? '', preserveKeys: false)
        : null;
    // Один адрес на всех хостах (с 20.11.2026 в CRM не `/settings/people`: там его открыли модератору, `routes/crm.php`).
    $create = '/people';
    $canCreate = \App\Http\PeopleController::allows(auth()->user(), $kind);
    // Держатель гаража заводит покупателя только данными (`User::keepsBuyers`): без «Ссылкой» и «С доступом».
    $dataOnly = $kind === 'buyer' && ! auth()->user()?->isManager() && ! \App\Http\PeopleController::staffForDeal(auth()->user());
    $dataOnly && $link = false;
    $error = $errors->first($name);
    // «Готово» в шторке только «+ Новый» (новый просто в списке); в выборе — «Выбрать»: он встаёт в поле.
    $finish ??= $only ? 'Готово' : 'Выбрать';
    $newLabel ??= match ($kind) { 'buyer' => 'Новый покупатель', 'contractor' => 'Новый исполнитель', 'client' => 'Новый заказчик', 'logist' => 'Новый логист', 'driver' => 'Новый сотрудник', 'depot' => 'Новая стоянка', default => 'Новый' };
@endphp
<div {{ $attributes->class([$variant === 'field' && ! $only ? 'field' : 'contents', 'field-invalid' => $error]) }} data-controller="sheet people-pick"
    data-people-pick-kind-value="{{ $kind }}" data-people-pick-url-value="{{ $create }}" data-people-pick-name-value="{{ $name }}"
    @if ($deal) data-people-pick-deal-value="{{ $deal }}" @endif @if ($owner) data-people-pick-owner-value="{{ $owner }}" @endif @if ($autosubmit) data-people-pick-autosubmit-value="true" @endif
    @if ($away) data-people-pick-away-value="{{ $away }}" @endif
    data-people-pick-placeholder-value="{{ $placeholder }}"
    @if ($only) data-people-pick-only-value="true" @endif @if ($append) data-people-pick-append-value="{{ $append }}" @endif @if ($reload) data-people-pick-reload-value="true" @endif>
    @if ($only)
        @if ($trigger === 'button')
            <button type="button" class="btn btn-accent min-w-0 flex-1" data-action="sheet#open people-pick#add"><x-ui.icon name="add" class="size-5"/> {{ $placeholder }}</button>
        @else
            <button type="button" class="row w-full text-left transition-colors hover:bg-hover" data-action="sheet#open people-pick#add">
                <x-ui.row-icon name="add" tone="accent"/>
                <span class="min-w-0 flex-1">{{ $placeholder }}</span>
            </button>
        @endif
    @elseif ($variant === 'field')
        @if ($label)<span class="field-label">{{ $label }}@if ($required)<x-ui.req/>@endif</span>@endif
        <button type="button" class="field-input people-value" data-action="sheet#open" data-people-pick-target="shown">
            @if ($chosen)<span class="truncate">{{ $chosen['name'] }}</span>@elseif ($noneHolder && $value === null && $noneChosen)<span class="truncate">{{ $none }}</span>@else<span class="text-accent-text">{{ $none && $value === null && ! $noneHolder ? $none : $placeholder }}</span>@endif
            <x-ui.chevron/>
        </button>
    @elseif ($variant === 'pill')
        {{-- Лаймовой пилюлей с карандашом в строке заголовка — «Написать» чатов (22.11.2026, как в Почте): на телефоне кружок без подписи. --}}
        <button type="button" class="btn btn-s btn-accent shrink-0 rounded-full" data-action="sheet#open" aria-label="{{ $placeholder }}"><x-ui.icon name="edit" class="size-4"/><span class="hidden sm:inline">{{ $placeholder }}</span></button>
    @elseif ($variant === 'icon')
        {{-- Круглой лаймовой кнопкой с карандашом рядом с поиском — «Написать» в колонке чатов на ПК (14.12.2026, как значок нового
             сообщения у Telegram). --}}
        <button type="button" class="btn btn-accent btn-round size-10 shrink-0 !p-0" data-action="sheet#open" aria-label="{{ $placeholder }}" title="{{ $placeholder }}"><x-ui.icon name="edit" class="size-5"/></button>
    @elseif ($variant === 'none')
        {{-- Без своей строки: шторку открывает событие (строка «Покупатель» в «Оформлении» сделки, 16.11.2026). --}}
    @else
        {{-- Строкой списка — действие («Выбрать покупателя», «Другой покупатель»): кто выбран, пишет строка над ней. Никого
             нет — лаймовым плюсом, как «Новый покупатель» в шторке (05.11.2026); выбран — тише, это уже не главное. --}}
        @if ($label)
            {{-- С подписью — строкой «Продажи»: «Покупатель — не выбран ›», выбран — «Плательщик — Александр Видов ›» (`x-deal.sale-row`,
                 16.11.2026: плательщик поставщику и плательщик ПРАЙМ — одним видом). --}}
            <x-deal.sale-row :label="$label" :value="$chosen['name'] ?? $placeholder" :tone="$chosen ? null : 'danger'" class="w-full text-left" data-action="sheet#open"/>
        @else
        <button type="button" class="row w-full text-left" data-action="sheet#open">
            @if ($value === null)<x-ui.row-icon name="add" size="s" tone="accent"/>@endif
            <span @class(['min-w-0 flex-1', 'text-accent-text' => $value === null, 'text-sm text-ink-muted' => $value !== null])>{{ $placeholder }}</span>
            <x-ui.chevron/>
        </button>
        @endif
    @endif
    @unless ($only)<input type="hidden" name="{{ $name }}" value="{{ $picked }}" data-people-pick-target="hidden">@endunless
    @if ($error && $variant === 'field')<p class="field-error">{{ $error }}</p>@endif

    <x-ui.sheet :id="$uid" :title="$only ? $newLabel : ($title ?? $label ?? 'Выбор')" :open="$open" class="sheet-steady people-sheet">
        {{-- Шторка стоит внутри чужой формы (вывоз, договор): её списки и «+ Новый …» — не поля той формы (`formFree` в app.js). --}}
        <div @class(['people-panes', 'people-panes--only' => $only]) data-people-pick-target="panes" data-form-free>
            @unless ($only)
            <div class="people-list-pane">
                @if ($search)
                    {{-- Не форма (шторка стоит внутри чужих форм) — вид лупы списков. --}}
                    <div class="toolbar-search search-field mb-3">
                        <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
                        <input type="search" placeholder="{{ $grouped ? 'Найти' : 'Имя или телефон' }}" autocomplete="off" aria-label="Поиск" data-people-pick-target="search" data-action="input->people-pick#filter">
                    </div>
                @endif
                @if ($grouped)
                <div class="flex flex-col gap-4" data-people-pick-target="list">
                    {{-- «+ Новый …» — первой строкой (20.11.2026: модератор не нашёл его под длинным списком покупателей менеджера). --}}
                    @if ($canCreate)
                        <div class="list">
                            <button type="button" class="row w-full text-left" data-people-pick-target="addRow" data-action="people-pick#add">
                                <x-ui.row-icon name="add" size="s" tone="accent"/>
                                <span class="min-w-0 flex-1 text-accent-text">{{ $newLabel }}</span>
                                <x-ui.chevron/>
                            </button>
                        </div>
                    @endif
                    {{-- «Себе» и прочее «никто» — первой строкой над группами («Кому» в «Отдать → В гараж», 25.11.2026). --}}
                    @if ($none)
                        <div class="list">
                            <label class="row row-check people-option" data-people-option data-search-text="{{ str_replace('ё', 'е', mb_strtolower($none)) }}" @if ($noneHolder) data-holder="{{ $noneHolder }}" @endif>
                                <x-ui.row-icon name="person" size="s" tone="muted"/>
                                <span class="min-w-0 flex-1" data-people-name>{{ $none }}</span>
                                <span class="check"><input type="radio" name="_pp_{{ $uid }}" value="" @checked(! $chosen && $noneChosen) data-action="change->people-pick#choose click->people-pick#again"></span>
                            </label>
                        </div>
                    @endif
                    @foreach ($grouped as $group => $rows)
                        <div data-people-group>
                            @if ($group !== '')<div class="list-head">{{ $group }}</div>@endif
                            <div class="list">
                                @foreach ($rows as $p)
                                    <x-people.option :person="$p" :name="'_pp_'.$uid" :checked="$chosen && (string) $chosen['id'] === (string) $p['id']" :mark="$marks"/>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    <p class="text-sm text-ink-muted" data-people-empty hidden>Никого не нашли</p>
                </div>
                @else
                <div class="list" data-people-pick-target="list">
                    @if ($canCreate)
                        <button type="button" class="row w-full text-left" data-people-pick-target="addRow" data-action="people-pick#add">
                            <x-ui.row-icon name="add" size="s" tone="accent"/>
                            <span class="min-w-0 flex-1 text-accent-text">{{ $newLabel }}</span>
                            <x-ui.chevron/>
                        </button>
                    @endif
                    @if ($none)
                        {{-- `noneHolder` — «Себе» как выбор, а не «никто» (08.12.2026, «+ Подтверждение»): обычным текстом, ищется словом, событие с `holder`. --}}
                        <label class="row row-check people-option" data-people-option data-search-text="{{ $noneHolder ? str_replace('ё', 'е', mb_strtolower($none)) : '' }}" @if ($noneHolder) data-holder="{{ $noneHolder }}" @endif>
                            <x-ui.row-icon name="person" size="s" tone="muted"/>
                            <span @class(['min-w-0 flex-1', 'text-ink-muted' => ! $noneHolder]) data-people-name>{{ $none }}</span>
                            <span class="check"><input type="radio" name="_pp_{{ $uid }}" value="" @checked(! $chosen && $noneChosen) data-action="change->people-pick#choose click->people-pick#again"></span>
                        </label>
                    @endif
                    @foreach ($people as $p)
                        <x-people.option :person="$p" :name="'_pp_'.$uid" :checked="$chosen && (string) $chosen['id'] === (string) $p['id']" :mark="$marks"/>
                    @endforeach
                </div>
                @endif
                @if ($people->isEmpty() && ! $none && ! $canCreate)<x-ui.empty class="mt-4">Пока никого нет</x-ui.empty>@endif
            </div>
            @endunless
            @if ($canCreate)
                <div class="people-new-pane" data-new-title="{{ $newLabel }}">
                    <x-people.new-pane :kind="$kind" :link="$link" :uid="$uid" :passport="$passport" :access="! $dataOnly" :kinds="$kinds"/>
                    <span hidden data-people-pick-target="finishLabel">{{ $finish }}</span>
                </div>
            @endif
        </div>
    </x-ui.sheet>
</div>
