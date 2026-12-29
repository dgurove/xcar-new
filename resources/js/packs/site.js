// Контроллеры папки `controllers/site`: своему приложению — сразу (`entries`), чужому — запасным путём (`core/stimulus.js` fallback).
export const eager = import.meta.glob('../controllers/site/*_controller.js', { eager: true });
export const later = {};
