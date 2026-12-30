{{-- Письма без ТС (30.12.2026, `UnhandledController`): тема, почему кричит (если по письму не видно), последние письма
     переписки строками (`x-mail.unhandled-letter`) и три решения: «Не про ТС», «Привязать», «Завести». --}}
<turbo-frame id="unhandled-list">
    <x-ui.flash-stream/>
    @php $base = '/live/letters'; @endphp
    <div data-print="{{ \App\Mail\Unhandled::print($items) }}">
        @forelse ($rows as $row)
            @php
                $open = $errors->any() && (int) old('thread') === $row->thread?->id;
                $settle = in_array($row->kind, ['letter', 'chain', 'foreign', 'stuck'], true) && ($row->thread || $row->kind === 'chain');
            @endphp
            <section class="unhandled-item" data-controller="unhide">
                <h3 class="unhandled-title">{{ $row->title() }}</h3>
                @if ($why = $row->why())<p class="text-sm text-danger">{{ $why }}</p>@endif
                @if ($row->messages()->isNotEmpty())
                    <div class="unhandled-letters mt-2">
                        @foreach ($row->messages()->sortByDesc('date_at')->take(5) as $m)<x-mail.unhandled-letter :message="$m" :base="$base"/>@endforeach
                    </div>
                @endif
                <div class="unhandled-acts">
                    @if ($settle)
                        <form method="post" action="{{ $base }}/{{ $row->kind }}/{{ $row->id }}/settle" class="contents">@csrf<x-ui.button variant="secondary" size="sm">{{ $row->kind === 'foreign' ? 'Это та же ТС' : 'Не про ТС' }}</x-ui.button></form>
                    @elseif ($row->kind === 'spam')
                        <form method="post" action="{{ $base }}/spam/{{ $row->id }}/settle" class="contents">@csrf<x-ui.button variant="secondary" size="sm">Просмотрено</x-ui.button></form>
                    @endif
                    @if ($row->kind === 'letter')
                        <x-ui.button type="button" variant="secondary" size="sm" data-action="unhide#show" data-unhide-target="trigger" :hidden="$open">Привязать</x-ui.button>
                    @endif
                    @if (in_array($row->kind, ['letter', 'chain'], true))
                        @php $enroll = $row->enroll(); @endphp
                        @if ($enroll['method'] === 'get')
                            <x-ui.button size="sm" :href="$enroll['url']" data-turbo="false">Завести</x-ui.button>
                        @else
                            <form method="post" action="{{ $enroll['url'] }}" class="contents" data-turbo="false">@csrf<x-ui.button size="sm">Завести</x-ui.button></form>
                        @endif
                    @elseif ($row->kind === 'foreign')
                        <form method="post" action="{{ $base }}/{{ $row->thread->id }}/unlink" class="contents">@csrf<x-ui.button size="sm">Отвязать</x-ui.button></form>
                    @elseif ($row->kind === 'stuck')
                        <form method="post" action="{{ $row->base() }}/messages/{{ $row->id }}/parse" class="contents" data-turbo="false">@csrf<x-ui.button size="sm">Прочитать снова</x-ui.button></form>
                    @elseif ($row->kind === 'draft')
                        <x-ui.button size="sm" :href="$row->offer->crmUrl()" data-turbo="false">Разобрать</x-ui.button>
                    @elseif ($row->kind === 'box')
                        <x-ui.button size="sm" :href="\App\Support\Surface::Crm->url('/settings/mailboxes/'.$row->account->slug)" data-turbo="false">Открыть ящик</x-ui.button>
                    @endif
                </div>
                @if ($row->kind === 'letter')
                    <form method="post" action="{{ $base }}/{{ $row->thread->id }}/link" class="letter-link-form" data-unhide-target="block" @unless ($open) hidden @endunless>
                        @csrf
                        @if ($row->park())
                            <div class="min-w-0 flex-1"><x-ui.combobox name="vehicle_id" :id="'vehicle-'.$row->id" label="ТС на парковке" :url="$base.'/cars'" :old="$open"/></div>
                        @else
                            <x-ui.field name="number" :id="'number-'.$row->id" label="Номер предложения или убытка" :value="$open ? old('number') : null" span="flex-1"/>
                        @endif
                        <x-ui.button size="sm">Привязать</x-ui.button>
                    </form>
                @endif
            </section>
        @empty
            <x-ui.empty>Все письма разобраны</x-ui.empty>
        @endforelse
        @if ($more)<p class="mt-4 text-sm text-ink-muted">и ещё {{ $more }}</p>@endif
    </div>
    {{-- Разобрали последнее — кнопка гаснет и окно закрывается этим же ответом. --}}
    <x-mail.unhandled-streams/>
</turbo-frame>
