{{-- Лента «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): машины карточками, свежие сверху. «Прочитаны все» — только под последней:
     кнопки, что закрывает не читая, наверху нет (владелец: «а не просто скипать не читая»). --}}
<turbo-frame id="read-letters-{{ $whose }}">
    @php $ids = $cards->flatMap(fn ($c) => $c['letters']->pluck('id')); @endphp
    @if ($cards->isEmpty())
        <x-ui.empty>Все письма прочитаны</x-ui.empty>
    @else
        <div class="flex flex-col lg:gap-2">
            @foreach ($cards as $card)<x-task.letter-card :card="$card" :class="$loop->first ? '' : 'max-lg:hairline'"/>@endforeach
            @if ($ids->count() > 1)
                <form method="post" action="/tasks/letters/read" class="flex justify-center p-4">
                    @csrf
                    @foreach ($ids as $id)<input type="hidden" name="letters[]" value="{{ $id }}">@endforeach
                    <button class="btn btn-s btn-quiet">Прочитаны все ({{ $ids->count() }})</button>
                </form>
            @endif
        </div>
    @endif
</turbo-frame>
