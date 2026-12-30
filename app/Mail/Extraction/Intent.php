<?php

namespace App\Mail\Extraction;

use App\Mail\Direction;
use App\Mail\Message;

/**
 * Смысл письма страховой о ТС на парковке: заявка на приём, «реализовано, покупатель заберёт», покупатель хочет
 * осмотреть, просят фото или акт, сообщают, что принято, выдана («подписанный АПП», «вывез»), бухгалтерия
 * (отчёт-акт, счета, сверка), «не вывезено», вопрос, прочее. По нему цепочка писем
 * кандидата получает этап (`Chains\ChainBuilder::fold`), а у ТС в деле появляется шаг «Нужно ответить».
 */
enum Intent: string
{
    case Intake = 'intake';
    case Sold = 'sold';
    case Inspect = 'inspect';
    case Docs = 'docs';
    case Accepted = 'accepted';
    case Released = 'released';
    case Billing = 'billing';
    case CancelRelease = 'cancel_release';
    case Question = 'question';
    case Hold = 'hold';
    case Auto = 'auto';
    /** Наше письмо не дошло: ответ почтового сервера (16.10.2026 — отбитое Яндексом как спам лежало в «Прочем»). */
    case Bounce = 'bounce';
    case Other = 'other';

    /**
     * Служебные письма — правила здесь, но у сторон они разные, и это намеренно. Парковка: тема служебная, только если
     * с этого начинается («ТС не доставлено на стоянку» — заявка, не недоставка письма), а robot@ и notify@ страховых
     * присылают заявки. В offer@ людей с такими темами нет — там шире: почтовые сервисы, вход, пароль, роботы.
     */
    private const PARK_SENDERS = '/^(?:security|mailer-daemon|no-?reply|postmaster|notification|noreply\w*)@/iu';

    private const PARK_SUBJECTS = '/^\s*(?:automatic reply|autoreply|автоматический ответ|автоответ|undeliverable|отзыв|delivery status|mail delivery|out of office|уведомление о регистрации|ваше сообщение не доставлено|вход с нового устройства|в аккаунт пытаются войти|добавлен номер телефона)\b/iu';

    // Рассылки самой почты (VK WorkSpace с info@biz.mail.ru, 29.10.2026) — тоже служебное.
    private const OFFER_SENDERS = '/^(?:security|noreply|no-reply|no_reply|notify|notifications?|mailer-daemon|postmaster|robot)@|@(?:biz|id|corp)\.mail\.ru$/i';

    private const OFFER_SUBJECTS = '/вход с нового устройства|пытаются войти|восстановлени\w* пароля|подтвердите (?:адрес|почту|пересылку)|автоответ|out of office|undeliver|не доставлено/iu';

    private const BOUNCE_SENDERS = '/^(?:mailer-daemon|postmaster|mail-?daemon)@/i';

    // Русская тема — только с начала и про сообщение: «ТС не доставлено на стоянку» у парковки — заявка, не недоставка.
    private const BOUNCE_SUBJECTS = '/^\s*(?:ваше\s+)?(?:сообщение|письмо)\s+не\s+(?:может\s+быть\s+)?доставлено|undeliver|delivery\s+status\s+notification|delivery\s+(?:has\s+)?failed|mail\s+delivery\s+(?:failed|subsystem)|mail\s+failure|returned\s+mail|delivery\s+failure/iu';

    /** Почта пишет сама о себе: вход в аккаунт, VK WorkSpace, отказ сервера (`Mail\Unhandled::ofMailService`). Только по адресу — тему пишет кто угодно. */
    private const MAIL_SERVICE = '/^(?:mailer-daemon|postmaster|mail-?daemon)@|@(?:(?:biz|id|corp)\.mail\.ru|workspace\.vk\.ru)$/i';

    public static function mailService(?string $fromEmail): bool
    {
        return preg_match(self::MAIL_SERVICE, trim((string) $fromEmail)) === 1;
    }

    /** Ответ почтового сервера о недоставке нашего письма: «Ваше сообщение не доставлено», mailer-daemon@. */
    public static function isBounce(?string $subject, ?string $fromEmail): bool
    {
        return preg_match(self::BOUNCE_SENDERS, (string) $fromEmail) === 1 || preg_match(self::BOUNCE_SUBJECTS, (string) $subject) === 1;
    }

