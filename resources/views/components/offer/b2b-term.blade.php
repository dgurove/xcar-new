{{-- Условие B2B, по которому страховая отдала цену (01.12.2026, `Vendors\B2bTerm`, снимок `offers.b2b_term`): строкой под
     закупочной в «Ценах» CRM — «Условия «Buy now»» и тегами что обещано (без переоценок, без торгов, сроки); своё текстом —
     ниже серым. Нет снимка (цену вписали мы или вендор без условий) — ничего. --}}
@props(['offer'])
@php $t = $offer->b2b_term; @endphp
@if (is_array($t) && filled($t['name'] ?? null))
    <div {{ $attributes->merge(['class' => 'flex flex-col gap-1 text-sm']) }}>
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-ink-muted">Условия</span>
            <span>«{{ $t['name'] }}»</span>
            @foreach (\App\Vendors\B2bTerm::promises($t) as $tag)<span class="tag">{{ $tag }}</span>@endforeach
        </div>
        @if (filled($t['note'] ?? null))<p class="text-ink-muted">{{ $t['note'] }}</p>@endif
    </div>
@endif
