<?php

namespace App\Offers;

use App\Mail\Extraction\Patterns;
use App\Mail\Extraction\Signature;
use App\Mail\Message;
use App\Support\Phone;

/**
 * Телефоны из ответа страховой — пунктами «Показать менеджеру» админу (`Disclosures`); сами менеджеру не идут (03.11.2026,
 * владелец: «менеджеру ничего, пока админ не нажмёт»). До того на странице сделки стоял урезанный текст письма (`ReplyText`,
 * 15.10.2026), и фильтр сумм пропустил «Ваше предложение в сумме 5189000,00 является не актуальным. Максимальная ставка
 * 5500000,00» — менеджер увидел закупочную и ставку аукциона; потом — телефоны сами, без админа.
 */
final class OwnerPhones
{
    /**
     * Телефоны из ответа до подписи, кроме бесплатных 8-800 страховой и номеров сотрудников поставщика (03.12.2026, сделка 578:
     * «Тел. 8 (995) 303-75-81» из подписи Марины Кардышевой встал контактом владельца): подпись отправителя срезана
     * (`Signature::cut` — по имени, «Марина Кардышева» у «Marina Kardysheva», и «С уважением»), номера подписи и у адреса
     * поставщика (`SupplierPhones::ofLetter`) и реестр (`SupplierPhones`) — мимо.
     *
     * @return list<string>
     */
    public static function for(Message $message): array
    {
        $signed = SupplierPhones::ofLetter($message);

        return array_values(array_filter(Patterns::phones(Signature::cut($message->replyText(), $message->from_name)), function (string $p) use ($signed) {
            $n = Phone::normalize($p);

            return ! str_starts_with(preg_replace('/\D+/', '', $p), '7800') && ! ($n && (in_array($n, $signed, true) || SupplierPhones::has($n)));
        }));
    }

    /** Номер из письма — не владельца: из подписи или у адреса поставщика этого письма, или в реестре. */
    public static function foreign(Message $message, ?string $phone): bool
    {
        $n = Phone::normalize((string) $phone);

        return $n !== null && (SupplierPhones::has($n) || in_array($n, SupplierPhones::ofLetter($message), true));
    }
}
