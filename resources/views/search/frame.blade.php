{{-- Ответ во фрейм поиска: тот же id, что у запросившего фрейма — тело раздела `search-body` или список шапки ПК `global-search`. --}}
@php($frame = (string) request()->header('Turbo-Frame'))
<turbo-frame id="{{ $frame }}">@include('search.body', ['frame' => $frame])</turbo-frame>
