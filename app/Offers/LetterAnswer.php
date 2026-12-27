<?php

namespace App\Offers;

use App\Billing\Documents\PassportPdf;
use App\Logistics\PickupLetters;
use App\Logistics\Transport;
use App\Logistics\TransportKind;
use App\Logistics\TransportState;
use App\Mail\Actions\StoreOutboxFile;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\SendState;
use App\Mail\Template;
use App\Offers\Documents\PaymentProofPdf;
use App\Offers\Documents\SignedContractPdf;
use App\Workflow\Requirement;
use Closure;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Готовый ответ поставщику (27.12.2026, владелец: «готовый ответ, одна кнопка», само ничего не уходит): что система знает — фактом
 * («Автомобиль вывезли 18.12.»), что у нас лежит — вложением (паспорт, документ об оплате, подписанный договор, акт). Чего нет — словами
 * (`missing`) и, где можно, просьбой менеджеру (`ask`); обещаний не пишем. Стоит под письмом (`x-route.letter-answer`), уходит кнопкой
 * (`Actions\AnswerLetter`), пачкой — «Ответить по факту» в задачах (`FactReplies`).
 */
final class LetterAnswer
{
    /**
     * @param  array<string, array{label: string, make: Closure(): list<array{0: string, 1: string}>}>  $files  ключ → подпись и как собрать
     * @param  'buyer'|'signed'|null  $ask  чего просить у менеджера: реквизиты с паспортом или подписанный договор
     */
    private function __construct(public readonly ?string $text = null, public readonly array $files = [], public readonly ?string $missing = null, public readonly ?string $ask = null) {}

    /** Ответ на письмо по его теме; темы без готового ответа (цена, осмотр, вопрос) — null. */
    public static function for(Offer $offer, Message $message, ?LetterTopic $topic = null): ?self
    {
        if ($message->direction !== Direction::In) {
            return null;
        }
        $topic ??= LetterTopic::of($message, $offer);
        $deal = $offer->deal?->isActive() ? $offer->deal->setRelation('offer', $offer) : null;
        // «Добрый день» — не «на какой день».
        $words = trim((string) preg_replace('/добрый\s+(?:день|вечер)|доброе\s+утро/u', '', mb_strtolower(InsurerReplies::own($message))));

        return match ($topic) {
            LetterTopic::Pickup => self::pickup($offer, $deal, $words),
            // «Просьба связаться с клиентом: когда заберёте?» — и после письма машину забрали. Пишут о забранной — просят другого.
            LetterTopic::Client => ! str_contains($words, 'штраф') && ($fact = self::pickedFact($offer, $deal, $message->date_at)) ? new self($fact) : null,
            LetterTopic::Status => self::status($offer, $deal, $words),
            LetterTopic::Passport => $deal ? self::passport($deal, $words) : null,
            LetterTopic::PayProof => $deal ? self::payProof($deal) : null,
            LetterTopic::Docs => $deal ? self::docs($offer, $deal, $words) : null,
            LetterTopic::Originals => new self(self::plain(Template::originalsAddress()->body)),
            LetterTopic::Photos => self::photos($offer),
            default => null,
        };
    }

    /** Факт без оговорок и вложений — можно пачкой («Ответить по факту» в задачах). */
    public function plainFact(): bool
    {
        return $this->text !== null && $this->files === [] && $this->missing === null;
    }

    /**
     * Отмеченные файлы ответа в outbox. Не собрался хоть один (убрали, скан не читается) — null: письмо «во вложении» без него не уходит.
     *
     * @param  list<string>  $keys
     * @return list<string>|null
     */
    public function attach(StoreOutboxFile $outbox, array $keys): ?array
    {
        $out = [];
        foreach (array_unique($keys) as $key) {
            $made = isset($this->files[$key]) ? ($this->files[$key]['make'])() : [];
            if ($made === []) {
                return null;
            }
            foreach ($made as [$name, $bytes]) {
                $out[] = $outbox->put($name, $bytes);
            }
        }

        return $out;
    }

