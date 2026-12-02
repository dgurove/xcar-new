{{-- Кружок ожидания (03.12.2026, владелец: лучики iOS в «Ждём оплату» «не нравятся», «кружочек, красивый и чтобы систему не
     грузил»): бледное кольцо и дуга с круглыми концами цветом текста рядом, размер — от строки (em). Крутится только
     `transform` всего рисунка — это видеокарта, без перерисовки; длина дуги не анимируется. --}}
<svg {{ $attributes->class('spinner') }} viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="6.5" stroke="currentColor" stroke-width="2" opacity=".2"/><circle cx="8" cy="8" r="6.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" pathLength="100" stroke-dasharray="26 100"/></svg>
