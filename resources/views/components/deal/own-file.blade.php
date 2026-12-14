{{-- Свой файл менеджера строкой (04.12.2026, владелец: «должны видеть, что прикреплено, и убирать / добавлять»): документ об оплате,
     подписанный договор — имя как приложил, когда, нажатие открывает. «⋯» — «Убрать» красным с «Вы уверены?» (`RemoveManagerFile`);
     уже нельзя (повели дальше, ушёл поставщику) — серой строкой, почему. `action` — DELETE этого файла. --}}
@props(['media', 'deal', 'action'])
@php
    use App\Workflow\Actions\RemoveManagerFile;
    $name = \App\Media\WebpJpeg::name(\App\Media\DocName::of($media));
    $ext = strtolower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));
    $refusal = RemoveManagerFile::refusal($deal, $media);
    $text = 'Файл «'.$name.'» уберётся'.(! $refusal && RemoveManagerFile::returnsStep($deal, $media) ? ', и сделка снова будет ждать этот документ' : '');
@endphp
<x-ui.file :name="$name.($ext && ! str_ends_with(mb_strtolower($name), '.'.$ext) ? '.'.$ext : '')" :href="'/files/'.$media->id" :mime="$media->mime_type" :bytes="$media->size" :size="\App\Support\Ago::at($media->created_at, true, words: false)" {{ $attributes }}>
    <x-ui.more :id="'own-file-'.$media->id" label="Действия с файлом" class="more-pill--bare">
        @if ($refusal)
            <span class="menu-item cursor-default text-ink-muted" role="menuitem" aria-disabled="true"><x-ui.icon name="chat" class="size-5"/>{{ $refusal }}</span>
        @else
            <form method="post" action="{{ $action }}" @foreach (\App\Offers\Warnings::attrs($text, 'Да, убрать', danger: true) as $k => $v) @if ($v !== null) {{ $k }}="{{ $v }}" @endif @endforeach>@csrf @method('delete')
                <button class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="delete" class="size-5"/>Убрать</button>
            </form>
        @endif
    </x-ui.more>
</x-ui.file>
