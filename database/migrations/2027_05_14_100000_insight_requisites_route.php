<?php

use App\Mail\Scope;
use App\Mail\Template;
use App\Vendors\DealFormat;
use App\Vendors\Vendor;
use App\Workflow\Actions\RevalidateWorkflow;
use App\Workflow\Presets\Alfa;
use App\Workflow\Presets\Route;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ИНСАЙТ — деньги как у Альфы (30.11.2026, владелец по AC26K167284: «не напрямую, как Т-Страхование, а скорее как Альфа — они счёт
 * выставляют»; «забирать только после оплаты»). Был путь Т-Страхования (ДКП с собственником, подбор после договора), шага с
 * реквизитами не было — отправить их было нечем. Теперь после «Поставщик согласовал»: «Письмо с реквизитами» → «Оплата счёта» →
 * «Подтверждение оплаты» поставщиком → получение, договор, подбор, как было. Шаги и письма — альфовские: напоминания о счёте и
 * оплате по рабочим дням в 12:00 берут их по названию (`Offers\SupplierNudge`). Вендор — «поставщик выставляет счёт»
 * (`DealFormat::Supplier`, схема по умолчанию «Страховой напрямую»), забирать — после оплаты (`pay_before_pickup`). Живые сделки
 * не двигаются: AC26K167284 переводится руками.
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
        $claimed = $stages['Письмо о покупке'] ?? null;
        $contact = $stages['Связаться с владельцем'] ?? null;
        if (! $claimed || ! $contact || isset($stages['Письмо с реквизитами'])) {
            return;
        }

        DB::transaction(function () use ($vendor, $workflow, $claimed, $contact) {
            $vendor->forceFill(['deal_format' => DealFormat::Supplier, 'pay_before_pickup' => true])->save();
            $letters = (new Alfa)->letters();
            $template = fn (string $key) => Template::firstOrCreate(['name' => $letters[$key]['name'], 'scope' => Scope::Offers], $letters[$key])->id;

            // Блоки: реквизиты и оплата счёта — между согласованием и получением; прежняя «Оплата» — подбор, после договора.
            $block = fn (array $b) => DB::table('workflow_blocks')->insertGetId(['workflow_id' => $workflow->id, 'name' => $b['name'], 'text' => $b['text'],
                'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $requisitesBlock = $block(Alfa::REQUISITES_BLOCK);
            $paymentBlock = $block(['name' => 'Оплата счёта', 'text' => 'Поставщик выставил счёт на покупателя: оплатите его и приложите документ об оплате. Забирать — после оплаты']);
            DB::table('workflow_blocks')->where('workflow_id', $workflow->id)->where('name', 'Оплата')
                ->update(['name' => 'Оплата подбора', 'text' => 'Счёт за подбор выставлен, оплатите его по ссылке или по реквизитам. После оплаты сделка закроется']);
            $order = ['Приём подтверждений', 'Согласование с поставщиком', Alfa::REQUISITES_BLOCK['name'], 'Оплата счёта', 'Получение автомобиля', 'Оплата подбора', 'Сделка закрыта', 'Отказ поставщика', 'Подтверждений не поступило'];
            foreach ($order as $i => $name) {
                DB::table('workflow_blocks')->where('workflow_id', $workflow->id)->where('name', $name)->update(['position' => $i]);
            }

            $make = fn (int $blockId, array $row) => Stage::create($row + ['workflow_id' => $workflow->id, 'block_id' => $blockId, 'position' => 0,
                'deadline_source' => 'own', 'fields' => [], 'staff_fields' => []]);
            $requisites = $make($requisitesBlock, ['name' => 'Письмо с реквизитами', 'waits_for' => 'supplier', 'limit_minutes' => 2 * 1440, 'asks' => 'nothing',
                'template_id' => $template('requisites'), 'ask_text' => 'Данные отправили поставщику, ждём счёт']);
            $invoice = $make($paymentBlock, ['name' => 'Оплата счёта', 'waits_for' => 'manager', 'limit_minutes' => 14 * 1440, 'asks' => 'document',
                'ask_title' => 'Оплатить счёт', 'ask_text' => 'Оплатите счёт поставщика и приложите документ об оплате']);
            $check = $make($paymentBlock, ['name' => 'Подтверждение оплаты', 'position' => 1, 'waits_for' => 'supplier', 'limit_minutes' => 2 * 1440, 'asks' => 'nothing',
                'template_id' => $template('payment')]);

            $requisites->exits()->create(['label' => 'Счёт от поставщика получен', 'actor' => 'staff', 'to_stage_id' => $invoice->id, 'position' => 0]);
            $invoice->exits()->create(['label' => 'Оплатил, документ приложен', 'actor' => 'manager', 'to_stage_id' => $check->id, 'position' => 0]);
            $invoice->exits()->create(['label' => Route::SUPPLIER_PAID, 'actor' => 'staff', 'to_stage_id' => $contact->id, 'position' => 1]);
            $check->exits()->create(['label' => 'Оплата получена', 'actor' => 'staff', 'to_stage_id' => $contact->id, 'position' => 0]);
            $check->exits()->create(['label' => 'Оплата не поступила', 'actor' => 'staff', 'to_stage_id' => $invoice->id, 'position' => 1]);

            // Поставщик согласовал — сначала реквизиты, а не контакт владельца; сразу выставил счёт — сразу оплата.
            $claimed->exits()->where('to_stage_id', $contact->id)->update(['to_stage_id' => $requisites->id]);
            $claimed->exits()->create(['label' => 'Поставщик сразу выставил счёт', 'actor' => 'staff', 'to_stage_id' => $invoice->id,
                'position' => (int) $claimed->exits()->max('position') + 1]);

            app(RevalidateWorkflow::class)($workflow->fresh());
            if ($problems = $workflow->fresh()->problems()) {
                throw new RuntimeException('Маршрут ИНСАЙТа: '.implode('; ', $problems));
            }
        });
    }

    public function down(): void {}
};
