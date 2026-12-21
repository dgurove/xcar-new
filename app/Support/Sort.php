<?php

namespace App\Support;

/**
 * Сортировка списка: поле и направление (владелец 06.10.2026: «кнопка сортировки, окошко — выбор критерия и
 * ascending/descending»). Описание полей у списка — ключ → [подпись, 'asc'|'desc'], второе — направление, с которым
 * поле включается. В адресе один параметр `sort`: `-ключ` — по убыванию, `ключ` — по возрастанию (как у каталога
 * всегда было); ListPrefs помнит его как есть. Неизвестное поле — умолчание списка. Шторка — x-ui.sort.
 */
final class Sort
{
    /** @param array<string, array{0: string, 1: 'asc'|'desc', 2?: array{0: string, 1: string}}> $options */
    private function __construct(public readonly string $key, public readonly bool $desc, public readonly array $options, public readonly string $default) {}

    /** @param array<string, array{0: string, 1: 'asc'|'desc'}> $options */
    public static function from(mixed $value, array $options, string $default): self
    {
        $value = is_string($value) ? $value : '';
        $key = ltrim($value, '-');
        if (! isset($options[$key])) {
            $value = $default;
            $key = ltrim($default, '-');
        }

        return new self($key, str_starts_with($value, '-'), $options, $default);
    }

    public function dir(): string
    {
        return $this->desc ? 'desc' : 'asc';
    }

    /** Значение для адреса: `-ключ` или `ключ`. */
    public function value(): string
    {
        return ($this->desc ? '-' : '').$this->key;
    }

    public function label(): string
    {
        return $this->options[$this->key][0];
    }

    public function isDefault(): bool
    {
        return $this->value() === $this->default;
    }

    /** Значение поля с его направлением — строка шторки. */
    public function of(string $key): string
    {
        return ($this->options[$key][1] === 'desc' ? '-' : '').$key;
    }

    /** Текущее поле в другом направлении — сегмент шторки. */
    public function toward(bool $desc): string
    {
        return ($desc ? '-' : '').$this->key;
    }

    /**
     * Нажатие на заголовок столбца (владелец 06.10.2026): первое — по убыванию, второе — по возрастанию, третье снимает
     * сортировку столбца и возвращает умолчание списка. Умолчание — явным значением: пустое `sort=` ListPrefs не забывает.
     */
    public function next(string $key): string
    {
        return match (true) {
            $key !== $this->key => '-'.$key,
            $this->desc => $key,
            // По возрастанию — это и есть умолчание (срок, порядок файла): снимать нечего, круг начинается заново.
            $this->value() === $this->default => '-'.$key,
            default => $this->default,
        };
    }

    /**
     * Направление словами поля (21.12.2026, меню «Сортировать по» в окне «Фильтр»): у дат «Сначала новые / старые», у сроков
     * «Сначала поздние / ближние», у сумм и чисел «Сначала больше / меньше», у названий «Я → А / А → Я»; иначе «По убыванию /
     * возрастанию». Третий элемент описания поля — свои слова `[убывание, возрастание]`.
     *
     * @return array{0: string, 1: string} [по убыванию, по возрастанию]
     */
    public function words(?string $key = null): array
    {
        $key ??= $this->key;
        if (isset($this->options[$key][2]) && is_array($this->options[$key][2])) {
            return $this->options[$key][2];
        }
        $label = mb_strtolower($this->options[$key][0] ?? '');

        return match (true) {
            (bool) preg_match('/срок|закрыти|дедлайн|до\b/u', $label) => ['Сначала поздние', 'Сначала ближние'],
            (bool) preg_match('/дата|последн|заведен|создан|появил|поступ|публикац|добавлен|пришл|обновл|продано|оплачено|во вкладке|выдан|принят|время|свеж|когда/u', $label) => ['Сначала новые', 'Сначала старые'],
            (bool) preg_match('/цен|закупочн|сумм|стоимост|долг|должн|начислен|ставк|₽|оплат|вознагражд/u', $label) => ['Сначала дороже', 'Сначала дешевле'],
            (bool) preg_match('/номер|подтвержден|предложен|количеств|числ|сколько|пробег|год|дней|сут|счета|задачи|пушей|тс на|занято|свободно/u', $label) => ['Сначала больше', 'Сначала меньше'],
            (bool) preg_match('/имя|назван|вендор|город|марк|модел|менеджер|покупател|контрагент|исполнител|плательщик|кому|тип|стоянк|парковк|алфавит/u', $label) => ['Я → А', 'А → Я'],
            default => ['По убыванию', 'По возрастанию'],
        };
    }

    public function has(string $key): bool
    {
        return isset($this->options[$key]);
    }

    /** Адрес списка с этой сортировкой: тот же путь и запрос, без страницы; запятые значений чипов не кодируются. */
    public static function url(string $value, string $param = 'sort', ?string $action = null): string
    {
        $action ??= '/'.ltrim(request()->path(), '/');
        $query = array_merge(request()->query(), [$param => $value, 'page' => null, Portion::ROWS => null]);

        return $action.'?'.str_replace('%2C', ',', http_build_query(array_filter($query, fn ($v) => $v !== null && $v !== '')));
    }
}
