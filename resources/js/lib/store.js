// localStorage без исключений: приватное окно и запрет данных сайта бросают на каждом обращении.
export const store = {
    get(k) { try { return localStorage.getItem(k); } catch { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch {} },
};
