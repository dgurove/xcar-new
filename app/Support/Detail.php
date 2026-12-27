<?php

namespace App\Support;

use App\Support\Facets\Facets;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * Карточка строки рядом со списком (фрейм `detail`, x-ui.detail): `?peek=ключ` в адресе списка. Строка таблицы — ссылка
 * на тот же список с ключом в этот фрейм (`url`); Turbo грузит фрейм и сам меняет адрес. Контроллер списка отвечает
 * одним фреймом, когда его просит фрейм (`framed` — заголовок `Turbo-Frame: detail`), не строя список; иначе отдаёт
 * карточку шеллу (`x-ui.shell :detail`), и перезагрузка открывает ту же. Resolver получает ключ и возвращает вид
 * карточки (`…/detail.blade.php`: x-ui.detail с x-ui.row-card) или null — ключ не нашёлся.
 */
final class Detail
{
    public const FRAME = 'detail';

    /**
     * «Фильтр» вкладок колеса — тем же окном, что карточка строки (17.11.2026, владелец: «фильтр можно на тот же модуль
     * посадить»): `?peek=filter`. Окно рисует `Facets` (варианты считаются по списку вкладки с её чипами), поэтому
     * контроллер строит выборку как обычно — `framed()` при этом ключе «нет», ответ фрейму отдаёт `Facets::apply`.
     */
    public const FILTER = 'filter';

    private View|HtmlString|null $html = null;

    private bool $rendered = false;

    private function __construct(private Request $request, private Closure $resolve, private string $keys) {}

    /**
     * `invoices` — ключи `s123` (счёт без машины в «Оплатах», 22.11.2026) пускаются только сюда: остальные списки ищут по числу.
     * `keys` — свой вид ключа строк (экран задач: `s123` — счёт, `b123` — строка выписки, `TaskController`, 16.12.2026).
     */
    public static function of(Request $request, Closure $resolve, bool $invoices = false, ?string $keys = null): self
    {
        // Страница держит фрейм карточки — окну «Фильтр» есть куда открыться (`here`, тулбар ставит чипы окном).
        $request->attributes->set(self::class, true);

        return new self($request, $resolve, $keys ?? ($invoices ? '/^s?\d+$/' : '/^\d+$/'));
    }

    /** У страницы есть фрейм карточки (`of` звали) — чипы списка можно держать окном «Фильтр». */
    public static function here(): bool
    {
        return request()->attributes->has(self::class);
    }

    public static function key(?Request $request = null): ?string
    {
        $key = ($request ?? request())->query('peek');

        return is_string($key) && $key !== '' ? $key : null;
    }

    public function framed(): bool
    {
        return $this->request->header('Turbo-Frame') === self::FRAME && self::key($this->request) !== self::FILTER;
    }

    /** Фрейм с карточкой или пустой: пустой фрейм — таблица во всю ширину. */
    public function html(): View|HtmlString
    {
        if (! $this->rendered) {
            $this->rendered = true;
            $key = self::key($this->request);
            // Ключи строк — номера и id (`s` — счёт «Оплат»): прочее (first, мусор в адресе) карточки не даёт и в запрос не идёт. Фильтр — окно
            // чипов списка (`Facets::panel`), если список их сузил.
            $this->html = match (true) {
                $key === self::FILTER => $this->request->attributes->get(Facets::class)?->panel(),
                // `s123` — счёт без машины в «Оплатах» (ручная ссылка, выплата; 22.11.2026): его карточка рядом.
                $key === null || ! preg_match($this->keys, $key) => null,
                default => ($this->resolve)($key),
            };
        }

        return $this->html ?? self::empty();
    }

    public function open(): bool
    {
        return ! $this->html() instanceof HtmlString;
    }

    /** Ответ фрейму (Turbo-Frame: detail) — только карточка, без списка и шелла. */
    public function response()
    {
        if ($this->html() instanceof View) {
            return response($this->html()->render());
        }
        // Карточки больше нет (удалили черновик из окошка): пустой фрейм с потоками — строка уходит, окно к следующей.
        if (session('detail-gone')) {
            return response(view('components.ui.detail', ['slot' => new HtmlString(Blade::render('<x-ui.detail-streams/>')), 'open' => false])->render());
        }

        return response((string) $this->html());
    }

    public static function empty(): HtmlString
    {
        return new HtmlString(view('components.ui.detail', ['slot' => new HtmlString(''), 'open' => false])->render());
    }

    /**
     * Адрес списка, от которого строятся ссылки строк и «Закрыть»: страница списка или (автосохранение, поток после
     * формы) — адрес, откуда пришли. Поиск лупой и номер подгруженной страницы или сотни (`page`, `part` — ответ хвоста собран по его адресу) в адрес не едут: перезагрузка с ними
     * показала бы не тот список. Карточка ленты задач (`/tasks/letters/N`, свой фрейм) — кусок списка: адрес — откуда пришли. Возвращает путь и параметры (с ?peek=).
     */
    private static function context(): array
    {
        $request = request();
        $page = $request->isMethod('GET') && ! $request->expectsJson() && ! $request->is('tasks/letters/*');
        $url = $page ? $request->getRequestUri() : (string) $request->header('Referer');
        $parts = parse_url($url) ?: [];
        parse_str($parts['query'] ?? '', $query);

        return [$parts['path'] ?? '/', array_diff_key($query, ['q' => 1, 'page' => 1, Portion::PART => 1])];
    }

    private static function to(array $query): string
    {
        [$path] = self::context();

        return $path.($query ? '?'.http_build_query($query) : '');
    }

    /** Ссылка строки: список с этой карточкой; `$with` — что ещё поставить в адрес (вкладка, чьи ключи у строки). */
    public static function url(string|int $key, array $with = []): string
    {
        [, $query] = self::context();

        return self::to(['peek' => (string) $key] + $with + array_diff_key($query, ['peek' => 1] + $with));
    }

    /** «Закрыть» — тот же список без карточки. */
    public static function close(): string
    {
        [, $query] = self::context();

        return self::to(array_diff_key($query, ['peek' => 1]));
    }
}
