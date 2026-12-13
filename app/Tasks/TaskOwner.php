<?php

namespace App\Tasks;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Кто что делает (13.12.2026, «Настройки → Кто что делает», только админ): вид задачи → люди; у вида — исключения по поставщику
 * (письма и ответы Альфы и Т-Страхования — Андрей), норма срока и «Срочное» поверх умолчаний `Kind`.
 */
#[Fillable(['kind', 'vendor_id', 'user_ids', 'norm', 'urgent'])]
final class TaskOwner extends Model
{
    use FastAttributes;

    protected function casts(): array
    {
        return ['user_ids' => 'array', 'urgent' => 'boolean'];
    }

    /** Все строки — раз на запрос (в консоли и очереди — каждый раз: воркер живёт дольше запроса). @return \Illuminate\Support\Collection<int, self> */
    public static function rows(): \Illuminate\Support\Collection
    {
        $rows = fn () => self::query()->orderBy('id')->get()->toBase();

        return app()->runningInConsole() ? $rows() : once($rows);
    }
}
