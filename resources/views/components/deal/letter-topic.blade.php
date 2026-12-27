{{-- «Это про другое…» у письма поставщика (27.12.2026, `SetLetterTopic`): система поняла письмо не так — назвать тему, и задача уйдёт тому, кто
     её делает. Темы — списком с тем, кому они (`LetterTopic::owner`). --}}
@props(['deal', 'message', 'topic', 'action' => null, 'button' => 'mt-2 block text-sm text-accent-text'])
@php
    use App\Offers\LetterTopic;
    $owners = new \App\Tasks\Owners;
    $who = collect(LetterTopic::cases())->mapWithKeys(fn ($t) => [$t->value => $owners->byKind($t->owner(), $deal->offer->vendor_id)[0] ?? null]);
    $names = \App\Users\User::whereIn('id', $who->filter()->unique())->get()->mapWithKeys(fn ($u) => [$u->id => $u->firstName()]);
@endphp
<div data-controller="sheet" class="contents">
    <button type="button" class="{{ $button }}" data-action="sheet#open">Это про другое…</button>
    <x-ui.sheet :id="'letter-topic-'.$message->id" title="О чём письмо">
        <form method="post" action="{{ $action ?? '/work/deals/'.$deal->id.'/reviews/topic' }}" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="message" value="{{ $message->id }}">
            <div class="list">
                @foreach (LetterTopic::cases() as $t)
                    <label class="row row-check">
                        <span class="min-w-0 flex-1 truncate">{{ $t->short() }}</span>
                        <span class="shrink-0 text-sm text-ink-muted">{{ $names[$who[$t->value]] ?? '' }}</span>
                        <span class="check"><input type="radio" name="topic" value="{{ $t->value }}" @checked($t === $topic)></span>
                    </label>
                @endforeach
            </div>
            <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