    /** До кого не дошло: первый адрес после «не может быть доставлено» / «could not be delivered», иначе первый в тексте. */
    public static function bounceRecipient(?string $body): ?string
    {
        $text = (string) $body;
        if (preg_match('/(?:не\s+мо(?:жет|гло)\s+быть\s+доставлен|не\s+доставлен|could\s+not\s+be\s+delivered|delivery\s+to\s+the\s+following|failed\s+recipients?|undeliverable\s+to)(.{0,600})/isu', $text, $m)) {
            $text = $m[1];
        }

        return preg_match('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', $text, $e) ? mb_strtolower($e[0]) : null;
    }

    /** Служебное: смысла о машине нет (автоответ, недоставка). */
    public static function silent(?string $value): bool
    {
        return in_array($value, [self::Auto->value, self::Bounce->value], true);
    }

    /** Служебное письмо ящика предложений (offer@): не предложение, полей не даёт. */
    public static function isService(?string $subject, ?string $fromEmail): bool
    {
        return preg_match(self::OFFER_SENDERS, (string) $fromEmail) === 1 || preg_match(self::OFFER_SUBJECTS, (string) $subject) === 1;
    }

    public static function of(?string $subject, ?string $body): self
    {
        // Только свои слова письма: цитаты и подпись внизу про другое («ТС продано» в истории переписки).
        $text = self::body($body);
        $all = trim((string) $subject)."\n".$text;
        // Служебное: автоответ, недоставка, отзыв письма, рассылка — не письмо о ТС.
        if (preg_match(self::PARK_SUBJECTS, (string) $subject)
            || preg_match('/^\s*(?:в данный момент|с \d{2}\.\d{2}\.\d{2,4}[^\n]{0,40}(?:отпуск|отсутству))|нахожусь в отпуске|отсутствую (?:на рабочем месте|в офисе)|доступ к почте ограничен|delivery has failed|хотел бы отозвать сообщение|отписаться от рассылки|unsubscribe|дайджест|зарегистрировано в автоматическом режиме|письмо создано автоматически/iu', $text)) {
            return self::Auto;
        }
        if (preg_match('/\bне\s+вывезен/iu', $text)) {
            return self::CancelRelease;
        }
        if (preg_match('/не\s+выдавать|выдачу\s+(?:приостановить|отложить)|не\s+передавать\s+(?:ТС|ГОТС|машину)/iu', $text)) {
            return self::Hold;
        }
        if (self::billing($subject, $text)) {
            return self::Billing;
        }
        // «Покупатель вчера вывез ГОТС, акт необходимо закрыть» — уже выдана, не «заберёт».
        if (preg_match('/\bвывез(?:ла|ло)?\b/iu', $text) && ! preg_match('/планиру|ближайш|сегодня|завтра|забер[ёе]т|вывезет|вывезут/iu', $text)) {
            return self::Released;
        }
        if ((preg_match('/осмотр/iu', $text) && preg_match('/покупател|допустить/iu', $text)) || preg_match('/(?:назначить|организовать|провести|прошу|просьба)\s+(?:\w+\s+){0,2}осмотр/iu', $text)) {
            return self::Inspect;
        }
        // «Страхователь планирует передать ТС 06.08» — это приём, хоть и «передать ТС»; продажа — про покупателя.
        if (preg_match('/(?:страховател|клиент|собственник)\w*[^\n]{0,40}(?:планирует|хочет|готов|сможет|привез|передаст|сдаст)/iu', $text) && ! preg_match('/покупател|реализован|продан/iu', $text)) {
            return self::Intake;
        }
        if (ParkExtractor::soldNotice($subject, $text)) {
            return self::Sold;
        }
        // Заявка на приём — по устойчивым оборотам страховых; «просьба прислать скан акта» внутри такой заявки — не просьба о бумагах.
        if (preg_match('/связаться\s+с\s+клиентом|прошу\s+принять|согласован\s+при[её]м|организовать(?:\s+[\d.]+)?\s+(?:при[её]м|перемещение|эвакуацию|выездной\s+при[её]м)|сам\w*(?:\s+с\s+вами)?\s+свяжется|подъедет\s+в\s+офис|готов\w*\s+к\s+передаче|документы\s+для\s+при[её]ма|\bна\s+вывоз|вывоз\s+(?:ГОТС|ТС)|просьба\s+принять|направление\s+на\s+(?:хранение|стоянку)/iu', $all)) {
            return self::Intake;
        }
        if (preg_match('/ожида\w*\s+фото|направ\w+[^\n]{0,60}(?:акт|скан|фото|ЭПТС|ПТС)|присла\w+[^\n]{0,40}(?:фото|скан|ДКП)|жд[её]м\s+от\s+вас\s+фото|фото\s+принят|нет\s+подписи|нет\s+2-й\s+стороны|подтверди\w+[^\n]{0,60}направ|исправленн\w+\s+акт|скан\w*\s+[^\n]{0,30}(?:ЭПТС|ПТС|акт)|заполнить[^\n]{0,30}акт|(?:отсутствует|нет)\s+(?:печат|подпис)|результат\w*\s+при[её]ма/iu', $text)) {
            return self::Docs;
        }
        // «ТС принято?» — вендор спрашивает, а не сообщает: приёмом это не считается.
        if (preg_match('/(?:ГОТС\s+принят|ТС\s+(?:передано|принято|принята))[^.!\n]{0,60}\?/iu', $text)) {
            return self::Question;
        }
        if (preg_match('/ГОТС\s+принят|ТС\s+(?:передано|принято|принята)|по\s+принят\w+\s+(?:ТС|ГОТС)/iu', $all)) {
            return self::Accepted;
        }
        if (preg_match('/\b(?:прием|приём|приемка|приёмка)\s+(?:ГОТС|ТС)\b|вывезти|забрать\s+(?:ТС|ГОТС)|передач[аеи]\s+(?:ТС|ГОТС)/iu', $all)) {
            return self::Intake;
        }
        if (mb_strlen($text) <= 300 && str_contains($text, '?')) {
            return self::Question;
        }

        return self::Other;
    }

