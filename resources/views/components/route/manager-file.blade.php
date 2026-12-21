{{-- Файл, что прислал менеджер, — под пунктом шага (`x-route.step-check`, 01.12.2026, владелец: «должен отображаться именно документ,
     который он прикрепил»; «у файлов иконки — квадраты со скруглёнными углами»): `x-ui.file` — значок типа, имя как прислали
     (`DocName`), под ним кто и когда; `note` — состояние пункта перед ними («пришёл, проверьте», 05.12.2026). «⋯» — «Не тот файл…»: шторка с причиной, «Удалить и попросить заново» (`RejectManagerFile`); над ним — пункты слота `menu`
     («Перенести в оплату ООО «ПРАЙМ»…» у документа об оплате, `x-route.path`). --}}
@props(['media', 'deal', 'note' => null, 'noteTone' => 'muted'])
@php
    $name = \App\Media\DocName::of($media);
    $ext = strtolower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));
    // Кто приложил (11.12.2026, владелец: «должно быть подписано, кто приложил и во сколько»): `by` у файла (с 11.12.2026), у файла
    // просьбы шага без него — менеджер сделки, у старого файла сделки — по строке «Истории» «Подписанный договор приложил …» в ту же минуту.
    $byId = (int) $media->getCustomProperty('by');
    $by = match (true) {
        $byId > 0 => \App\Users\User::find($byId)?->name,
        $media->model instanceof \App\Workflow\Requirement => $deal->buyer?->name,
        default => \App\Users\User::find(\App\Offers\OfferEvent::where('offer_id', $deal->offer_id)->where('payload->text', 'like', 'Подписанный договор приложил%')
            ->whereBetween('created_at', [$media->created_at->copy()->subMinute(), $media->created_at->copy()->addMinute()])->value('user_id'))?->name,
    };
    $sub = trim(($by ? $by.', ' : '').\App\Support\Ago::at($media->created_at, true, words: false), ', ');
    $id = 'reject-file-'.$media->id;
    $can = auth()->user()?->canEditDeals() && $deal->isActive();
    $askWhat = $media->collection_name === 'signed_contract' || ($media->model instanceof \App\Workflow\Requirement && $media->model->stage?->aboutContract()) ? 'Это не договор' : 'Это не тот документ';
@endphp
<x-ui.file :name="$name.($ext && ! str_ends_with(mb_strtolower($name), '.'.$ext) ? '.'.$ext : '')" :href="'/files/'.$media->id" :mime="$media->mime_type" :bytes="$media->size" :size="$sub" :note="$note" :note-tone="$noteTone" {{ $attributes }}>
    @if ($can)
        <x-ui.more :id="'file-more-'.$media->id" label="Действия с файлом" class="more-pill--bare">
            @isset($menu){{ $menu }}@endisset
            {{-- «Удалить» без просьбы заново — у файла сделки (11.12.2026, владелец: «возможность удалять или удалять и просить заново»);
                 файл просьбы шага убирают только «Не тот файл…»: им шаг пройден, удаление возвращает его к менеджеру. --}}
            @if ($media->collection_name === 'signed_contract')
                <form method="post" action="/work/deals/{{ $deal->id }}/signed/{{ $media->id }}" class="contents" data-turbo-confirm="Удалить файл «{{ $name }}»?">
                    @csrf @method('DELETE')
                    <button type="submit" class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="delete" class="size-5"/>Удалить</button>
                </form>
            @endif
            <button type="button" class="menu-item is-next w-full text-danger" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}:open"><x-ui.icon name="cancel" class="size-5"/>Не тот файл, попросить заново</button>
        </x-ui.more>
    @endif
</x-ui.file>
@if ($can)
    <div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
        <x-ui.sheet :id="$id" title="Не тот файл">
            <form data-ready method="post" action="/work/deals/{{ $deal->id }}/files/{{ $media->id }}/reject" class="flex flex-col gap-4">
                @csrf
                <x-ui.file :name="$name" :mime="$media->mime_type" :bytes="$media->size" :size="$sub"/>
                <div class="fields"><x-ui.field name="reason" :id="$id.'-reason'" label="Что не так" :value="$askWhat" required/></div>
                <p class="text-sm text-ink-muted">Файл удалится, шаг снова будет ждать его от менеджера. Ему в чат уйдёт причина и просьба приложить ещё раз</p>
                <div class="sheet-foot"><button type="submit" class="btn btn-danger btn-block">Удалить и попросить заново</button></div>
            </form>
        </x-ui.sheet>
    </div>
@endif