    /** Наш ответ на это письмо уже в очереди или только что ушёл — второй раз не отправляем. */
    public static function sending(Message $message): bool
    {
        return $message->message_id && Message::where('direction', Direction::Out)->where('in_reply_to', $message->message_id)->whereNotNull('created_by')
            ->where(fn ($q) => $q->whereIn('send_state', [SendState::Queued->value, SendState::Sending->value])
                ->orWhere(fn ($w) => $w->where('send_state', SendState::Sent->value)->where('created_at', '>=', now()->subMinutes(5))))->exists();
    }

    /** Машину забрали — когда: вывоз или «Автомобиль забрал» менеджера; `$after` — только если позже этого момента. */
    private static function pickedFact(Offer $offer, ?Deal $deal, ?\DateTimeInterface $after = null): ?string
    {
        $at = self::pickedAt($offer, $deal);

        return $at && (! $after || $at->gt($after)) ? 'Добрый день! Автомобиль вывезли '.self::day($at).'.' : null;
    }

    /** Когда машину забрали; не забрали — null. */
    public static function pickedAt(Offer $offer, ?Deal $deal): ?\Carbon\CarbonInterface
    {
        $at = self::transport($offer)?->picked_at;
        if (! $at && $deal) {
            $done = Requirement::where('deal_id', $deal->id)->whereNotNull('done_at')->whereRaw("lower(answer->>'exit') = 'автомобиль забрал'")->latest('done_at')->value('done_at');
            $at = $done ? Carbon::parse($done) : null;
        }

        return $at;
    }

    private static function pickup(Offer $offer, ?Deal $deal, string $words): self
    {
        if ($fact = self::pickedFact($offer, $deal)) {
            // «Вывезли? Пришлите доки» — ответ и на вторую просьбу.
            if ($deal && preg_match('/пришл\p{L}+[^.!?]{0,40}(?:доки|документ|(?<!\p{L})апп|(?<!\p{L})акт)/u', $words) === 1) {
                $docs = self::docs($offer, $deal, $words);

                return new self($fact.($docs->files ? ' Подписанные документы во вложении.' : ''), $docs->files, $docs->files ? null : 'Просят и документы. '.$docs->missing);
            }

            return new self($fact);
        }
        $t = self::transport($offer);

        return match (true) {
            (bool) $t?->pickup_at?->isFuture() => new self('Добрый день! Вывоз назначен на '.self::day($t->pickup_at).'.'),
            (bool) $t?->pickup_at => new self(missing: 'Вывоз был назначен на '.self::day($t->pickup_at).', отметки «Забрал» нет'),
            default => new self(missing: 'День вывоза не назначен'),
        };
    }

    private static function status(Offer $offer, ?Deal $deal, string $words): ?self
    {
        // «Актуально?», «просьба подтверждать актуальность»: менеджер взял в работу — подтверждаем.
        if (preg_match('/актуальн/u', $words) === 1 && ! preg_match('/стату|дат[аыу]|день/u', $words)) {
            return $deal?->agreed_at ? new self('Добрый день! Подтверждаем актуальность.') : new self(missing: 'Менеджер ещё не взял в работу');
        }
        if (! preg_match('/статус|сделк|вывоз|инф/u', $words)) {
            return null;
        }
        if ($fact = self::pickedFact($offer, $deal)) {
            return new self($fact);
        }
        if ($deal?->signing_at?->isFuture()) {
            return new self('Добрый день! Подписание назначено на '.$deal->signing_at->copy()->setTimezone('Europe/Moscow')->format('d.m в H:i').'.');
        }

        return ($t = self::transport($offer))?->pickup_at?->isFuture()
            ? new self('Добрый день! Вывоз назначен на '.self::day($t->pickup_at).'.')
            : new self(missing: 'Дни подписания и вывоза не назначены');
    }

