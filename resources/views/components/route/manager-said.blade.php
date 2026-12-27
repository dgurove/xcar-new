{{-- Что ответил менеджер на вопрос поставщика (27.12.2026, `ReplyReview::managerSaid`) — рядом с письмом, чтобы ответить его словами. --}}
@props(['review'])
@php $said = $review->managerSaid(); @endphp
@if ($said->isNotEmpty())
    <p class="mt-2 text-sm text-ink-muted">Менеджер ответил, <span class="nums">{!! \App\Support\Ago::html($said->last()->created_at, true, words: false) !!}</span></p>
    @foreach ($said as $m)
        <p class="step-letter-words">{{ trim((string) $m->text) !== '' ? $m->text : 'Прислал файлы' }}</p>
    @endforeach
@else
    <p class="mt-2 text-sm text-ink-muted">Менеджеру показали <span class="nums">{!! \App\Support\Ago::html($review->asked_at, true, words: false) !!}</span>, ответа нет</p>
@endif
