<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Задачи (13.12.2026, владелец: «задачи как в настоящей CRM, у каждого свои, с делегированием, чтобы не копились мусором»).
 * Системная задача — вывод из состояния машины (`App\Tasks\Sync`): открылась, когда нужно действие, закрылась сама, когда его
 * сделали. Ручная — поручение. Кто делает — `task_user`; раскладка по видам — `task_owners` («Настройки → Кто что делает»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            // Ключ системной задачи — что за дело по какой машине (`deal:{offer}:{дело}`); среди открытых один.
            $t->string('key', 160);
            $t->string('kind', 40);
            $t->string('origin', 8)->default('system');
            $t->foreignId('offer_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title', 240);
            $t->text('note')->nullable();
            // Кнопка дела (`Position::todo` `button`) или ссылка пачки.
            $t->jsonb('action')->nullable();
            $t->timestamp('since')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->boolean('quiet')->default(false);
            $t->boolean('urgent')->default(false);
            $t->unsignedInteger('count')->nullable();
            $t->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('passed_at')->nullable();
            $t->foreignId('passed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('done_at')->nullable();
            $t->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('outcome', 12)->nullable();
            $t->timestamp('overdue_sent_at')->nullable();
            $t->timestamps();
            $t->index(['offer_id', 'done_at']);
            $t->index(['author_id', 'done_at']);
            $t->index('done_at');
        });
        DB::statement('create unique index tasks_open_key on tasks (key) where done_at is null');

        Schema::create('task_user', function (Blueprint $t) {
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['task_id', 'user_id']);
            $t->index('user_id');
        });

        // Кто что делает: вид задачи (и поставщик-исключение) → люди, норма срока, срочное.
        Schema::create('task_owners', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 40);
            $t->foreignId('vendor_id')->nullable()->constrained()->cascadeOnDelete();
            $t->jsonb('user_ids')->default('[]');
            $t->string('norm', 12)->nullable();
            $t->boolean('urgent')->nullable();
            $t->timestamps();
            $t->unique(['kind', 'vendor_id']);
        });

        // «И следующие по этой машине» — машина за людьми до конца сделки.
        Schema::create('task_pins', function (Blueprint $t) {
            $t->foreignId('offer_id')->primary()->constrained()->cascadeOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained()->cascadeOnDelete();
            $t->jsonb('user_ids')->default('[]');
            $t->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('workflow_stages', function (Blueprint $t) {
            $t->jsonb('performer_ids')->nullable();
        });

        // Дело сделки в готовой раскладке: задачи читают индекс, а не зовут `Position::todo()` второй раз.
        Schema::table('offer_tab_index', function (Blueprint $t) {
            $t->jsonb('todo')->nullable();
        });

        $this->seedOwners();
    }

    /** Раскладка по умолчанию — «Ответственные» 08.12 и разметка владельца 05.11 (`archive/space/app/Space/Owners.php`). */
    private function seedOwners(): void
    {
        // Только сотрудники CRM: «Андрей» и «Екатерина» есть и среди менеджеров.
        $staff = DB::table('users')->whereNull('rejected_at')->where('is_demo', false)
            ->where(fn ($q) => $q->whereJsonContains('roles', 'admin')->orWhereJsonContains('roles', 'moderator'))->orderBy('id')->pluck('name', 'id');
        $find = fn (string $first) => $staff->filter(fn ($name) => str_starts_with((string) $name, $first))->keys()->first();
        $andrey = $find('Андрей');
        $alina = $find('Алина');
        $liza = $find('Елизавета') ?? $find('Лиза');
        $katya = $find('Екатерина');
        $ids = fn (?int ...$who) => json_encode(array_values(array_filter($who)));
        $rows = [
            'fallback' => [$andrey],
            'letter' => [$liza, $alina], 'reply' => [$liza, $alina], 'extra' => [$liza, $alina], 'contract' => [$liza, $alina], 'request' => [$liza, $alina],
            'ask_consent' => [$alina], 'requisites' => [$alina], 'bill' => [$alina], 'money_in' => [$alina], 'pay_check' => [$alina],
            'link_failed' => [$alina], 'garage_after' => [$alina], 'batch_statement' => [$alina],
            'contact' => [$liza], 'pickup_letter' => [$liza], 'pickup_mail' => [$liza], 'cdek' => [$liza], 'originals' => [$liza], 'batch_mail' => [$liza],
            'pickup_assign' => [$katya], 'payout' => [$katya], 'manager_payout' => [$katya], 'batch_auction' => [$katya],
            'reprice' => [$andrey], 'reward' => [$andrey], 'fee_check' => [$andrey], 'take_approve' => [$andrey],
            'batch_unpriced' => [$andrey], 'batch_estimates' => [$andrey], 'batch_priced' => [$andrey], 'batch_bids' => [$andrey],
            'batch_refused' => [$andrey], 'batch_done' => [$andrey], 'batch_gallery' => [$andrey], 'batch_purchase' => [$andrey],
        ];
        $now = now();
        foreach ($rows as $kind => $who) {
            DB::table('task_owners')->insert(['kind' => $kind, 'vendor_id' => null, 'user_ids' => $ids(...$who), 'created_at' => $now, 'updated_at' => $now]);
        }
        // Письма и ответы Альфы и Т-Страхования — Андрей.
        $vendors = DB::table('vendors')->where(fn ($q) => $q->where('name', 'like', 'АльфаСтрахование%')->orWhere('name', 'Т-Страхование'))->pluck('id');
        foreach ($vendors as $vendor) {
            foreach (['letter', 'reply'] as $kind) {
                DB::table('task_owners')->insert(['kind' => $kind, 'vendor_id' => $vendor, 'user_ids' => $ids($andrey), 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('offer_tab_index', fn (Blueprint $t) => $t->dropColumn('todo'));
        Schema::table('workflow_stages', fn (Blueprint $t) => $t->dropColumn('performer_ids'));
        Schema::dropIfExists('task_pins');
        Schema::dropIfExists('task_owners');
        Schema::dropIfExists('task_user');
        Schema::dropIfExists('tasks');
    }
};
