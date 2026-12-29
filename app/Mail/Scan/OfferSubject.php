<?php

namespace App\Mail\Scan;

use App\Cars\Actions\FillCar;
use App\Cars\Rejections;
use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Account;
use App\Mail\Extraction\DocumentText;
use App\Mail\Extraction\ScanFields;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\Thread;
use App\Offers\Offer;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * «✨» у предложения CRM: файлы всех писем его веток в ящиках CRM, наших пересылок тоже (как окно писем предложения),
 * и документы предложения — загруженные руками тоже (заведённое модератором без писем); письма — только тем, кому
 * открыта почта CRM (`$mail`). Что выбрал человек — в карточку через `UpdateOffer` (правка в истории предложения).
 * Поля — машина, VIN, год, цвет и характеристики (`ScanFields::SPECS`, только в пустые): госномера и оценочной
 * стоимости у предложения нет.
 */
final class OfferSubject implements Subject
{
    public function __construct(public readonly Offer $offer, private readonly bool $mail = true) {}

    /** Для того, кто смотрит: письма — с галкой «Почта» или админу. */
    public static function for(Offer $offer, ?User $user): self
    {
        return new self($offer, (bool) $user?->canCrmMail());
    }

    public function key(): string
    {
        return 'o:'.$this->offer->id;
    }

    public function rejectKey(): string
    {
        return Rejections::car($this->offer->car_id);
    }

    public function url(): string
    {
        return "/offers/{$this->offer->number}/scan";
    }

    public function mail(): string
    {
        return '/work/mail';
    }

    public function topic(): string
    {
        return Topics::STAFF;
    }

    public function fields(): array
    {
        return [...ScanFields::CAR, ...array_keys(ScanFields::SPECS)];
    }

    public function title(): string
    {
        return $this->offer->titleWithYear();
    }

    public function hasCar(): bool
    {
        return (bool) $this->offer->brand_id;
    }

    public function vendor(): ?Vendor
    {
        return $this->offer->vendor;
    }

    public function ref(): ?string
    {
        return $this->offer->claim_ref;
    }

    public function creates(): bool
    {
        return false;
    }

    public function files(): Collection
    {
        return Files::of($this->mail ? $this->messages()->with(['attachments', 'account'])->get() : [], $this->papers());
    }

    /**
     * Те же файлы, но только с именем по `$pattern`; `$like` — тот же отбор для базы, чтобы не поднимать все письма машины.
     *
     * @return Collection<int, ScanFile>
     */
    public function named(string $like, string $pattern): Collection
    {
        $match = fn ($q) => $q->where('filename', 'ilike', $like);
        $messages = $this->mail ? $this->messages()->whereHas('attachments', $match)->with(['attachments' => $match, 'account'])->get() : [];

        return Files::of($messages, $this->papers())->filter(fn (ScanFile $f) => preg_match($pattern, $f->scanName()) === 1)->values();
    }

    /** Письма веток машины в ящиках CRM. @return Builder<Message> */
    private function messages(): Builder
    {
        return Message::whereIn('thread_id', Thread::where('offer_id', $this->offer->id)
            ->whereIn('account_id', Account::where('scope', Scope::Offers)->select('id'))->select('id'));
    }

    /** Документы предложения, которые «✨» прочтёт: PDF и картинки. Без запроса к почте — для кнопки. @return Collection<int, Paper> */
    public function papers(): Collection
    {
        return collect(Paper::wrap($this->offer->papers()))->filter(fn (Paper $p) => DocumentText::scannable($p))->values();
    }

    public function current(): array
    {
        return ScanFields::ofOffer($this->offer->loadMissing(['settlement']));
    }

    /**
     * Выбранное — в карточку по правилам формы (`Cars\Actions\FillCar`): характеристики — только в пустые. `$by` null — вписало
     * фоновое чтение черновика из письма (`AutoScan`): тогда и марка, VIN, год, цвет — только в пустые.
     */
    public function apply(array $chosen, ?User $by): void
    {
        app(FillCar::class)($this->offer, $chosen, $by, $by ? FillCar::CHOSEN : FillCar::EMPTY);
    }

    public function refresh(): void
    {
        app(Publisher::class)->refresh(Topics::STAFF, ['/offers/'.$this->offer->number]);
    }
}