    /** Тема бухгалтерской переписки: месячные отчёты и сверки с вендором — вся ветка про десятки машин, не про одну. */
    public static function billingSubject(?string $subject): bool
    {
        $s = Patterns::cleanSubject($subject);
        $period = 'за\s+(?:январ|феврал|март|апрел|ма[йя]|июн|июл|август|сентябр|октябр|ноябр|декабр)\w*(?:\s*[-–]\s*\w+)?\s*20\d\d';
        $months = '(?:январ|феврал|март|апрел|ма[йя]|июн|июл|август|сентябр|октябр|ноябр|декабр)\w*';

        return (bool) preg_match('/отч[её]т-?акт|акт\w*\s+(?:об\s+оказан|выполненн)|акты\s+хранения|\bсч[её]т(?:а|ов)?\b|сверк|согласовани[ея]\s+акт|'.$period
            .'|^стоянка\s+(?:ип|ооо|«)|^(?:стоянка|акт|отч[её]т)\b[^\n]{0,40}'.$months.'|^'.$months.'\s*(?:[-–]\s*'.$months.'\s*)?20\d\d|пролонгаци|договор\w*\s+хранения|реквизиты/iu', $s);
    }

    public static function billing(?string $subject, string $text): bool
    {
        if (self::billingSubject($subject)) {
            return true;
        }
        $period = 'за\s+(?:январ|феврал|март|апрел|ма[йя]|июн|июл|август|сентябр|октябр|ноябр|декабр)\w*(?:\s*[-–]\s*\w+)?\s*20\d\d';

        // В теме — и счета; в тексте только отчёты и сверки: «покупатель оплатит счёт за хранение» — ещё выдача, не бухгалтерия.
        return (bool) preg_match('/отч[её]т-?акт|акт\w*\s+(?:об\s+оказан|выполненн)|акты\s+хранения|сверк|период\s+нахождения|'.$period.'/iu', mb_substr($text, 0, 400));
    }

