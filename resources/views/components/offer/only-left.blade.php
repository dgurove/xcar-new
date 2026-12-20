{{-- Срок «только вам» тому, у кого эксклюзив (`Offer::onlyYouUntil`; 19.12.2026, Роман по Hongyan 908 2612145551: видел общий срок
     приёма «осталось 9 д» и думал, что у него 10 дней, а «только ему» кончилось 19.12): таймер до конца эксклюзива красным тоном
     «только вам» вместо общего «осталось…». word — слово перед отсчётом («только вам ещё»), пустое — голое число; plain — без вида карточки (ячейка таблицы). --}}
@props(['until', 'word' => 'только вам ещё', 'plain' => false])
<span {{ $attributes->merge(['class' => ($plain ? '' : 'card-when ').'nums text-danger']) }}><x-ui.icon name="deadline" class="size-[1.2em]"/><span data-controller="timer" data-timer-until-value="{{ $until->toIso8601String() }}" data-timer-done-value="открыто всем" data-timer-soft data-timer-coarse-value="true" data-timer-word-value="{{ $word }}">{{ \App\Support\Ago::left($until, $word) }}</span></span>
