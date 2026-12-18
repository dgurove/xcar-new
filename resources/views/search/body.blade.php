{{-- Тело поиска: пустой запрос — история, иначе выдача. --}}
@if ($recents !== null)
    @include('search.recents', ['frame' => $frame])
@else
    @include('search.results', ['frame' => $frame])
@endif
