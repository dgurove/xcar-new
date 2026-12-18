{{-- «Попросить новый документ об оплате» (18.12.2026, `AskPaymentProof`): причина строкой с галкой (слова уйдут менеджеру) или своими
     словами, «Попросить» — менеджеру в чат просьба с «Приложить». Уже просили — что просили, серой фразой, и можно попросить заново. --}}
@props(['id', 'deal', 'asked' => null])
@php
    $why = \App\Offers\Actions\AskPaymentProof::WHY;
    $pick = old('pick', $why[0]);
@endphp
<x-ui.sheet :id="$id" title="Новый документ об оплате">
    <form method="post" action="/work/deals/{{ $deal->id }}/payment-proof/ask" class="flex flex-col gap-4" data-controller="reveal">
        @csrf
        @if ($asked)
            <p class="text-sm text-ink-muted">Уже просили {{ \App\Support\Ago::at($asked->created_at, true, words: false) }}, «{{ $asked->text }}»</p>
        @endif
        <div class="list">
            @foreach ($why as $w)
                <label class="row row-check">
                    <span class="min-w-0 flex-1">{{ $w }}</span>
                    <span class="check"><input type="radio" name="pick" value="{{ $w }}" @checked($pick === $w) data-action="reveal#pick"></span>
                </label>
            @endforeach
            <label class="row row-check">
                <span class="min-w-0 flex-1">Своими словами</span>
                <span class="check"><input type="radio" name="pick" value="other" @checked($pick === 'other') data-action="reveal#pick"></span>
            </label>
        </div>
        <div class="fields fields-stack" data-reveal-target="pane" data-reveal-key="other" @if ($pick !== 'other') hidden @endif>
            <x-ui.field name="note" :id="$id.'-note'" label="Что не так" :value="old('note')" :sheet="$id"/>
        </div>
        @error('why')<div class="text-sm text-danger">{{ $message }}</div>@enderror
        <x-ui.sheet-foot>Попросить</x-ui.sheet-foot>
    </form>
</x-ui.sheet>
