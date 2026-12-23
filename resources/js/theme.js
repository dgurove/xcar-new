// Тема — одним местом. Меты theme-color нет (23.12.2026): с ней iOS кладёт под прозрачные часы свою подложку её цвета.

// Выбор руками — cookie на общий домен: одна тема на витрину, CRM, парковку и логистику, и сервер рисует её сразу.
export function setTheme(dark, remember = true) {
    document.documentElement.classList.toggle('dark', dark);
    if (remember) document.cookie = `theme=${dark ? 'dark' : 'light'}; path=/; max-age=31536000; SameSite=Lax${location.protocol === 'https:' ? '; Secure' : ''}${cookieDomain()}`;
}

export const chosenTheme = () => document.cookie.match(/(?:^|; )theme=(dark|light)/)?.[1] ?? null;

function cookieDomain() {
    const parts = location.hostname.split('.');
    return parts.length > 2 ? `; domain=.${parts.slice(-2).join('.')}` : '';
}
