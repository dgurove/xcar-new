{{-- «Вопросы»: группы строк, как «Настройки» iOS; вопрос — вся строка `summary.row`, ответ раскрывается под ней. Тексты и кому какие —
     `App\Support\Faq`. --}}
<x-ui.shell title="Вопросы" :trail="[['Главная', '/'], ['Вопросы']]" narrow>
    <div class="flex flex-col gap-4">
        @foreach (\App\Support\Faq::for(auth()->user()) as $group => $items)
            <section>
                <h2 class="list-head">{{ $group }}</h2>
                <div class="list">
                    @foreach ($items as [$question, $answer])
                        <details class="fold-row">
                            <summary class="row"><span class="min-w-0 flex-1">{{ $question }}</span><x-ui.icon name="unfold" class="fold-row-mark size-4 shrink-0 text-ink-dim"/></summary>
                            <p>{{ $answer }}</p>
                        </details>
                    @endforeach
                </div>
            </section>
        @endforeach
        <div class="list">
            <a href="/contacts" class="row"><span class="min-w-0 flex-1">Написать нам</span><x-ui.chevron/></a>
        </div>
    </div>
</x-ui.shell>
