<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Адреса парковок по правилам (21.12.2026, владелец: адрес «хер пойми как» — «Броневая, 6Я»): людям со стороны адрес
 * показывается как в картах, «ул. Броневая, 6Я, Санкт-Петербург» (`Yard::fullAddress`). Правим только прежние записи —
 * вписанное руками после не трогаем.
 */
return new class extends Migration
{
    private const ADDRESSES = [
        'Броневая, 6Я' => 'ул. Броневая, 6Я',
        'Шоссе Энтузиастов, 33' => 'ш. Энтузиастов, 33',
        'ул. Дорофеева, 2А (напротив)' => 'ул. Дорофеева, напротив дома 2А',
        'МКАД 106 км, внешняя сторона' => 'МКАД, 106-й км, внешняя сторона',
    ];

    public function up(): void
    {
        foreach (self::ADDRESSES as $was => $now) {
            DB::table('park_yards')->where('address', $was)->update(['address' => $now]);
        }
    }

    public function down(): void
    {
        foreach (self::ADDRESSES as $was => $now) {
            DB::table('park_yards')->where('address', $now)->update(['address' => $was]);
        }
    }
};
