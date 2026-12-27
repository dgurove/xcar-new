{{-- Лента «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): машины карточками, свежие сверху. Первые — сразу, прочие — своим фреймом, когда до
     них долистали (18 переписок целиком на проде рисовались 4,5 с). «Прочитаны все» — только под последней: кнопки, что закрывает не читая,
     наверху нет (владелец: «а не просто скипать не читая»). --}}
<turbo-frame id="read-letters-{{ $whose }}">
    @php $ids = $cars->flatMap(fn ($c) => $c['letters']->pluck('id')); @endphp
    @if ($cars->isEmpty())
        <x-ui.empty>Все письма прочитаны</x-ui.empty>
    @else
        <div class="flex flex-col lg:gap-2">
            @foreach ($cars as $car)
                @php $line = $loop->first ? '' : 'max-lg:hairline'; @endphp
                @if ($loop->index < 4)
                    <x-task.letter-card :card="\App\Offers\ReadLetters::card($car['offer'], $car['letters'], auth()->user())" :class="$line"/>
                @else
                    <turbo-frame id="read-letter-{{ $car['offer']->id }}" class="block {{ $line }}" loading="lazy" src="/tasks/letters/{{ $car['offer']->number }}?letters={{ $car['letters']->pluck('id')->implode(',') }}"><div class="surface-group mail-pane min-h-96" data-detail-key="{{ $car['offer']->number }}"><x-ui.skeleton :rows="4"/></div></turbo-frame>
                @endif
            @endforeach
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