    /** Паспорт того, на кого поставщик пишет договор и счёт (`Deal::supplierInvoicee`); платим мы — паспорта нет, шлют реквизиты. */
    private static function passport(Deal $deal, string $words): ?self
    {
        if (! str_contains($words, 'паспорт')) {
            return str_contains($words, 'доверенн') ? new self(missing: 'Доверенности в CRM нет, приложить к письму') : null;
        }
        $party = $deal->supplierInvoicee();
        if ($party?->seller) {
            return new self(missing: 'Покупатель по договору '.$party->name.', паспорта у организации нет');
        }
        if ($party && $party->needsPassportScan() && $party->hasMedia('passport')) {
            if ($deal->contract?->needsBuyerCheck()) {
                return new self(missing: 'Сначала проверить реквизиты покупателя');
            }

            return new self('Добрый день! Паспорт во вложении.', ['passport' => self::file(PassportPdf::fileName($party), fn () => PassportPdf::render($party))]);
        }

        return new self(missing: $party ? 'Скана паспорта нет' : 'Покупатель не указан', ask: $deal->buyer_id ? 'buyer' : null);
    }

    private static function payProof(Deal $deal): self
    {
        return PaymentProofPdf::files($deal)->isNotEmpty()
            ? new self('Добрый день! Документ об оплате во вложении.', ['proof' => self::file(PaymentProofPdf::fileName($deal), fn () => PaymentProofPdf::render($deal))])
            : new self(missing: 'Документа об оплате нет');
    }

    /** Комиссия (Совкомбанк: «АПП + ДК») — акт и договор с вывоза; остальным и «ДКП» — подписанный договор. */
    private static function docs(Offer $offer, Deal $deal, string $words): self
    {
        $files = [];
        $act = PickupLetters::files($offer, new Template(['attach' => Template::PICKUP_ACT]));
        foreach ($act as $m) {
            $files['act:'.$m->id] = self::media($m);
        }
        $commission = $offer->vendor?->deal_format === \App\Vendors\DealFormat::Commission;
        if ((! $commission || preg_match('/дкп|купли/u', $words)) && SignedContractPdf::files($deal)->isNotEmpty()) {
            $files['signed'] = self::file(SignedContractPdf::fileName($deal), fn () => SignedContractPdf::render($deal));
        }

        return $files ? new self('Добрый день! Подписанные документы во вложении.', $files)
            : ($commission ? new self(missing: 'Подписанного акта с вывоза нет')
                : new self(missing: 'Подписанного договора нет', ask: $deal->buyer_id ? 'signed' : null));
    }

    private static function photos(Offer $offer): self
    {
        $photos = self::transport($offer)?->photos()->filter(fn (Media $m) => is_file($m->getPath()))->take(12)->values() ?? collect();

        return $photos->isEmpty() ? new self(missing: 'Фото с вывоза нет')
            : new self('Добрый день! Фото во вложении.', ['photos' => ['label' => $photos->count().' фото с вывоза',
                'make' => fn () => $photos->map(fn (Media $m, int $i) => ['pogruzka-'.($i + 1).'.'.pathinfo($m->file_name, PATHINFO_EXTENSION), (string) file_get_contents($m->getPath())])->all()]]);
    }

    private static function transport(Offer $offer): ?Transport
    {
        return Transport::where('car_id', $offer->car_id)->where('origin', 'sale')->where('kind', TransportKind::Pickup)
            ->where('state', '!=', TransportState::Cancelled)->latest('id')->first();
    }

    private static function day(\DateTimeInterface $at): string
    {
        return Carbon::instance($at)->setTimezone('Europe/Moscow')->format('d.m');
    }

    /** @return array{label: string, make: Closure} */
    private static function file(string $name, Closure $render): array
    {
        return ['label' => $name, 'make' => fn () => ($bytes = $render()) ? [[$name, $bytes]] : []];
    }

    /** @return array{label: string, make: Closure} */
    private static function media(Media $m): array
    {
        $name = $m->getCustomProperty('title') ?: ($m->file_name ?: $m->name);

        return ['label' => $name, 'make' => fn () => [[$name, (string) file_get_contents($m->getPath())]]];
    }

    /** Шаблон из настроек бывает с разметкой — в поле ответа текст. */
    private static function plain(string $body): string
    {
        return trim(html_entity_decode(strip_tags((string) preg_replace('~<br\s*/?>|</div>|</p>~i', "\n", $body)), ENT_QUOTES | ENT_HTML5));
    }
}
