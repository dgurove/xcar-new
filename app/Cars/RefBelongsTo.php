<?php

namespace App\Cars;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Связь машины с маркой или моделью через `RefCache` (20.12.2026): и жадная (`Car::$with`), и ленивая берут строку из памяти
 * процесса. Загрузка с условием или вложенной связью (`car.model.brand`, `with(['car.brand' => fn …])`) — обычным запросом.
 */
final class RefBelongsTo extends BelongsTo
{
    /** @var list<int|string> */
    private array $refKeys = [];

    public function addEagerConstraints(array $models)
    {
        $this->refKeys = $this->getEagerModelKeys($models);
        parent::addEagerConstraints($models);
    }

    public function getEager()
    {
        if ($this->eagerKeysWereEmpty) {
            return $this->related->newCollection();
        }
        // Одно условие — наш `whereIn` по ключам; больше или вложенные связи — загрузку попросили особую.
        if ($this->query->getEagerLoads() || count($this->query->getQuery()->wheres) !== 1) {
            return $this->get();
        }

        return RefCache::many($this->related::class, $this->refKeys);
    }

    public function getResults()
    {
        $id = $this->getForeignKeyFrom($this->child);

        return $id === null ? $this->getDefaultFor($this->parent) : (RefCache::one($this->related::class, $id) ?? $this->getDefaultFor($this->parent));
    }
}
