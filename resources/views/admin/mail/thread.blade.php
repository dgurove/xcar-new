@php $park = $base === '/mail'; @endphp
<x-ui.shell :title="\App\Mail\Topic::of($thread->messages) ?? ($thread->subject ?: '(без темы)')" :back="['Почта', $base]" text-title>
    {{-- Машина — капсулой, тем же модулем, что окно письма и колонка ПК (16.12.2026, владелец: «где-то ссылки на сделку нет, где-то
         текстом — к единым модулям»). Привязка и «Не прочитано» — в «⋯» письма, как везде. --}}
    <x-mail.case-head :thread="$thread" :base="$base" :park="$park" :messages="$thread->messages"/>

    {{-- Страница ветки — та же цепочка писем, что в окне и справа во «Входящих» (17.11.2026: была старым видом — серый лист,
         пустые строки, цитата всей переписки, подпись не свёрнута). --}}
    <div class="box">
        <x-mail.chain :messages="$thread->messages" :base="$base" :candidate="$thread->candidate" :focus="true" :car="false" reply/>
    </div>
</x-ui.shell>
