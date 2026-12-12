{{-- Схема расходится со словом поставщика, а сама не сменилась (12.12.2026, ГАЗ 2824NE: «Счет будет без НДС. Точно на РОС?» — и
     тишина; `SchemeFollowsVat::alert`): красной строкой первой в «Продаже», ниже — «Оставить как есть». Сменить — «Кому платит
     покупатель…» (снимает и тревогу). Только сотрудникам сделок. --}}
@props(['deal'])
@if ($deal->scheme_alert && $deal->isActive() && auth()->user()?->canEditDeals())
    <div class="list mb-3">
        <div class="row flex-wrap">
            <span class="min-w-0 flex-1 text-danger">{{ $deal->scheme_alert }}</span>
            <form method="post" action="/work/deals/{{ $deal->id }}/scheme-alert" class="w-full">
                @csrf
                <button class="btn btn-quiet w-full">Оставить как есть</button>
            </form>
        </div>
    </div>
@endif
