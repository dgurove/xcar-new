// Контроллеры папки `controllers/crm`: своему приложению — сразу (`entries`), чужому — запасным путём (`core/stimulus.js` fallback).
export const eager = import.meta.glob('../controllers/crm/*_controller.js', { eager: true });
export const later = import.meta.glob('../controllers/crm/lazy/*_controller.js');
