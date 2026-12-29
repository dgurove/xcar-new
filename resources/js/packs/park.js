// Контроллеры папки `controllers/park`: своему приложению — сразу (`entries`), чужому — запасным путём (`core/stimulus.js` fallback).
export const eager = import.meta.glob('../controllers/park/*_controller.js', { eager: true });
export const later = import.meta.glob('../controllers/park/lazy/*_controller.js');
