{{-- Страница сделки менеджера (01.12.2026, `Offers\Debts`): из-за неё заморожен аккаунт — плашка над ходом сделки: что сделать
     и сколько ещё сделок держат заморозку. Белая плашка со значком в ледяном кружке, без заливки (правило кита). --}}
@props(['deal'])
@php
    $user = auth()->user();
    $all = $user && $deal->buyer_id === $user->id ? \App\Offers\Debts\Freezes::of($user) : collect();
    $mine = $all->where('deal_id', $deal->id);
    $rest = $all->reject(fn ($f) => $f->deal_id === $deal->id)->pluck('deal_id')->unique()->count();
@endphp
@if ($mine->isNotEmpty())
    <div {{ $attributes->class('box flex items-start gap-3') }}>
        <span class="ice-line-dot"><x-ice.flake class="size-[18px]"/></span>
        <span class="min-w-0 flex-1">
            <span class="block font-medium">Из-за этой сделки аккаунт заморожен</span>
            @foreach ($mine as $f)
                <span class="mt-0.5 block text-sm text-ink-muted">{{ \App\Offers\Debts\Freezes::checking($f) ? 'Оплата на проверке' : 'Нужно: '.mb_strtolower(mb_substr(\App\Users\Wording::mine($f->task), 0, 1)).mb_substr(\App\Users\Wording::mine($f->task), 1) }}</span>
            @endforeach
            @if ($rest)<a href="/deals" class="mt-1 inline-flex items-center text-sm text-ink-muted">Ещё {{ $rest }} {{ \App\Support\Plural::of($rest, ['сделка', 'сделки', 'сделок']) }}<x-ui.icon name="chevron-right" class="size-3.5"/></a>@endif
        </span>
    </div>
@endif
