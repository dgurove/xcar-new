<?php

use App\Vendors\Vendor;
use App\Workflow\Actions\RevalidateWorkflow;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ИНСАЙТ платит по договору, а не по счёту (02.12.2026, их ответ по AC26K167284: «Партнёры, мы счёт не формируем, оплата по
 * реквизитам в ДКП. Клиент его подписал, нужна подпись покупателя»; а мы им два дня подряд в 12:00 — «Просьба отправить счёт»).
 * Маршрут 30.11.2026 (`insight_requisites_route`) остаётся по шагам, меняется смысл: после наших реквизитов ждём ДКП, менеджер
 * подписывает его и платит по реквизитам в нём, поставщик подтверждает оплату. Шаг «Письмо с реквизитами» — тем же названием
 * (на нём держатся реквизиты покупателя и параллельные сделки), ждём по выходу «Договор от поставщика получен» — договор
 * (`Workflow\SupplierWait`): напоминание — «Просьба прислать договор» (`SupplierNudge` `contract`), группа — «Ждём договор».
 * Блок оплаты — «Оплата» (вкладка «Ждём оплату ТС», `DealTabs::BLOCKS`). Живая сделка AC26K167284 стоит на том же шаге.
 */
return new class extends Migration
{
    public function up(): void
    {
        $vendor = Vendor::whereRaw("name ilike '%инсайт%'")->first();
        $workflow = $vendor?->workflow(Track::Sale);
        if (! $workflow) {
            return;
        }
        $stages = Stage::where('workflow_id', $workflow->id)->with('exits')->get()->keyBy('name')->toBase();
        $requisites = $stages['Письмо с реквизитами'] ?? null;
        $pay = $stages['Оплата счёта'] ?? null;
        $claimed = $stages['Письмо о покупке'] ?? null;
        if (! $requisites || ! $pay || ! $claimed) {
            return;
        }

        DB::transaction(function () use ($workflow, $requisites, $pay, $claimed) {
            $blocks = DB::table('workflow_blocks')->where('workflow_id', $workflow->id);
            (clone $blocks)->where('id', $requisites->block_id)->update(['name' => 'Реквизиты для договора',
                'text' => 'Поставщик подготовит договор по данным покупателя, которые мы ему отправим. Оплата — по реквизитам в договоре']);
            (clone $blocks)->where('id', $pay->block_id)->update(['name' => 'Оплата',
                'text' => 'Поставщик прислал договор: подпишите его, оплатите по реквизитам в нём и приложите документ об оплате. Забирать — после оплаты']);

            $requisites->update(['ask_text' => 'Данные отправили поставщику, ждём договор']);
            $requisites->exits()->where('label', 'Счёт от поставщика получен')->update(['label' => 'Договор от поставщика получен']);
            $claimed->exits()->where('label', 'Поставщик сразу выставил счёт')->update(['label' => 'Поставщик сразу прислал договор']);
            $pay->update(['name' => 'Оплата по договору', 'ask_title' => 'Оплатить по договору',
                'ask_text' => 'Подпишите договор поставщика, оплатите по реквизитам в нём и приложите документ об оплате']);

            app(RevalidateWorkflow::class)($workflow->fresh());
            if ($problems = $workflow->fresh()->problems()) {
                throw new RuntimeException('Маршрут ИНСАЙТа: '.implode('; ', $problems));
            }
        });
    }

    public function down(): void {}
};
