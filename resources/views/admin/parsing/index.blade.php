{{-- «Настройки → Парсинг» (`Admin\ParsingController`, 08.11.2026): машины, у которых источники спорят, — карточкой на машину
     (`admin/parsing/car`). Пилюли — по полю с числом машин; пусто — одна фраза. --}}
<x-ui.cabinet title="Парсинг">
    <x-ui.segments>
        <x-ui.seg href="/settings/parsing" :current="! $field">Все <span class="nums">{{ $total }}</span></x-ui.seg>
        @foreach ($counts as $f => $n)
            <x-ui.seg :href="'/settings/parsing?field='.$f" :current="$field === $f">{{ \App\Cars\Sources\Values::title($f) }} <span class="nums">{{ $n }}</span></x-ui.seg>
        @endforeach
    </x-ui.segments>
    <div class="mt-4 flex flex-col gap-2" id="list">
        @forelse ($cars as $item)
            @include('admin.parsing.car', ['item' => $item, 'only' => $field])
        @empty
            <x-ui.empty>Источники нигде не спорят</x-ui.empty>
        @endforelse
    </div>
</x-ui.cabinet>
