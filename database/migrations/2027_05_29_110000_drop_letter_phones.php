<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Повтор номера по машинам — не признак сотрудника поставщика (03.12.2026, прод: по трём и более машинам — представители лизинга
 * и мастер СТО, их номера менеджеру нужны): `letter_phones` больше не ведётся.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('letter_phones');
    }

    public function down(): void {}
};
