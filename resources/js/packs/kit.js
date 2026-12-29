// Контроллеры папки `controllers/kit`: своему приложению — сразу (`entries`), чужому — запасным путём (`core/stimulus.js` fallback).
export const eager = import.meta.glob('../controllers/kit/*_controller.js', { eager: true });
export const later = import.meta.glob('../controllers/kit/lazy/*_controller.js');
