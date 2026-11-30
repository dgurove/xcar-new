<?php

namespace App\Billing\Jobs;

use App\Billing\StorageDays;
use App\Park\Vehicle;
use App\Park\VehicleState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Сутки хранения ТС вендора заново (`StorageDays::rebuild`) — после правки прайса или правил вендора (плательщик, покупатель с
 * какого дня, множитель). `vendorId` пуст — базовый прайс: все ТС.
 */
class RebuildStorageDays implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    public function __construct(public ?int $vendorId = null) {}

    public function handle(): void
    {
        Vehicle::withoutGlobalScopes()->whereIn('state', [VehicleState::Stored, VehicleState::Released])->whereNotNull('accepted_at')
            ->when($this->vendorId, fn ($q) => $q->where('vendor_id', $this->vendorId))
            ->orderBy('id')->chunkById(100, fn ($vehicles) => $vehicles->each(fn (Vehicle $v) => StorageDays::rebuild($v)));
    }
}
