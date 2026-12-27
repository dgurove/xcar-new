{{-- «Ответить по факту (N)» в стопке писем о вывозе (27.12.2026, `Offers\FactReplies`): поставщик спрашивает «а это вывезли?», система знает.
     Список с готовыми ответами, лишнее снимают, «Отправить» — каждому в свою ветку. --}}
@props(['tasks'])
@php $rows = auth()->user()->canCrmMail() ? \App\Offers\FactReplies::of($tasks) : collect(); @endphp
@if ($rows->count() > 1)
    <div data-controller="sheet" class="fact-replies">
        <button type="button" class="btn btn-s btn-accent w-full" data-action="sheet#open">Ответить по факту ({{ $rows->count() }})</button>
        <x-ui.sheet id="fact-replies" title="Ответить поставщикам">
            <form method="post" action="/tasks/letters" class="flex flex-col gap-4" data-ready>
                @csrf
                <div class="list">
                    @foreach ($rows as $row)
                        <label class="row row-check">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate">{{ $row['offer']->title() }} <span class="text-ink-muted">{{ $row['offer']->car?->claim_ref }}</span></span>
                                <span class="block truncate text-sm text-ink-muted">«{{ $row['words'] }}»</span>
                                <span class="block text-sm">{{ $row['text'] }}</span>
                            </span>
                            <span class="check"><input type="checkbox" name="on[]" value="{{ $row['letter']->id }}" checked></span>
                        </label>
                    @endforeach
                </div>
                <x-ui.sheet-foot>Отправить</x-ui.sheet-foot>
            </form>
        </x-ui.sheet>
    </div>
@endif
