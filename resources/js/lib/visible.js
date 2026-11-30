// Виден ли элемент: `checkVisibility` — только с iOS 17.4; раньше — по раскладке (скрытый `display: none` боксов не имеет).
export const visible = (el) => (el?.checkVisibility ? el.checkVisibility() : !!el && el.getClientRects().length > 0);
