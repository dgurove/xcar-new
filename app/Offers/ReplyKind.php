<?php

namespace App\Offers;

use App\Mail\Message;
use Illuminate\Support\Collection;

/**
 * О чём письмо поставщика по сделке — подзаголовок вкладки «Разобрать ответ» (09.11.2026, владелец: «просто куча „Разобрать
 * ответ“ — непонятно»; начальник просит машины, по которым Альфа написала «ГОТС поступили на реализацию»). Только по своему
 * тексту письма (`Message::replyText`, без цитаты); порядок случаев — порядок разбора. У сделки с несколькими письмами на
 * разборе — отказ или самое новое (`lead`). Письма 09.11: у Альфы шаблоны (счёт, реквизиты, реализация), у Совкомбанка —
 * живая переписка, больше половины — «Понял-принял», «Уточняю».
 */
enum ReplyKind: string
{
    case Declined = 'declined';
    case Paid = 'paid';
    case Invoice = 'invoice';
    case Requisites = 'requisites';
    case Sale = 'sale';
    case ContractReady = 'contract';
    case Booking = 'booking';
    case Handover = 'handover';
    case Docs = 'docs';
    case Question = 'question';
    case Files = 'files';
    case Other = 'other';

    public function title(): string
    {
        return match ($this) {
            self::Declined => 'Поставщик отказал',
            self::Paid => 'Оплата получена',
            self::Invoice => 'Прислали счёт',
            self::Requisites => 'Просят реквизиты',
            self::Sale => 'ГОТС поступили на реализацию',
            self::ContractReady => 'Договор готов',
            self::Booking => 'Запись на подписание',
            self::Handover => 'Готовы передать',
            self::Docs => 'Просят документы',
            self::Question => 'Вопрос поставщика',
            self::Files => 'Прислали документы',
            self::Other => 'Переписка',
        };
    }

    public static function of(Message $message): self
    {
        $text = mb_strtolower($message->replyText());

        return match (true) {
            // «Неактуально, ТС реализовано» (30.11.2026) — первым: остальное по такой сделке уже не важно.
            InsurerReplies::declines($message) => self::Declined,
            // Альфа: «Денежные средства на счету компании, прошу подготовить и подписать с контрагентом ДКП» (18.11.2026).
            InsurerReplies::confirmsPayment($message) => self::Paid,
            // Альфа: «Внимание!!! Оплата принимается только от плательщика по счету!!!» со счётом во вложении.
            preg_match('/оплата\s+принимается\s+только\s+от\s+плательщика|сч[её]т\w*\s+на\s+оплату|(?:во\s+вложении|прилага\w+|направля\w+)\s+сч[её]т|сч[её]т\s+во\s+вложении/u', $text) === 1 => self::Invoice,
            InsurerReplies::asksRequisites($message) => self::Requisites,
            // Объявления (`InsurerReplies::announces`) разбора с 03.12.2026 не заводят — вид остался для прежних разборов.
            InsurerReplies::announces($message) => self::Sale,
            // Альфа: «ДКП подготовлен. Для подписания ДКП приглашаем Вас в офис» (11.11.2026) — до «Готовы передать»: в нём и стоянка.
            SigningLetter::ready($message) => self::ContractReady,
            // Ответ на запись (13.11.2026, `SigningReply`): «записали», «есть на 13.11 11,12,13 на какое записать», «не записан».
            // «На 12:00 занято, можем предложить на 13:00» (01.12.2026) — тоже ответ на запись.
            preg_match('/запис(?:али|ал|ан[аы]?)\b|на\s+какое\s+(?:время\s+)?записать|никто\s+не\s+просил\s+запись|\d{1,2}:\d{2}\s+занят|занят\w*[^.!?\n]{0,40}можем|можем\s+предложить\s+(?:на\s+|в\s+)?\d{1,2}:\d{2}/u', $text) === 1 => self::Booking,
            preg_match('/готов\w*\s+(?:к\s+)?переда|для\s+(?:оплаты\s+и\s+)?вывоза\s+\S+\s*,?\s*прошу\s+связаться|контактное\s+лицо|кто\s+будет\s+передавать/u', $text) === 1
                || OwnerPhones::for($message) !== [] => self::Handover,
            preg_match('/(?:пришлите|прислать|направьте|направить|предоставьте|предоставить|просьба\s+дать|жд(?:у|[её]м))[^.!?\n]{0,80}(?:\bдкп?\b|\bапп\b|\bакт|документ|скан|подписанн|\bос\b)|подтверждающее\s+письмо|вывезли\s+тс\s+или\s+нет|где\s+находятся\s+[^.!?\n]{0,20}оригинал/u', $text) === 1 => self::Docs,
            // «Вопроса поставщика» по знаку «?» нет (03.12.2026, владелец: «я „вопрос поставщика“ не просил»; у ИНСАЙТа «когда можно ожидать
            // для подписания?» от 27.11 висело над «ДКП готов, подписан» 03.12) — письмо идёт по содержанию. `Question` — прежним разборам.
            InsurerReplies::hasFiles($message) => self::Files,
            default => self::Other,
        };
    }

    /**
     * Дела вкладки «Поставщик ответил» (30.11.2026, владелец: «всё в одну кучу свалено, Алина не понимает, что ей делать»): группа —
     * что сделать с письмом, по порядку срочности. Ключ — дело `reply:<ключ>` (`Position::todo`).
     */
    public const ACTIONS = [
        'declined' => 'Поставщик отказал',
        'invoice' => 'Показать счёт менеджеру',
        'answer' => 'Ответить поставщику',
        'show' => 'Показать менеджеру',
        'read' => 'Прочитать',
    ];

    /** Что сделать с таким письмом (`ACTIONS`): просят или спрашивают — ответить; есть что дать менеджеру — показать; прочее — прочитать. */
    public function action(): string
    {
        return match ($this) {
            self::Declined => 'declined',
            self::Invoice => 'invoice',
            self::Docs, self::Sale => 'answer',
            self::Other, self::Question => 'read',
            default => 'show',
        };
    }

    /**
     * Главное письмо сделки на разборе — по нему группа вкладки «Поставщик ответил» и слова в строке: отказ поставщика, иначе самое
     * новое (03.12.2026, владелец по ИНСАЙТу AC26K167913: «ты видишь, что в переписке сейчас?» — «когда можно ожидать для подписания?»
     * от 27.11 перебивало «ДКП готов, подписан» от 03.12, потому что брали по срочности вида). @param Collection<int, Message> $letters
     */
    public static function lead(Collection $letters): ?Message
    {
        $letters = $letters->sortByDesc(fn (Message $m) => $m->date_at?->getTimestamp() ?? 0)->values();

        return $letters->first(fn (Message $m) => self::of($m) === self::Declined) ?? $letters->first();
    }

    /** Вид главного письма сделки на разборе (`lead`). @param Collection<int, Message> $letters */
    public static function forDeal(Collection $letters): self
    {
        return ($lead = self::lead($letters)) ? self::of($lead) : self::Other;
    }
}
