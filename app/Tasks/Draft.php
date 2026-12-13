<?php

namespace App\Tasks;

use Carbon\CarbonInterface;

/**
 * Черновик системной задачи — что источник (`Sources\*`) видит в состоянии сейчас. `Sync` сверяет черновики с открытыми задачами
 * по ключу: новое — открыть, пропавшее — закрыть, изменилось — обновить молча.
 */
final class Draft
{
    /**
     * @param  ?array<string, mixed>  $action  кнопка дела (`Position::todo` `button`) или ссылка пачки (`href`)
     * @param  ?list<int>  $users  исполнители, если источник знает их сам (менеджер сделки); иначе — раскладка (`Owners`)
     */
    public function __construct(
        public readonly string $key,
        public readonly Kind $kind,
        public readonly string $title,
        public readonly ?int $offerId = null,
        public readonly ?int $dealId = null,
        public readonly ?int $vendorId = null,
        public readonly ?int $stageId = null,
        public readonly ?CarbonInterface $since = null,
        public readonly ?CarbonInterface $stepDue = null,
        public readonly ?array $action = null,
        public readonly ?bool $quiet = null,
        public readonly bool $urgent = false,
        public readonly ?int $count = null,
        public readonly ?array $users = null,
        public readonly ?CarbonInterface $due = null,
        public readonly bool $ownDue = false,
    ) {}
}
