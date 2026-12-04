<?php

namespace App\Offers;

use App\Mail\Extraction\DocumentFields;
use App\Mail\Extraction\DocumentText;
use App\Mail\Scan\Paper;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Шторка «Заполнить договор» (04.12.2026, владелец: Лиза и Алина медленно разбирают «Договор не готов» — «удобный ввод
 * недостающих данных прямо в ходе сделки… что распознала в документе, впишите корректно… сам документ открыть посмотреть»):
 * документы собственника рядом с полями и подсказки из уже прочитанного текста СТС — ПТС и прописка продавца. Подсказка встаёт
 * только в пустое поле формы и в базу не пишется, пока сотрудник не нажал «Сохранить» (`x-deal.contract-gaps-sheet`).
 */
final class ContractFill
{
    /** @var array<int, array{kind: ?string, text: ?string}> */
    private array $read = [];

    public function __construct(private Deal $deal) {}

    /**
     * Что из недостающего вписывается в шторке «Заполнить договор» тут же: продавец ДКП собственника, ПТС, цена по ДКП (у ПРАЙМ и
     * Р.О.С. сумма — из цены продажи, своей шторкой). Только сотруднику со сделками. Ей же строки «Владелец», «ПТС», «Сумма договора»
     * «Продажи» (`x-deal.contract-gaps`) открывают шторку, а не уводят на страницу.
     *
     * @return array{seller: bool, pts: bool, price: bool}
     */
    public static function here(Deal $deal, ?\App\Users\User $user, array $missing): array
    {
        $staff = (bool) $user?->canEditDeals() && $deal->isLive() && $deal->hasContract();
        $form = DealContract::for($deal)->form();

        return [
            'seller' => $staff && $deal->isDkp() && in_array('данные продавца', $missing, true) && $form !== 'ros',
            'pts' => $staff && in_array('(Э)ПТС', $missing, true),
            'price' => $staff && in_array('цена', $missing, true) && ! in_array($form, ['prime', 'ros'], true),
        ];
    }

    /** Шторка на странице одна на сделку: её зовут и строка договора, и строки «Продажи». */
    public static function once(Deal $deal): bool
    {
        $key = 'contract-fill:'.$deal->id;
        if (request()->attributes->get($key)) {
            return false;
        }
        request()->attributes->set($key, true);

        return true;
    }

    /**
     * Документы собственника машины по нужде: ПТС не хватает — СТС и ПТС первыми (поле ПТС в шторке первое), иначе паспорт. Ничего не узнали по виду —
     * все бумаги машины (имя «images.pdf» и текст не прочитан).
     *
     * @return Collection<int, Media>
     */
    public function docs(array $missing): Collection
    {
        $papers = $this->deal->offer->getMedia('papers');
        $known = $papers->filter(fn (Media $m) => $this->kind($m) !== null);
        if ($known->isEmpty()) {
            return $papers->values();
        }
        $order = in_array('(Э)ПТС', $missing, true)
            ? [OwnerDocs::STS => 0, OwnerDocs::PTS => 1, OwnerDocs::PASSPORT => 2]
            : [OwnerDocs::PASSPORT => 0, OwnerDocs::STS => 1, OwnerDocs::PTS => 2];

        return $known->sortBy(fn (Media $m) => [$order[$this->kind($m)], -$m->id])->values();
    }

    public function kind(Media $m): ?string
    {
        return ($this->read[$m->id] ??= ['kind' => OwnerDocs::kind($m), 'text' => null])['kind'];
    }

    /** ПТС из прочитанного СТС или ПТС машины — пока у машины его нет. */
    public function pts(): ?string
    {
        if ($this->deal->offer->car?->pts) {
            return null;
        }
        foreach ($this->texts([OwnerDocs::STS, OwnerDocs::PTS]) as $text) {
            if ($pts = DocumentFields::pts($text)) {
                return $pts;
            }
        }

        return null;
    }

    /**
     * Прописка продавца с оборота СТС — пока у него её нет. Собственник по СТС — другой человек (фамилия не та) — не подсказываем;
     * фамилию СТС не прочли — подсказываем: сотрудник видит документ рядом.
     *
     * @return array{name: ?string, address: string}|null
     */
    public function owner(?string $seller): ?array
    {
        foreach ($this->texts([OwnerDocs::STS]) as $text) {
            $o = DocumentFields::stsOwner($text);
            if (! $o || ! $o['address']) {
                continue;
            }
            $a = mb_strtolower(strtok((string) $o['name'], ' ') ?: '');
            $b = mb_strtolower(strtok((string) $seller, ' ') ?: '');
            // levenshtein — по байтам, кириллица по 2: «> 4» — больше двух букв OCR.
            if ($a !== '' && $b !== '' && levenshtein($a, $b) > 4) {
                continue;
            }

            return $o;
        }

        return null;
    }

    /** @return list<string> */
    private function texts(array $kinds): array
    {
        $out = [];
        foreach ($this->deal->offer->getMedia('papers')->sortByDesc('id') as $m) {
            if (in_array($this->kind($m), $kinds, true) && ($text = $this->read[$m->id]['text'] ??= DocumentText::cached(new Paper($m)))) {
                $out[] = $text;
            }
        }

        return $out;
    }
}
