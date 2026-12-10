<?php

namespace App\Billing;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Единая база номеров — одна дверь выдачи «ГГГГММДД-NN» всем документам (10.12.2026, владелец: «единая база номеров-счетов для
 * счетов, актов и договоров с железной очередью, чтобы не было дубликатов»): счета и акты парковки, счета сделок ПРАЙМ и Р.О.С.,
 * договоры (`Offers\DealNumber`). Номер акта — всегда номер счёта (`Invoice::actNo`).
 *
 * Документ месяца страховой — на 1-е число следующего месяца, на своём постоянном месте (`doc_slots`: Альфа Москва -01, Альфа СПб
 * -02, СОГАЗ -03…; месяца без хранения нет — номер пропускается). Прочие номера 1-го числа идут после последнего места: «счета за
 * тачки в этот день железно после них». Новая страховая получает место в конце сразу; место в этот день уже занято — в этот раз
 * следующий свободный, со следующего месяца — своё (`billing:month-numbers` в полночь 1-го).
 *
 * Надёжность: выдача — под одним advisory-замком на всю базу (номеров в день десятки), `code` уникален на всё, `(day, n)` —
 * тоже; звать внутри транзакции документа — сорвалась запись, номер откатывается вместе с ней.
 */
final class DocNumbers
{
    private const LOCK = 7_300_000;

    /**
     * Выдать номер на день: с местом — «Ymd-место», если свободно; иначе следующий за днём.
     *
     * @param  array{seller?: ?string, invoice_id?: ?int, deal_id?: ?int, closing?: ?string}  $ref
     */
    public static function take(CarbonInterface $day, string $kind, array $ref = [], ?int $slot = null): string
    {
        return DB::transaction(function () use ($day, $kind, $ref, $slot) {
            DB::statement('select pg_advisory_xact_lock(?)', [self::LOCK]);
            [$code, $n] = self::free($day, $slot);
            DB::table('doc_numbers')->insert(['code' => $code, 'day' => $day->toDateString(), 'n' => $n, 'kind' => $kind] + self::ref($ref) + ['created_at' => now()]);

            return $code;
        });
    }

    /** Какой номер получит документ сейчас — без записи (предпросмотр черновика). */
    public static function peek(CarbonInterface $day, ?int $slot = null): string
    {
        return self::free($day, $slot)[0];
    }

    /** Свой номер из архива («Отправили сами» за прошлое) — в базу; занят — ошибка у поля, второго такого не будет. */
    public static function claim(string $code, string $kind, array $ref = []): void
    {
        DB::transaction(function () use ($code, $kind, $ref) {
            DB::statement('select pg_advisory_xact_lock(?)', [self::LOCK]);
            if (DB::table('doc_numbers')->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Номер '.$code.' уже есть']);
            }
            $day = self::dayOf($code);
            $n = $day && preg_match('/-(\d{1,4})$/', $code, $m) && ! DB::table('doc_numbers')->where('day', $day->toDateString())->where('n', (int) $m[1])->exists() ? (int) $m[1] : null;
            DB::table('doc_numbers')->insert(['code' => $code, 'day' => $n ? $day->toDateString() : null, 'n' => $n, 'kind' => $kind] + self::ref($ref) + ['created_at' => now()]);
        });
    }

    /** Номер достался документу — кому (счёт записан позже номера; редакция — тем же номером у нового счёта). */
    public static function link(string $code, array $ref): void
    {
        DB::table('doc_numbers')->where('code', $code)->update(array_filter(self::ref($ref), fn ($v) => $v !== null));
    }

    /** День номера «ГГГГММДД-NN»; архивный вид — null. */
    public static function dayOf(?string $code): ?Carbon
    {
        return $code && preg_match('/^(\d{4})(\d{2})(\d{2})-\d+$/', $code, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay() : null;
    }

    /** Место группы документа месяца («p2:park»); нет — с `create` заводится последним. */
    public static function slot(string $group, bool $create = false, ?string $title = null): ?int
    {
        $slot = DB::table('doc_slots')->where('group', $group)->value('slot');
        if ($slot || ! $create) {
            return $slot ? (int) $slot : null;
        }

        return DB::transaction(function () use ($group, $title) {
            DB::statement('select pg_advisory_xact_lock(?)', [self::LOCK]);
            $slot = DB::table('doc_slots')->where('group', $group)->value('slot');
            if ($slot) {
                return (int) $slot;
            }
            $slot = self::lastSlot() + 1;
            DB::table('doc_slots')->insert(['group' => $group, 'slot' => $slot, 'title' => $title, 'created_at' => now(), 'updated_at' => now()]);

            return $slot;
        });
    }

    /** Группа документа месяца, у которой бывает место: реестр страховой и эвакуация, не счёт покупателю. */
    public static function slotted(string $group): bool
    {
        return (bool) preg_match('/^(tow:)?p\d+:[a-z]+$/', $group);
    }

    public static function lastSlot(): int
    {
        return (int) DB::table('doc_slots')->max('slot');
    }

    public static function format(CarbonInterface $day, int $n): string
    {
        return $day->format('Ymd').'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    /** @return array{0: string, 1: int} */
    private static function free(CarbonInterface $day, ?int $slot): array
    {
        $taken = fn (string $code) => DB::table('doc_numbers')->where('code', $code)->exists();
        if ($slot && ! $taken($code = self::format($day, $slot)) && ! DB::table('doc_numbers')->where('day', $day->toDateString())->where('n', $slot)->exists()) {
            return [$code, $slot];
        }
        // 1-е число: места документов месяца — первыми, остальное после последнего места.
        $floor = (int) $day->format('j') === 1 ? self::lastSlot() : 0;
        $n = max($floor, (int) DB::table('doc_numbers')->where('day', $day->toDateString())->max('n')) + 1;
        while ($taken(self::format($day, $n))) {
            $n++;
        }

        return [self::format($day, $n), $n];
    }

    private static function ref(array $ref): array
    {
        return ['seller' => $ref['seller'] ?? null, 'invoice_id' => $ref['invoice_id'] ?? null, 'deal_id' => $ref['deal_id'] ?? null, 'closing' => $ref['closing'] ?? null];
    }
}
