// Trix — половина бандла: грузится отдельным куском, один раз на окно. Его зовут редактор письма (`editor_controller`) и
// прогрев на экранах с письмами (`core/editor.js` `warmEditor`), поэтому подписи по-русски ставятся здесь: Trix строит панель и
// диалог ссылки из config.lang, а элементы объявляет следующим тиком (setTimeout в trix.esm) — сюда мы успеваем раньше.
const RU = {
    bold: 'Жирный', italic: 'Курсив', strike: 'Зачёркнутый', link: 'Ссылка', heading1: 'Заголовок', quote: 'Цитата',
    code: 'Код', bullets: 'Список', numbers: 'Нумерованный список', outdent: 'Левее', indent: 'Правее',
    attachFiles: 'Файлы', undo: 'Отменить', redo: 'Вернуть', unlink: 'Убрать', url: 'Адрес', urlPlaceholder: 'Адрес ссылки',
};

let loading = null;

export function loadTrix() {
    loading ??= import('trix').then(({ default: Trix }) => {
        Object.assign(Trix.config.lang, RU);
        return Trix;
    }).catch((error) => { loading = null; throw error; });
    return loading;
}
