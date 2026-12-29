// Контроллеры папки `controllers/staff`: своему приложению — сразу (`entries`), чужому — запасным путём (`core/stimulus.js` fallback).
export const eager = import.meta.glob('../controllers/staff/*_controller.js', { eager: true });
export const later = import.meta.glob('../controllers/staff/lazy/*_controller.js');