    /** Наше письмо: «подписанный АПП», «по выданному ТС», файл «акт выдачи» — ТС выдана; «по принятому ТС», файл с актом — принята. */
    public static function ofOutgoing(?string $subject, ?string $body, array $filenames = []): self
    {
        $text = self::body($body);
        // Отчёт-акт за месяц и сверки — не акт приёма, хоть в имени и «акт».
        $files = collect($filenames)->reject(fn ($f) => preg_match('/отч[её]т|сверк|\.xlsx?$|\.docx?$|за\s+(?:январ|феврал|март|апрел|ма[йя]|июн|июл|август|сентябр|октябр|ноябр|декабр)/iu', (string) $f));
        // «Фотоотчёт и документы по принятому ТС» — приём, хоть у СОГАЗа и файл «Апп» (акт приёма-передачи на хранение),
        // и «закрывающие документы по принятому ТС» тоже: без этой оговорки такие письма выдавали ТС (ReleaseByLetters).
        $intake = preg_match('/по\s+принят\w+\s+(?:ТС|ГОТС)|фотоотч[её]т/iu', $text) && ! preg_match('/подписанн\w+\s+АПП|по\s+выданн\w+/iu', $text);
        // «Переподписанный АПП» — исправленный акт, что уже был (08.12.2026, Z691/046/10631/26: у Альфы АПП — и акт приёма,
        // переподписанный акт приёма выдал стоящую ТС, CRM убрала её в архив «продана не через нас»): ни выдачей, ни приёмом не считается.
        $resigned = (bool) preg_match('/переподпис/iu', $text.' '.$files->implode(' '));
        // Выдача — раньше бухгалтерии: СОГАЗу закрывающие документы по выданной ТС шлют в ветке «Стоянка ИП Кузнецов».
        if (! $intake && ! $resigned && (preg_match('/подписанн\w+\s+АПП|по\s+выданн\w+\s+(?:ТС|ГОТС)|закрывающие\s+документы/iu', $text)
            || $files->contains(fn ($f) => preg_match('/акт\w*\s+выдач|\bапп\b/iu', (string) $f)))) {
            return self::Released;
        }
        if (preg_match('/(?:ТС|ГОТС|машин[ау]|автомобиль)\s+(?!не\s)(?:выдали|выдан[аоы]?|забрали|вывезли)\b|покупатель\s+(?!не\s)(?:забрал|вывез)\b/iu', $text)) {
            return self::Released;
        }
        if (self::billingSubject($subject)) {
            return self::Billing;
        }
        // Ответ Альфе СПб на «заявку на приём» — без слов, одни фото: это фотоотчёт о принятой ТС. «Да, ТС привезли 09.04» — тоже принята.
        $photos = $files->filter(fn ($f) => preg_match('/\.(?:jpe?g|png|heic)$/iu', (string) $f))->count();
        if (preg_match('/по\s+принят\w+\s+(?:ТС|ГОТС)|по\s+при[её]му\s+(?:ТС|ГОТС)|принят[аоы]?\s+на\s+(?:хранение|парковку|стоянку)|фотоотч[её]т|^(?:ТС|ГОТС|машина|автомобиль)\s+принят[аоы]?\b|(?:ТС|ГОТС|машин[ау])\s+(?!не\s)(?:привезли|доставили|сдали|приняли)\b/iu', $text)
            || $files->contains(fn ($f) => preg_match('/\bакт/iu', (string) $f))
            || ($photos >= 4 && mb_strlen($text) < 60)) {
            return self::Accepted;
        }
        // Наш ответ с датой приёма — «Согласовали прием ТС 14.04.2026 на 13:00», «перенесен на 12.03.2026»: цепочке нужна эта дата.
        if (preg_match('/(?:при[её]м|передач|забор|привоз)[^\n]{0,40}(?:назначен|согласован|перенес)|(?:согласовали|назначили|перенесли)[^\n]{0,40}(?:при[её]м|передач)/iu', $text) && preg_match('/\d{1,2}\.\d{2}\.\d{2,4}/', $text)) {
            return self::Intake;
        }

        return self::Other;
    }

    public static function ofMessage(Message $message): self
    {
        if (self::isBounce($message->subject, $message->from_email)) {
            return self::Bounce;
        }
        if (preg_match(self::PARK_SENDERS, (string) $message->from_email)) {
            return self::Auto;
        }
        $body = $message->text_body ?: strip_tags((string) $message->html_body);

        // Свой человек переслал письмо вендора без своих слов — смысл пересланного, а не «наше прочее».
        $forwarded = $message->direction !== Direction::Out && preg_match('/^\s*(?:fwd?|пересл\w*)\s*:/iu', (string) $message->subject);

        return $message->isOurs() && ! $forwarded
            ? self::ofOutgoing($message->subject, $body, $message->attachments->pluck('filename')->all())
            : self::of($message->subject, $body);
    }

