<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Единая база номеров (10.12.2026, владелец: «единая база номеров-счетов для счетов, актов и договоров с железной очередью, чтобы
 * не было дубликатов»): `doc_numbers` — каждый выданный номер «ГГГГММДД-NN» одной строкой, `code` уникален на всё — счета
 * парковки, счета сделок ПРАЙМ и Р.О.С., договоры. До того три очереди (`Numbering::code`, `invoice_days`, `contract_days`)
 * выдавали один номер дважды: 20261207-04 — и договор сделки 429, и счёт сделки 562.
 *
 * `doc_slots` — постоянное место документа месяца страховой на 1-е число (Альфа Москва -01, Альфа СПб -02, СОГАЗ -03…;
 * владелец: «место навсегда»). Порядок ставит `billing:doc-numbers --slots=`, новые группы — в конец (`DocNumbers::slot`).
 *
 * Выданные раньше номера — в базу как есть (дубли прошлого — одной строкой), чтобы новые их не повторили.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doc_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->date('day')->nullable();
            $t->unsignedSmallInteger('n')->nullable();
            $t->string('kind', 12);
            $t->string('seller', 12)->nullable();
            $t->foreignId('invoice_id')->nullable()->constrained('billing_invoices')->nullOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained('deals')->nullOnDelete();
            $t->string('closing', 80)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['day', 'n']);
        });
        Schema::create('doc_slots', function (Blueprint $t) {
            $t->id();
            $t->string('group', 60)->unique();
            $t->unsignedSmallInteger('slot')->unique();
            $t->string('title', 120)->nullable();
            $t->timestamps();
        });
        Schema::table('billing_closing_texts', function (Blueprint $t) {
            $t->string('code', 30)->nullable();
        });

        $now = now();
        $put = function (string $code, string $kind, ?string $seller, ?int $invoice, ?int $deal) use ($now) {
            [$day, $n] = self::parse($code);
            DB::table('doc_numbers')->insertOrIgnore(['code' => $code, 'day' => $day, 'n' => $n, 'kind' => $kind, 'seller' => $seller,
                'invoice_id' => $invoice, 'deal_id' => $deal, 'created_at' => $now]);
        };
        foreach (DB::table('billing_invoices')->whereNotNull('code')->orderBy('id')->get(['id', 'code', 'seller', 'deal_id', 'month', 'park']) as $i) {
            $put($i->code, $i->park && $i->month ? 'month' : ($i->deal_id ? 'deal' : 'invoice'), $i->seller, $i->id, $i->deal_id);
        }
        foreach (DB::table('deal_contracts')->whereNotNull('code')->orderBy('id')->get(['code', 'deal_id']) as $c) {
            $put($c->code, 'deal', null, null, $c->deal_id);
        }
        // Номер акта черновика теперь — номер счёта (`ClosingText::code`); прежние «Номер акта» и «Дата акта» сняты.
        DB::table('billing_closing_texts')->update(['act_no' => null, 'act_at' => null]);
    }

    /** «20261207-04» → [2026-12-07, 4]; старый вид «ГГГГДДММ» с невозможной датой и архивные «202603/07» — без дня. */
    private static function parse(string $code): array
    {
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{1,4})$/', $code, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return [null, null];
        }
        // Тот же день и число уже есть у другого кода — «20261207-4» против «20261207-04»: число не повторяем.
        $day = $m[1].'-'.$m[2].'-'.$m[3];

        return DB::table('doc_numbers')->where('day', $day)->where('n', (int) $m[4])->exists() ? [null, null] : [$day, (int) $m[4]];
    }

    public function down(): void
    {
        Schema::table('billing_closing_texts', fn (Blueprint $t) => $t->dropColumn('code'));
        Schema::dropIfExists('doc_slots');
        Schema::dropIfExists('doc_numbers');
    }
};
