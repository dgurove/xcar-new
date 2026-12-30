<?php

namespace App\Mail\Reading;

use App\Mail\Candidate;
use App\Mail\Extraction\Code;
use App\Mail\Extraction\CodeMatcher;
use App\Mail\Extraction\Extractor;
use App\Mail\Extraction\Intent;
use App\Mail\Extraction\ParkExtractor;
use App\Mail\Extraction\QuotationStripper;
use App\Mail\Extraction\Templates\Template;
use App\Mail\Message;
use App\Mail\Scope;
use App\Offers\Pricing;
use Illuminate\Support\Facades\DB;

/**
 * Чтение письма — один раз. Результат лежит у письма (`parsed`: поля ТС и заявки, номера-тождества, смысл,
 * свои слова без цитат и подписи) с версией читалки; номера дублируются в `mail_message_keys` для индекса.
 * Ветки, цепочки «Из писем», привязка к ТС — всё считается из `parsed`, само письмо больше никто не разбирает.
 * Поменялись правила — поднять VERSION, `mail:read` перечитает только старые письма. Документы парковки — их
 * текстовым слоем или прочитанным «✨ Распознать» (`DocumentText::layer`); сам OCR письмо не запускает.
 */
final class ReadLetter
{
    public const VERSION = 22;

    public function __construct(private ParkExtractor $park, private Extractor $offers, private CodeMatcher $codes) {}

    /** @return array{fields: array, keys: list<string>, intent: ?string, own_text: string, forward_note: ?string} */
    public function read(Message $message): array
    {
        $message->loadMissing(['account', 'attachments']);
        $body = $message->text_body ?: strip_tags((string) $message->html_body);
        $isPark = $message->account?->scope === Scope::Park;
        $fields = $isPark
            ? $this->park->extract($message->subject, $body, $message->from_email, $message->date_at, $message->attachments)
            : $this->offers->extract($message->subject, $body, $message->from_email, $message->date_at, $message->attachments);
        $fields = self::withoutSupplierPhones($message, $fields);
        // У писем с предложениями смысла нет, кроме служебного: «Вход с нового устройства» не даёт ни полей, ни номеров.
        $intent = match (true) {
            $isPark => Intent::ofMessage($message),
            Intent::isBounce($message->subject, $message->from_email) => Intent::Bounce,
            Intent::isService($message->subject, $message->from_email) => Intent::Auto,
            default => null,
        };
        $own = QuotationStripper::ownText($body);
        // Цена в записке сотрудника над пересылкой — главнее сумм в письме вендора (`Template::notedPrice`).
        $note = QuotationStripper::forwardNote($body);
        if (! $isPark && ($price = Template::notedPrice($note)) && $price >= Pricing::MIN) {
            $fields['floor_price'] = ['value' => $price, 'source' => 'note'];
        }

        return [
            'fields' => $fields,
            'keys' => $this->keys($message, $fields, $intent, $own),
            'intent' => $intent?->value,
            'own_text' => mb_substr(Intent::excerpt($own !== '' ? $own : $body, 2000), 0, 2000),
            'forward_note' => $note,
        ];
    }

    /** Прочитать и сохранить: `parsed`, версия, смысл, номера в индексе. */
    public function apply(Message $message): array
    {
        $parsed = $this->read($message);
        DB::transaction(function () use ($message, $parsed) {
            $message->forceFill(['parsed' => $parsed, 'parser_version' => self::VERSION, 'intent' => $parsed['intent']])->saveQuietly();
            DB::table('mail_message_keys')->where('message_id', $message->id)->delete();
            if ($parsed['keys']) {
                DB::table('mail_message_keys')->insert(array_map(fn ($k) => ['message_id' => $message->id, 'key' => $k], $parsed['keys']));
            }
        });

        return $parsed;
    }

    /**
     * Номера сотрудников поставщика — не владелец (03.12.2026, сделка 578: «Тел. 8 (995) 303-75-81» из подписи Марины Кардышевой
     * лёг в `insured_phone`): номер подписи, у адреса поставщика или из реестра (`OwnerPhones::foreign`) выпадает из `insured_phone`
     * (с ним и `insured_name` — взят рядом), `phones` и `contacts`.
     */
    private static function withoutSupplierPhones(Message $message, array $fields): array
    {
        $foreign = fn ($p) => \App\Offers\OwnerPhones::foreign($message, is_string($p) ? $p : null);
        if (isset($fields['insured_phone']) && $foreign($fields['insured_phone']['value'] ?? null)) {
            unset($fields['insured_phone'], $fields['insured_name']);
        }
        if (isset($fields['phones'])) {
            $phones = array_values(array_filter((array) $fields['phones']['value'], fn ($p) => ! $foreign($p)));
            if ($phones) {
                $fields['phones']['value'] = $phones;
            } else {
                unset($fields['phones']);
            }
        }
        if (isset($fields['contacts'])) {
            $contacts = array_values(array_filter((array) $fields['contacts']['value'], fn ($c) => ! $foreign($c['phone'] ?? null)));
            if ($contacts) {
                $fields['contacts']['value'] = $contacts;
            } else {
                unset($fields['contacts']);
            }
        }

        return $fields;
    }

    /**
     * Тождества письма: номер убытка (все из темы — «выдать ТС А и Б» касается обеих машин), VIN, госномер. У CRM ещё каждая ТС из
     * документов (`Extractor::cars`) и два номера в своих словах письма (30.12.2026: вторая ТС письма «ОПЛАТА ТС» пропала молча);
     * три и больше — письмо-список (`CodeMatcher::isList`), его номера ни к чему не привязывают.
     * Бухгалтерия и автоответы номеров не дают: отчёт-акт со списком VIN связал бы десятки цепочек.
     *
     * @return list<string>
     */
    private function keys(Message $message, array $fields, ?Intent $intent, string $own): array
    {
        if (in_array($intent, [Intent::Billing, Intent::Auto, Intent::Bounce], true)) {
            return [];
        }
        $keys = Candidate::identities($fields, null);
        // Все номера убытка темы — и у парковки, и у CRM: по ним привязка ветки к ТС или предложению (`LinkThread`).
        foreach ($this->codes->findAll($message->subject) as $code) {
            $keys[] = 'code:'.Code::key($code);
        }
        if ($message->account?->scope === Scope::Offers) {
            foreach ($fields['cars']['value'] ?? [] as $car) {
                array_push($keys, ...Candidate::identities($car, null));
            }
            $named = array_unique(array_map(fn ($c) => 'code:'.Code::key($c), $this->codes->findAll($own)));
            if (count($named) > 1 && count($named) < CodeMatcher::LIST_FROM) {
                array_push($keys, ...$named);
            }
        }

        return array_values(array_unique($keys));
    }
}
