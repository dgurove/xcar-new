{{-- Правки страховой к отчёт-акту (04.12.2026, макет владельца: шторка с разделами, без сводок над списком — «нейрослоп»):
     переключатель «Без денег | Сумма | Добавить», строки с галками (галка — сама строка), внизу «Не согласны» (ответ в ветку
     с несогласием по снятым денежным) и «Внести N». Фрейм открывается шторкой у письма (`x-mail.letter`). --}}
@php
    use App\Support\Money;
    $sections = $fix?->sections();
    $names = ['free' => 'Без денег', 'money' => 'Сумма', 'add' => 'Добавить'];
    $first = $sections?->search(fn ($rows) => $rows->isNotEmpty()) ?: 'free';
    $sum = fn (float $d) => ($d > 0 ? '+' : ($d < 0 ? '−' : '')).Money::rub(abs($d));
@endphp
<turbo-frame id="corrections-{{ $message->id }}">
    @if (! $fix || $sections->flatten(1)->isEmpty())
        <p class="py-6 text-center text-ink-muted">{{ $fix ? 'Расхождений с нашим документом нет' : 'Файл не похож на наш отчёт-акт' }}</p>
    @else
        <form method="post" action="/money/corrections/{{ $message->id }}" class="flex flex-col gap-3" data-controller="corrections" data-turbo-frame="_top"
              data-corrections-reply-value="/mail/{{ $message->thread_id }}/reply/{{ $message->id }}" data-corrections-pane-value="reply-pane-{{ $message->id }}">
            @csrf
            <div class="segment">
                @foreach ($names as $key => $label)
                    <label><input type="radio" name="_tab" value="{{ $key }}" @checked($key === $first) data-action="corrections#tab"><span>{{ $label }} <span class="{{ $key === 'money' ? 'text-danger' : 'text-ink-muted' }}">{{ $sections[$key]->count() }}</span></span></label>
                @endforeach
            </div>
            @foreach ($names as $key => $label)
                <div data-corrections-target="pane" data-key="{{ $key }}" @if ($key !== $first) hidden @endif>
                    @forelse ($sections[$key] as $x)
                        @php
                            $v = $x['vehicle'];
                            $bad = $x['kind'] !== 'field' && $x['delta'] < 0;
                            $say = $bad ? $v->titleWithYear().' '.$v->plate.', убыток '.$v->ref.': '.match ($x['kind']) {
                                'remove' => 'хранение по нашим данным, акт выдачи у нас',
                                default => mb_strtolower($x['label']).' '.$x['ours'].' по нашему акту',
                            } : '';
                        @endphp
                        <label class="fix-row {{ $bad ? 'fix-row--bad stripe' : '' }}">
                            <input type="checkbox" name="ids[]" value="{{ $x['id'] }}" class="fix-check" @checked($x['on']) @disabled($x['kind'] === 'remove')
                                   data-action="corrections#count" @if ($bad) data-say="{{ $say }}" @endif>
                            <span class="min-w-0 flex-1">
                                <span class="fix-line">
                                    <span class="truncate">{{ $v->carRecord()->title() ?: $v->plate }}</span>
                                    @if ($x['kind'] === 'field')
                                        <span class="text-sm text-ink-muted">{{ $v->plate }}</span>
                                    @else
                                        <span class="{{ $bad ? 'text-danger' : '' }}">{{ $sum($x['delta']) }}</span>
                                    @endif
                                </span>
                                <span class="fix-line text-sm">
                                    @if ($x['kind'] === 'add')
                                        <span class="text-ink-muted">{{ $v->plate }}</span>
                                        <span class="text-ink-muted">с {{ $x['acc'] ? substr($x['acc'], 0, 5) : $v->accepted_at?->format('d.m') }} по {{ substr($x['theirs'], 0, 5) }}</span>
                                    @elseif ($x['kind'] === 'remove')
                                        <span class="text-ink-muted">Убрать из документа</span>
                                        <a href="/cars/{{ $v->id }}" class="text-accent-text" data-turbo-frame="_top">Карточка ТС</a>
                                    @else
                                        <span class="text-ink-muted">{{ $x['label'] }}</span>
                                        <span>@if (filled($x['ours']))<s class="text-ink-muted">{{ $x['ours'] }}</s> @endif{{ $x['theirs'] }}</span>
                                    @endif
                                </span>
                                @if ($x['kind'] === 'add' && $x['stored'])
                                    <span class="tag mt-1.5 text-urgent">у нас на стоянке</span>
                                @endif
                                @if ($x['proof'] ?? null)
                                    <span class="fix-line mt-1 text-sm">
                                        <x-ui.doc :doc="$x['proof']" class="min-w-0 truncate underline decoration-line">{{ $x['proof']['name'] ?? 'Наш акт' }}</x-ui.doc>
                                        @if ($bad)<span class="text-danger">не сходится</span>@endif
                                    </span>
                                @endif
                            </span>
                        </label>
                    @empty
                        <p class="py-4 text-sm text-ink-muted">Нет правок</p>
                    @endforelse
                </div>
            @endforeach
            <div class="flex gap-2 pt-1">
                <button type="button" class="btn btn-s btn-quiet flex-1" data-action="corrections#disagree" data-corrections-target="no">Не согласны</button>
                <button type="submit" class="btn btn-s btn-accent flex-1" data-corrections-target="go">Внести</button>
            </div>
        </form>
    @endif
</turbo-frame>
