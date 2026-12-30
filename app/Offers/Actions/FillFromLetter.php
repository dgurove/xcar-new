<?php

namespace App\Offers\Actions;

use App\Cars\Actions\FillCar;
use App\Cars\Jobs\ReadCarDocs;
use App\Cars\OwnerContacts;
use App\Cars\Settlement;
use App\Cars\Sources\Collect;
use App\Cars\Vin\VinAutofill;
use App\Mail\Actions\LinkThread;
use App\Mail\Message;
use App\Mail\Scan\AutoScan;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Pricing;
use App\Vendors\Vendor;

/**
 * Письмо вендора по уже заведённому предложению дописывает его пустые поля (13.10.2026, начальник: «письмо от
 * Т-Страхования пришло, уведомление было, а в сделке не спарсилось» — у Ranger так и не встал VIN из письма). Вписанное
 * руками не трогаем никогда.
 * - Контакт и место осмотра — в любом состоянии, для CRM (04.10.2026). Менеджеру сами не идут: только пунктами, что показал
 *   админ (`Disclosures`, 03.11.2026).
 * - У черновика — машина через `Cars\Actions\FillCar` (VIN, год, марка, модель, цвет, пробег, город, срок ответа; сторож
 *   `Identity`, зеркало в ТС парковки), характеристики по VIN, закупочная, цена собственника, вендор и адрес для писем.
 *   Есть вложения — черновик читает свои документы сам (`AutoScan`), как заведённый из письма.
 * Письмо вендора — и пересылка сотрудника (`isFromVendor`). Пишет только письмо ровно этой машины: один номер убытка, и
 * он у предложения; без номера — VIN предложения.
 */
final class FillFromLetter
{
    public function __construct(private UpdateOffer $update, private FillCar $car) {}

