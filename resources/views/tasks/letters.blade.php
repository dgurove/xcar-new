{{-- Лента «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): письма целиком, новые сверху. «Прочитаны все» — только под последним:
     кнопки, что закрывает не читая, наверху нет (владелец: «а не просто скипать не читая»). --}}
<turbo-frame id="read-letters-{{ $whose }}">
    @if ($cards->isEmpty())
        <x-ui.empty>Все письма прочитаны</x-ui.empty>
    @else
        <div class="read-feed">
            @foreach ($cards as $card)<x-task.letter-card :card="$card"/>@endforeach
            @if ($cards->count() > 1)
                <form method="post" action="/tasks/letters/read" class="read-all">
                    @csrf
                    @foreach ($cards as $card)<input type="hidden" name="letters[]" value="{{ $card['letter']->id }}">@endforeach
                    <button class="btn btn-s btn-quiet">Прочитаны все ({{ $cards->count() }})</button>
                </form>
            @endif
        </div>
    @endif
</turbo-frame>
