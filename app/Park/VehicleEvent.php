<?php

namespace App\Park;

use App\Mail\Extraction\Intent;
use App\Support\Ago;
use App\Support\Changes;
use App\Support\FastAttributes;
use App\Support\Money;
use App\Support\Plural;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable(['vehicle_id', 'user_id', 'type', 'payload'])]
class VehicleEvent extends Model
{
    use FastAttributes;

    public const UPDATED_AT = null;

    protected $table = 'park_vehicle_events';

    /** Приём, перестановка, погрузка — лента площадок, по ней ставка суток: сутки ТС заново (`StorageDays`). */
    protected static function booted(): void
    {
        $rebuild = function (self $e) {
            if (in_array($e->type, [EventType::Accepted, EventType::Moved, EventType::Departed], true) && ($v = Vehicle::withoutGlobalScopes()->find($e->vehicle_id))) {
                \App\Billing\StorageDays::rebuild($v);
            }
        };
        static::saved($rebuild);
        static::deleted($rebuild);
    }

    protected function casts(): array
    {
        return ['type' => EventType::class, 'payload' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** День в истории — «15 апр» (год, если не этот). */
    private static function day(?string $date): string
    {
        $d = $date ? Carbon::parse($date) : null;

        // Со временем (правка даты календарём, 10.10.2026) — и время: «15 апр, 14:05».
        return $d ? Ago::day($d, strlen((string) $date) > 10) : '—';
    }

    public function text(): string
    {
        $p = $this->payload ?? [];

        return match ($this->type) {
            EventType::Created => match (true) {
                ! empty($p['by_fact']) => 'Заведена по таблице парковки',
                ! empty($p['by_letters']) => 'Заведена по письмам',
                ! empty($p['by_mail']) => 'Заведена из письма',
                default => 'Заведена',
            },
            EventType::Accepted => 'Принята'.(! empty($p['yard']) ? ' на «'.$p['yard'].'»' : '').(! empty($p['pass']) ? ', по QR' : (! empty($p['without_qr']) ? ', без QR' : '')),
            EventType::Moved => ! empty($p['transfer']) ? 'Переведена в другой город'.(! empty($p['from']) ? ' с «'.$p['from'].'»' : '').(! empty($p['to']) ? ' на «'.$p['to'].'»' : '').(! empty($p['note']) ? ': '.$p['note'] : '')
                : 'Переставлена'.(! empty($p['from']) ? ' с «'.$p['from'].'»' : '').(! empty($p['to']) ? ' на «'.$p['to'].'»' : ''),
            EventType::Inspected => 'Осмотрена'.(! empty($p['note']) ? ': '.$p['note'] : ''),
            EventType::Towed => 'Эвакуация'.(! empty($p['note']) ? ': '.$p['note'] : ''),
            EventType::Released => 'Выдана'.(! empty($p['to']) ? ' '.mb_strtolower($p['to']) : '').(! empty($p['pass']) ? ', по QR' : '').(! empty($p['without_qr']) ? ', без QR: '.$p['without_qr'] : '').(! empty($p['unpaid']) ? ', с долгом '.Money::rub($p['unpaid']) : ''),
            EventType::Note => (string) ($p['text'] ?? ''),
            EventType::Updated => (! empty($p['why']) ? $p['why'].': ' : 'Изменена: ').Changes::text($p['fields'] ?? [], $p['changes'] ?? []),
            EventType::PickupPlanned => ! empty($p['at']) ? 'Забор назначен на '.self::day($p['at']) : 'Дата забора снята',
            EventType::DatesChanged => implode(', ', array_filter([
                isset($p['accepted']) ? 'Дата приёма: '.self::day($p['accepted'][0]).' → '.self::day($p['accepted'][1]).(isset($p['source']) ? ' '.(\App\Park\Actions\SetDates::SOURCES[$p['source']] ?? '') : '') : null,
                isset($p['released']) ? 'Дата выдачи: '.self::day($p['released'][0]).' → '.self::day($p['released'][1]) : null,
            ])),
            EventType::FilledFromDocs => (! empty($p['sources']) ? 'Из документов '.implode(', ', array_map(fn ($s) => '«'.$s.'»', $p['sources'])) : 'Из документов').': '.Changes::text($p['fields'] ?? [], $p['changes'] ?? []),
            EventType::DocSent => ($p['direction'] ?? 'out') === 'in' ? 'Получено от вендора: '.($p['doc'] ?? '') : 'Отправлено вендору: '.($p['doc'] ?? ''),
            EventType::DocBack => 'Снята отметка: '.($p['doc'] ?? ''),
            EventType::Scheduled => 'Эвакуация назначена'.(! empty($p['at']) ? ' на '.$p['at'] : '').(! empty($p['from']) ? ', '.$p['from'] : ''),
            EventType::Departed => 'Погружена'.(! empty($p['carrier']) ? ', '.$p['carrier'] : '').(! empty($p['from']) ? ' с «'.$p['from'].'»' : ''),
            EventType::Assigned => 'Исполнитель: '.($p['user'] ?? ''),
            EventType::Cancelled => 'Не привезена'.(! empty($p['reason']) ? ': '.$p['reason'] : ''),
            EventType::Linked => 'Связана с предложением № '.($p['number'] ?? ''),
            EventType::Unlinked => 'Снята с продажи (была № '.($p['number'] ?? '').')',
            EventType::Charged => 'Начислено: '.($p['title'] ?? '').', '.Money::rub($p['amount'] ?? 0),
            EventType::Invoiced => 'Счёт '.($p['label'] ?? '').' на '.Money::rub($p['amount'] ?? 0).(! empty($p['party']) ? ', плательщик '.$p['party'] : ''),
            EventType::Owed => 'Должны '.($p['party'] ?? '').' '.Money::rub($p['amount'] ?? 0),
            EventType::Paid => 'Оплата '.Money::rub($p['amount'] ?? 0).' по счёту '.($p['label'] ?? '').(($p['left'] ?? 0) > 0 ? ', остаток '.Money::rub($p['left']) : ''),
            EventType::InvoiceVoided => 'Счёт '.($p['label'] ?? '').' аннулирован',
            EventType::Letter => (isset($p['intent']) && ($i = Intent::tryFrom($p['intent'])) && $i !== Intent::Other ? $i->title() : 'Письмо').' от '.($p['from'] ?? '').': '.($p['subject'] ?? 'без темы'),
            EventType::LetterAnswered => 'Ответили на письмо'.(isset($p['subject']) ? ': '.$p['subject'] : ''),
            EventType::Called => ! empty($p['reached']) ? 'Дозвонились: '.($p['outcome'] ?? '').(! empty($p['at']) ? ' '.$p['at'] : '') : 'Не дозвонились'.(! empty($p['again']) ? ', снова '.$p['again'] : ''),
            EventType::Sold => 'Данное ТС реализовано'.(! empty($p['who']) ? ', заберёт '.$p['who'] : ''),
            EventType::ReleaseRefused => 'От получения отказался'.(! empty($p['note']) ? ': '.$p['note'] : ''),
            EventType::ReportSent => ($p['what'] ?? 'Отчёт').(($p['what'] ?? '') === 'Фото и документы' ? ' отправлены' : ' отправлен').' вендору'
                .(isset($p['photos']) || isset($p['docs']) ? ': '.implode(', ', array_filter([! empty($p['photos']) ? $p['photos'].' фото' : null, ! empty($p['docs']) ? $p['docs'].' '.Plural::of((int) $p['docs'], ['документ', 'документа', 'документов']) : null])) : ''),
            EventType::Restored => 'Снова ждём'.(! empty($p['reason']) ? ': '.$p['reason'] : ''),
            EventType::IntakeUndone => 'Приём отменён'.(! empty($p['reason']) ? ': '.$p['reason'] : ''),
            EventType::ReleaseUndone => 'Выдача отменена'.(! empty($p['reason']) ? ': '.$p['reason'] : ''),
            EventType::PickupLinkSent => 'Ссылка на анкету покупателя отправлена вендору',
            EventType::PickupLinkRenewed => 'Ссылка на анкету покупателя заменена, прежняя отключена',
            EventType::BuyerForm => 'Покупатель заполнил анкету: '.($p['name'] ?? '').(! empty($p['date']) ? ', заберёт '.$p['date'] : ''),
            EventType::BuyerConfirmed => 'Покупатель подтверждён'.(! empty($p['name']) ? ': '.$p['name'] : '').(! empty($p['note']) ? ', '.$p['note'] : ''),
            EventType::BuyerRejected => 'Не покупатель'.(! empty($p['name']) ? ': '.$p['name'] : '').(! empty($p['reason']) ? ', '.$p['reason'] : ''),
            EventType::DropoffLinkSent => 'Ссылка на анкету собственника отправлена вендору',
            EventType::DropoffLinkRenewed => 'Ссылка на анкету собственника заменена, прежняя отключена',
            EventType::DropoffForm => 'Собственник заполнил анкету: '.($p['name'] ?? '').(! empty($p['driver']) ? ', привезёт водитель '.$p['driver'] : '').(! empty($p['date']) ? ', '.$p['date'] : ''),
            EventType::DropoffRejected => 'Анкета собственника сброшена'.(! empty($p['name']) ? ': '.$p['name'] : '').(! empty($p['reason']) ? ', '.$p['reason'] : ''),
        };
    }
}