    /** `$read` — ставить чтение документов (`AutoScan`); разовая сверка без записи его не ставит. */
    public function __invoke(Offer $offer, Message $message, bool $read = true): void
    {
        // Черновик у поставщика (partner.xcar.ru) письма не заполняют: прочтутся, когда он отдаст цену (`Partner\Handover`).
        if (! $message->isFromVendor() || ! self::about($offer, $message) || LinkThread::otherCar($offer, $message) || $offer->heldByPartner()) {
            return;
        }
        // Что письмо говорит о машине — в варианты полей (`Cars\Sources`); спорное с вписанным — выбором в карточке.
        ReadCarDocs::dispatch((int) $offer->car_id);
        $data = [];
        // Наш сотрудник — не владелец (01.12.2026, 770985/2026: «по оплате и вывозу свяжитесь с нашим представителем, Екатерина
        // +79099119119» — Катя встала в контакты владельца): телефоны админов и модераторов из письма не берём.
        // Номер сотрудника поставщика — тоже не владелец (03.12.2026, сделка 578: «Тел. 8 (995) 303-75-81» из подписи Марины
        // Кардышевой встал первым контактом, менеджер позвонил ей): подпись и адрес поставщика этого письма и реестр (`SupplierPhones`).
        $staff = [...\App\Users\User::staffContacts()['phones'], ...\App\Offers\SupplierPhones::ofLetter($message)];
        $ours = fn ($phone) => in_array(\App\Support\Phone::normalize((string) $phone), $staff, true) || \App\Offers\SupplierPhones::has((string) $phone);
        foreach (['insured_name' => 'insured_name', 'insured_phone' => 'insured_phone', 'inspection_address' => 'location'] as $column => $field) {
            $value = trim((string) $message->field($field));
            if ($field !== 'location' && $ours($message->field('insured_phone'))) {
                continue;
            }
            if ($value !== '' && blank($offer->{$column})) {
                $data[$column] = $value;
            }
        }
        // Все контакты владельца из письма (17.11.2026) — когда списка ещё нет: вписанный владелец (имя, телефон) остаётся первым,
        // контакты письма — за ним, один номер — один раз (`OwnerContacts::sync` поставит из списка прежние поля).
        $contacts = array_values(array_filter(OwnerContacts::clean((array) $message->field('contacts')), fn ($c) => ! $ours($c['phone'])));
        if ($contacts && ! OwnerContacts::listed($offer)) {
            $data['insured_contacts'] = OwnerContacts::clean([...OwnerContacts::of($offer), ...$contacts]);
            unset($data['insured_name'], $data['insured_phone']);
        }
        // Идущая сделка (25.11.2026, владелец: «что из письма парсится — в админке встаёт само»): новый телефон владельца из письма
        // («Готовы к передаче – 8-988-…», `OwnerPhones`) при заполненной карточке — следующим контактом, а не мимо неё.
        if ($offer->state !== OfferState::Draft && ! isset($data['insured_phone'], $data['insured_contacts'])) {
            $known = collect(OwnerContacts::of($offer))->pluck('phone')->map(fn ($p) => \App\Support\Phone::normalize((string) $p))->filter()->all();
            $fresh = collect([$message->field('insured_phone'), ...\App\Offers\OwnerPhones::for($message)])->filter()
                ->map(fn ($p) => \App\Support\Phone::normalize((string) $p))->filter()->unique()->reject(fn ($p) => in_array($p, $known, true) || $ours($p))->values();
            // Карточка без телефона, а он есть только строкой письма («Готовы к передаче – 8-988-967-10-40», BMW X5 915891/2026) — первым.
            if (! $known && $fresh->isNotEmpty() && ! isset($data['insured_phone']) && blank($offer->insured_phone)) {
                $data['insured_phone'] = \App\Support\Phone::format($fresh->first());
            } elseif ($known && $fresh->isNotEmpty()) {
                $name = trim((string) $message->field('insured_name')) ?: null;
                $data['insured_contacts'] = OwnerContacts::clean([...OwnerContacts::of($offer), ...$fresh->map(fn ($p) => ['name' => $name, 'phone' => $p])->all()]);
                unset($data['insured_name'], $data['insured_phone']);
            }
        }
        $log = ['letter' => $message->id];
        // VIN из письма поставщика об этой машине — в пустое поле сразу, в любом состоянии и из ответа «RE:» (15.11.2026,
        // владелец: «в письме от Т-Страхования VIN сообщается, его надо парсить и в машину добавлять автоматически»; у сделки и
        // ответа он вставал только позже, через источники). Вписанный человеком и VIN другой машины `FillCar` не трогает.
        $vin = $message->fields()['vin'] ?? null;
        if ($vin && blank($offer->vin) && ($offer->state !== OfferState::Draft || AutoOffer::notAnOffer((string) $message->subject, '', []))) {
            ($this->car)($offer, ['vin' => $vin], null, FillCar::EMPTY, log: $log);
            $offer->refresh();
        }
        if ($offer->state !== OfferState::Draft) {
            $data && ($this->update)($offer, $data, null, $log);

            return;
        }
        $body = $message->text_body ?: strip_tags((string) $message->html_body);
        if (AutoOffer::notAnOffer((string) $message->subject, $body, $message->attachments->pluck('filename')->all())) {
            $data && ($this->update)($offer, $data, null, $log);

            return;
        }
        $chosen = array_intersect_key($message->fields(), array_flip(['vin', 'year', 'brand', 'model', 'color', 'mileage', 'city', 'deadline']));
        if (! isset($chosen['city']) && ($place = Settlement::inAddress((string) $message->field('location'))['name'] ?? null)) {
            $chosen['city'] = ['value' => $place];
        }
        // Город без региона (село из документа) — с регионом из темы письма, когда с ним место находится (18.11.2026).
        if (isset($chosen['city']['value']) && empty($chosen['city']['region']) && ($area = Collect::area([$message]))
            && (Settlement::resolve((string) $chosen['city']['value'], $area) || ! Settlement::resolve((string) $chosen['city']['value']))) {
            $chosen['city']['region'] = $area;
        }
        // Город из документа или подписи письма с регионом («Город нахождения Шушары»), которого справочник не знает, — как написано (`Settlement::orFree`): пусто хуже.
        if ((($chosen['city']['source'] ?? null) === 'file' || ! empty($message->fields()['city']['region'])) && ! Settlement::resolve((string) $chosen['city']['value'], $chosen['city']['region'] ?? null)
            && ($place = Settlement::orFree((string) $chosen['city']['value'], $chosen['city']['region'] ?? null))) {
            $chosen['city'] = ['value' => $place['name'], 'region' => $chosen['city']['region'] ?? null, 'create' => true];
        }
        $written = ($this->car)($offer, $chosen, null, FillCar::EMPTY, log: $log);
        $offer->refresh();

        $vendorId = $message->field('vendor_id');
        $prices = $offer->floor_price ? [] : Pricing::fromLetter($offer->vendor_id ?? ($vendorId ? (int) $vendorId : null), (int) $message->field('floor_price'), (int) $message->field('max_bid'));
        $data += array_filter([
            'floor_price' => $prices['floor_price'] ?? null,
            'value' => $offer->value ? null : $prices['value'] ?? null,
            'owner_price' => ! $offer->owner_price && (int) $message->field('owner_price') > 0 ? (int) $message->field('owner_price') : null,
            'vendor_id' => ! $offer->vendor_id && $vendorId ? (int) $vendorId : null,
            'contact_email' => blank($offer->contact_email) ? $message->field('sender') : null,
            'contact_name' => blank($offer->contact_name) ? $message->field('contact_name') : null,
        ], fn ($v) => $v !== null && $v !== '');
        if (isset($data['vendor_id']) && $offer->prices_include_vat === null) {
            $data['prices_include_vat'] = Vendor::offersVat($data['vendor_id']);
            $data['supplier_vat'] = Vendor::supplierVat($data['vendor_id']);
        }
        // Характеристики по VIN — в пустые, как у черновика, заведённого из письма (`PromoteCandidate::data`).
        if ($offer->vin && in_array('vin', $written, true)) {
            foreach (app(VinAutofill::class)->suggest($offer->vin)['values'] as $field => $value) {
                if ($value !== null && blank($offer->{$field}) && ! isset($data[$field]) && $field !== 'brand_id' && $field !== 'model_id') {
                    $data[$field] = $value instanceof \BackedEnum ? $value->value : $value;
                }
            }
        }
        if ($data) {
            ($this->update)($offer, $data, null, $log);
        }
        // Файлы письма едут задачей (`ImportThreadFiles`), документы читаются после них — как у черновика из письма.
        if ($read && $message->attachments->isNotEmpty()) {
            AutoScan::await($offer);
        }
    }

    /** Письмо ровно об этой машине: один номер убытка — номер предложения; без номера — её VIN. */
    public static function about(Offer $offer, Message $message): bool
    {
        $codes = array_values(array_filter($message->keys(), fn ($k) => str_starts_with($k, 'code:')));
        if ($codes) {
            return count($codes) === 1 && $offer->claim_ref_key && $codes[0] === 'code:'.$offer->claim_ref_key;
        }

        return $offer->vin && in_array('vin:'.$offer->vin, $message->keys(), true);
    }
}