    /** Текст письма без цитат и подписи, первые строки — для шага в деле и подсказки «Нужно позвонить». */
    public static function excerpt(?string $body, int $limit = 300): string
    {
        $text = self::body($body);
        // «Добрый вечер», «Доброе утро» — тоже приветствие (11.12.2026: превью нашего письма начиналось с «Добрый вечер.»).
        $text = (string) preg_replace('/^(?:добр(?:ый|ое|ого)\s+(?:день|вечер|утро|дня|вечера|утра)|здравствуйте|коллеги|партнеры|партнёры)[!,.\s]*/iu', '', $text);
        $text = trim((string) preg_replace('/\s*\n\s*/u', "\n", $text));

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit)).'…' : $text;
    }

    /**
     * Ответ вендора менеджеру (05.10.2026): свой текст письма целиком — с приветствием, до подписи, без цитаты; у
     * пересылки сотрудника — текст пересланного. Разметку mail.ru (`*Петров*`) и пустые строки снимаем.
     */
    public static function reply(?string $body, bool $marks = false): string
    {
        // $marks — оставить звёздочки как есть: в них бывает пароль к архиву («пароль: Z*9aK»).
        $text = $marks ? self::body($body) : (string) preg_replace('/(?<!\S)\*+|\*+(?!\S)/u', '', self::body($body));
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn ($l) => $l !== '');

        return implode("\n", $lines);
    }

    /** Заголовок шага «Нужно ответить» и уведомления. */
    public function title(): string
    {
        return match ($this) {
            self::Inspect => 'Покупатель хочет осмотреть ТС',
            self::Docs => 'Вендор ждёт документы или фото',
            self::CancelRelease => 'ТС не вывезено, будет новый водитель',
            self::Hold => 'Вендор просит не выдавать ТС',
            self::Auto => 'Автоответ',
            self::Bounce => 'Письмо не доставлено',
            self::Question => 'Вендор спрашивает',
            self::Sold => 'Данное ТС реализовано',
            self::Accepted => 'Вендор пишет, что ТС принята',
            self::Released => 'ТС выдана',
            self::Billing => 'Бухгалтерия',
            self::Intake => 'Заявка на приём',
            self::Other => 'Письмо',
        };
    }

    /** Слово для тега в строке почты и в блоке писем дела; «прочее» тега не даёт. */
    public function short(): ?string
    {
        return match ($this) {
            self::Intake => 'Заявка',
            self::Sold => 'На выдачу',
            self::Inspect => 'Осмотр',
            self::Docs => 'Документы',
            self::Accepted => 'Принята',
            self::Released => 'Выдана',
            self::Billing => 'Бухгалтерия',
            self::CancelRelease => 'Не вывезено',
            self::Hold => 'Не выдавать',
            self::Question => 'Вопрос',
            self::Auto => 'Автоответ',
            self::Bounce => 'Не доставлено',
            self::Other => null,
        };
    }

    /**
     * Тег в ленте писем цепочки: только то, что меняет дело. «Вопрос» без нашего ответа и так горит «Ждёт ответа»,
     * а отвеченному тег не нужен; автоответ и бухгалтерия — шум.
     */
    public function marked(): ?string
    {
        return in_array($this, [self::Question, self::Auto, self::Billing, self::Other], true) ? null : $this->short();
    }

    /** Тон тега: заявка лаймовая, ждущее ответа и продажа оранжевые, служебное приглушённое. */
    public function tone(): string
    {
        return match (true) {
            $this === self::Intake => 'tag-accent',
            $this === self::Bounce => 'tag-danger',
            // Оранжевое — только то, что ждёт нашего ответа; «Продано» ответа не ждёт, это факт.
            $this->needsReply() => 'tag-urgent',
            in_array($this, [self::Billing, self::Auto], true) => 'tag-dim',
            default => '',
        };
    }

    /** Ждёт нашего ответа в деле ТС. */
    public function needsReply(): bool
    {
        return in_array($this, [self::Inspect, self::Docs, self::CancelRelease, self::Hold, self::Question, self::Bounce], true);
    }

    /** Тело без цитат, пересланных заголовков и подписи. */
    /**
     * Без нашей же цитаты (`Composer::quote`: «Исходное письмо, 14.11.2026 10:14, Марина <…>:» и письмо под ней; 17.11.2026 — она
     * стояла в строке нашего письма в ленте): свои слова — над шапкой; своих нет (пересылка без приписки) — письмо под ней.
     */
    public static function withoutOurQuote(string $text): string
    {
        $parts = preg_split('/^\s*(?:Исходное|Пересылаемое) письмо,\s*\d{2}\.\d{2}\.\d{4}[^\n]*$/imu', $text, 2) ?: [$text];
        if (count($parts) < 2) {
            return $text;
        }

        return trim(trim($parts[0]) !== '' ? $parts[0] : $parts[1]);
    }

    /**
     * Без цитаты под шапкой почты mail.ru и Яндекса («Четверг, 12 ноября 2026, 12:29 +03:00 от Кузнецова Татьяна <…>:»,
     * «12.11.2026, 12:29, Татьяна пишет:»; 17.11.2026 — стояла в строке письма в ленте). Своих слов над ней нет — как было.
     */
    public static function withoutQuoteHeader(string $text): string
    {
        $parts = preg_split('/^\s*(?:(?:понедельник|вторник|среда|четверг|пятница|суббота|воскресенье),\s*\d{1,2}\s+\pL+\s+\d{4}|\d{1,2}\.\d{1,2}\.\d{4},?\s+\d{1,2}:\d{2}).*$/imu', $text, 2) ?: [$text];

        return count($parts) === 2 && trim($parts[0]) !== '' ? rtrim($parts[0]) : $text;
    }

    /**
     * Обрезать по заголовку цитаты «… пишет:» / «… написал(а):» / «… wrote:». Заголовок почтовой программы всегда с датой или адресом
     * («11.12.2026 19:32, Иван пишет:», «…, Имя <x@y.ru> написал(а):») или над строками «>»; строка с одним именем — цитата посреди
     * своих слов (11.12.2026, Z691/046/18263/25: «Ширманов Евгений Олегович (…) написал: "Ждем ответ…" Как можем осмотреть?» — превью
     * обрезалось до «Добрый вечер.»).
     */
    private static function beforeWroteHeader(string $text, string $raw = ''): string
    {
        // Заголовки, под которыми в исходном письме строки «>» (разбор цитаты их уже снял): «Марина написал(а):» + «> …».
        $quoted = [];
        $rawLines = preg_split('/\R/u', $raw) ?: [];
        foreach ($rawLines as $i => $l) {
            if (preg_match('/(?:пишет|написал|написала|написал\(а\)|wrote)\s*:\s*$/iu', $l)) {
                foreach (array_slice($rawLines, $i + 1) as $n) {
                    if (trim($n) !== '') {
                        if (str_starts_with(ltrim($n), '>')) {
                            $quoted[trim($l)] = true;
                        }
                        break;
                    }
                }
            }
        }
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $i => $line) {
            if (! preg_match('/^\s*.{0,160}\b(?:пишет|написал|написала|написал\(а\)|wrote)\s*:\s*$/iu', $line)) {
                continue;
            }
            $next = '';
            foreach (array_slice($lines, $i + 1) as $l) {
                if (trim($l) !== '') {
                    $next = ltrim($l);
                    break;
                }
            }
            if (preg_match('/[\d@]/u', $line) || str_starts_with($next, '>') || isset($quoted[trim($line)])) {
                return implode("\n", array_slice($lines, 0, $i));
            }
        }

        return $text;
    }

    /** Свои слова письма: без цитаты, подписи, пересланного и приписки Альфы. */
    public static function body(?string $body): string
    {
        $text = QuotationStripper::strip($body);
        // Пересылка с телефона: своих слов нет, смысл — в пересланном письме.
        $parts = preg_split('/^\s*-+\s*(?:Пересылаемое сообщение|Forwarded message)\s*-+\s*$/imu', $text, 2);
        if (count($parts) === 2 && mb_strlen(trim((string) preg_replace('/Отправлено из.*$/imu', '', $parts[0]))) < 40) {
            $text = (string) preg_replace('/^\s*(?:От|Кому|Копия|Дата|Тема|From|To|Cc|Date|Subject)\s*:.*$/imu', '', $parts[1]);
        }
        $text = self::withoutQuoteHeader(self::withoutOurQuote($text));
        // Цитата ниже своих слов, и «…, Марина пишет:» почтовых программ тоже.
        $text = (string) preg_split('/^\s*(?:С\s+уважением|C уважением|Best regards|--\s*$|From:|От кого:|От:|Отправлено из|-------- Пересылаемое)/imu', $text)[0];
        $text = self::beforeWroteHeader($text, (string) $body);
        // Приписка Альфы под каждым письмом — не свои слова.
        $text = (string) preg_replace('/^\s*\*\s*прошу\s+(?:не\s+изменять|отвечать)[^\n]*$/imu', '', $text);

        return trim($text);
    }
}
