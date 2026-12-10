<?php

namespace App\Billing\Console;

use App\Billing\Closing;
use App\Billing\ClosingText;
use App\Billing\DocNumbers;
use App\Billing\Party;
use App\Billing\Seller;
use App\Vendors\Vendor;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Номера документов месяца — в полночь 1-го (10.12.2026, владелец: «присваивать номер акту и счёту не в момент отправки, а
 * фиксированно… он автоматически в полночь формируется»): каждой страховой за прошлый месяц — номер на 1-е число на её месте
 * (`doc_slots`: Альфа Москва -01, Альфа СПб -02, СОГАЗ -03…), новой — место в конце. Счета за тачки этого дня идут после.
 * Уже закреплённый номер не меняется (`ClosingText::reserve`). `--dry` — только список.
 */
final class MonthNumbers extends Command
{
    protected $signature = 'billing:month-numbers {--month= : ГГГГ-ММ, по умолчанию прошлый} {--dry}';

    protected $description = 'Номера документов месяца на 1-е число по местам страховых';

    public function handle(): int
    {
        $month = $this->option('month') ? Carbon::parse($this->option('month').'-01') : now()->subMonthNoOverflow()->startOfMonth();
        // `--dry` — тот же проход в транзакции и откат: в списке ровно те номера, что встанут.
        DB::beginTransaction();
        try {
            foreach (self::groups($month) as $group) {
                $this->line(self::reserve($month, $group));
            }
            $this->option('dry') ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return self::SUCCESS;
    }

    /** Группы документов месяца, у которых бывает место, — по местам, новые в конце по названию. */
    public static function groups(CarbonInterface $month): Collection
    {
        return Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->unique()->filter(fn ($g) => DocNumbers::slotted($g))
            ->sortBy(fn ($g) => [DocNumbers::slot($g) ?? PHP_INT_MAX, self::title($g)])->values();
    }

    /** Закрепить номер группе: строка для списка. */
    public static function reserve(CarbonInterface $month, string $group): string
    {
        $title = self::title($group);
        $code = ClosingText::reserve($month, $group, Seller::from(substr($group, strrpos($group, ':') + 1)), $title)->code;

        return $month->format('Y-m').' '.$title.(str_starts_with($group, 'tow:') ? ', эвакуация' : '').' → № '.$code;
    }

    /** Название страховой группы — вендором (у Альфы Москва и СПб контрагент один по названию), иначе контрагентом. */
    public static function title(string $group): string
    {
        preg_match('/p(\d+):/', $group, $m);
        $party = (int) ($m[1] ?? 0);

        return (string) (Vendor::where('party_id', $party)->orderBy('id')->value('name') ?? Party::find($party)?->name ?? $group);
    }
}
