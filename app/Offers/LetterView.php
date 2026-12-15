<?php

namespace App\Offers;

use App\Mail\Message;
use App\Offers\Actions\Disclose;
use App\Support\Ago;
use App\Workflow\Outcome;
use Illuminate\Support\Collection;

/**
 * Окно «Что видит менеджер» из письма — что в нём стоит сразу (11.12.2026, вынесено из `x-deal.manager-view`): пункты письма
 * (вложения, его документы машины, контакт), строки подписания, сообщение менеджеру, галка шага и что отмечено. Одна дверь для окна
 * CRM и «Показать менеджеру» в Telegram (`Telegram\LetterShow`): что ушло бы из окна без правок — то же уходит и из бота.
 */
final class LetterView
{
    /**
     * @param  Collection<int, Message>  $letters  письма окна, новые первыми
     * @param  Collection<int, array<string, mixed>>|null  $items  `ManagerView::items` сделки, если уже посчитаны
     * @return array{items: Collection<int, array<string, mixed>>, lines: Collection<string, array<string, mixed>>, draft: string, step: ?Outcome, stepOn: bool, show: list<string>}
     */
    public static function of(Deal $deal, Collection $letters, ?Message $letter = null, ?Collection $items = null): array
    {
        $offer = $deal->offer;
        $items ??= collect(ManagerView::items($deal));
        $letterIds = $letters->pluck('id')->all();
        // Из письма: его документы (картинки — не отмечены: обычно фото машины), контакт, если в письме он есть, строки подписания.
        $proposals = Disclosures::proposals($deal, $letters, $letter?->id);
        // Вложения самого письма — все, в любом формате (25.11.2026, владелец: «почему показать можно только одобренный формат?»): уже
        // лежит документом машины — тем пунктом (видит / не видит), нет — пунктом вложения (`att:{id}`, при показе ляжет как есть).
        $byKey = $items->keyBy('key');
        $letterItems = $letters->flatMap(fn ($m) => LetterFiles::of($m)->map(function ($a) use ($offer, $byKey, $m) {
            $media = LetterFiles::existing($offer, $a);
            if ($media && isset($byKey['file:'.$media->id])) {
                return $byKey['file:'.$media->id];
            }

            return ['key' => 'att:'.$a->id, 'group' => 'docs', 'icon' => null, 'file' => $a->filename, 'media' => null, 'letter' => $m->id, 'edit' => false,
                'label' => pathinfo((string) $a->filename, PATHINFO_FILENAME) ?: $a->filename,
                'sub' => \App\Support\FileSize::short((int) $a->size).', из письма '.Ago::day($m->date_at ?? $m->created_at), 'visible' => false, 'can' => true];
        }))->unique('key')->values();
        // Документы машины из этих писем, что не вложения (распакованные из архива), — тоже.
        $letterItems = $letterItems->merge($items->filter(fn ($i) => $i['media'] && in_array($i['letter'], $letterIds, true) && ! $letterItems->contains('key', $i['key'])))->values();
        $hasContact = collect($proposals)->contains(fn ($p) => in_array($p['kind'], ['phone', 'name'], true) && str_starts_with((string) $p['group'], 'letter:'));
        $contactItem = $items->firstWhere('key', ManagerView::CONTACT);
        // Контакт для получения нужен менеджеру (забирает сам и не видел, `ContactDue`) — и в окне из письма, даже если в письме его нет.
        if (($hasContact || ContactDue::due($deal)) && $contactItem['can']) {
            // Подпись по письму: ответ про осмотр — «Контакт для осмотра» (`ContactPurpose`).
            $contactItem['sub'] = (string) preg_replace('/^Контакт для \S+/u', ContactPurpose::label($deal, $letter), (string) $contactItem['sub']);
            $letterItems->prepend($contactItem);
        }
        // Сообщение менеджеру — наш текст по шаблону (счёт, «договор готов», `Disclosures::templated`); в «договор готов» адрес и что
        // взять уже в тексте — строками подписания не повторяем.
        $draftLetter = Disclosures::draftLetter($letters, $letter?->id);
        $templated = $draftLetter ? Disclosures::templated($draftLetter) : null;
        $lines = $templated === 'contract' ? collect() : collect($proposals)->filter(fn ($p, $k) => str_starts_with($k, 'signing:'));
        // Счёт одним PDF письма — строкой «Счёт поставщика», имя файла (номер со сканера, «92») — в подписи, на кнопке «Показать: счёт».
        $pdfs = $templated === 'invoice' ? $letterItems->filter(fn ($i) => $i['key'] !== ManagerView::CONTACT && ! $i['visible'] && str_ends_with(mb_strtolower((string) ($i['file'] ?? $i['media']?->file_name ?? '')), '.pdf')) : collect();
        if ($pdfs->count() === 1) {
            $bill = $pdfs->keys()->first();
            $letterItems = $letterItems->replace([$bill => ['label' => 'Счёт поставщика', 'short' => 'счёт', 'sub' => $letterItems[$bill]['label'].', '.$letterItems[$bill]['sub']] + $letterItems[$bill]]);
        }
        // В тексте файла номер сотрудника поставщика (`SupplierPhones::inFile`, 03.12.2026) — сам не отмечается, подписан красным.
        $letterItems = $letterItems->map(function ($i) {
            $file = $i['media'] ?? (str_starts_with($i['key'], 'att:') ? \App\Mail\Attachment::find((int) substr($i['key'], 4)) : null);

            return ! $i['visible'] && $file && SupplierPhones::inFile($file) ? ['warn' => 'в файле телефон сотрудника поставщика'] + $i : $i;
        });
        // Отмечено всё из письма: его файлы в документах — документы (фото ПТС, паспорта), кадры машины лежат в фото, а не здесь.
        $show = $letterItems->filter(fn ($i) => ! $i['visible'] && $i['can'] && empty($i['warn']))->pluck('key')->values()->all();
        $step = Disclose::stepExit($deal, $letters);

        return [
            'items' => $letterItems,
            'lines' => $lines,
            'draft' => Disclosures::draft($letters, $letter?->id ?? $letters->first()?->id, $deal),
            'step' => $step,
            'stepOn' => $step && Disclose::stepByDefault($step, $letters, $deal),
            'show' => $show,
        ];
    }
}
