<?php

namespace App\Search;

/**
 * Выдача раздела «Поиск» для экрана (18.12.2026, владелец выбрал по макету `notes/mockups/search-section-2026-12-18.html`):
 * вкладки «Все» и групп с числом строк (при упоре — «50+»), во «Все» — первые строки каждой группы (ТС восемь, письма три,
 * остальные пять) и «Лучшее совпадение» сверху, во вкладке группы — все её строки и переход в раздел. Кадры машин — только
 * у показанных строк, одним запросом (`Cars::pictures`). Одна выдача — экран `/search` и выпадающий список шапки ПК.
 */
final class Results
{
    /** Группы, где у строк кадр машины. */
    private const PICTURED = ['cars', 'archive'];

    public readonly ?string $group;

    public readonly ?Hit $top;

    /** @var array<string, array{title: string, rows: list<Hit>, cut: bool, more?: array{label: string, href: string}}> */
    public readonly array $shown;

    /**
     * @param  array<string, array{title: string, rows: list<Hit>, limit?: int, more?: array{label: string, href: string}}>  $groups
     */
    public function __construct(public readonly array $groups, public readonly Term $term, public readonly string $q, ?string $group = null)
    {
        $this->group = $group !== null && isset($groups[$group]) ? $group : null;
        $top = null;
        $shown = [];
        if ($this->group) {
            $shown[$this->group] = ['cut' => false] + $groups[$this->group];
        } else {
            // Лучшее совпадение — одна машина, у которой номер убытка, VIN или номер предложения совпал целиком; её строки
            // в группе «ТС» тогда нет.
            $exact = array_values(array_filter($groups['cars']['rows'] ?? [], fn (Hit $h) => $h->exact && $h->car));
            if (count($exact) === 1) {
                $top = $exact[0];
            }
            foreach ($groups as $key => $g) {
                $rows = array_values(array_filter($g['rows'], fn (Hit $h) => $h !== $top));
                $n = match ($key) {
                    'cars' => Search::CARS,
                    'mail' => Search::LETTERS,
                    default => Search::ROWS,
                };
                if ($rows !== []) {
                    $shown[$key] = ['rows' => array_slice($rows, 0, $n), 'cut' => count($rows) > $n] + $g;
                }
            }
        }
        $pictured = array_merge($top ? [$top] : [], ...array_map(fn ($key) => $shown[$key]['rows'] ?? [], self::PICTURED));
        Cars::pictures($pictured);
        $this->top = $top;
        $this->shown = $shown;
    }

    /**
     * Вкладки выдачи — когда групп больше одной.
     *
     * @return array<string, array{title: string, count: string}>
     */
    public function tabs(): array
    {
        if (count($this->groups) < 2) {
            return [];
        }

        return array_map(fn (array $g) => [
            'title' => $g['title'],
            'count' => count($g['rows']).(count($g['rows']) >= ($g['limit'] ?? Search::LIMIT) ? '+' : ''),
        ], $this->groups);
    }

    /** Адрес выдачи: запрос и вкладка группы (без неё — «Все»). */
    public function url(?string $group = null): string
    {
        return '/search?'.http_build_query(array_filter(['q' => $this->q, 'group' => $group]));
    }
}
