<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** ИНСАЙТ называет в письме оценочную, закупочная — плюс 40 000 (30.12.2026, владелец). Уже вписанные закупочные не меняются. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('vendors')->where('name', 'ИНСАЙТ')->update(['floor_by_value' => true, 'floor_rules' => json_encode([[null, 40_000, 0]])]);
    }

    public function down(): void
    {
        DB::table('vendors')->where('name', 'ИНСАЙТ')->update(['floor_by_value' => false, 'floor_rules' => null]);
    }
};
