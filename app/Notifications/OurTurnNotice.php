<?php

namespace App\Notifications;

use App\Offers\Deal;
use App\Telegram\Text;
use App\Workflow\Outcome;
use App\Workflow\Stage;

/**
 * Менеджер сделал своё — ход наш, и делать надо сейчас (05.11.2026, владелец: «менеджер заполнил реквизиты и надо срочно
 * писать письмо в страховую — вот тут уведомление уместно»; вместо спама о каждом новом подтверждении). Сотрудникам громко и
 * в Telegram: что сделал менеджер и что теперь за нами. Согласие «Беру в работу» у Альфы — своё `ConsentGivenNotice`.
 */
final class OurTurnNotice extends Notice
{
    public function __construct(private Deal $deal, private Stage $to, private ?Outcome $exit = null) {}

    /** Лицо капсулы и строки ленты — менеджер сделки (18.11.2026). */
    public function actor(): ?\App\Users\User
    {
        return $this->deal->buyer;
    }

    public function label(): string
    {
        return 'Ход за нами';
    }

    /** Без «Имя: …, машина» (11.12.2026, владелец): ответ менеджера заголовком, машина — капсулой и строкой, имя — в тексте. */
    public function title(): string
    {
        return $this->exit ? 'Ответ «'.$this->exit->label.'»' : 'Менеджер сделал свой шаг';
    }

    public function text(): ?string
    {
        return implode(', ', array_filter([$this->deal->buyer?->name, $this->next()]));
    }

    private function next(): string
    {
        return ($this->to->isLetterStep() ? 'написать поставщику на шаге «' : 'наш ход на шаге «').$this->to->name.'»';
    }

    public function href(): string
    {
        return '/work/deals/'.$this->deal->id;
    }

    public function offerNumber(): ?int
    {
        return $this->deal->offer->number;
    }

    public function category(): string
    {
        return 'managers';
    }

    public function subject(): string
    {
        return '/work/deals/'.$this->deal->id;
    }

    // С 13.12.2026 — тихо, строкой ленты (владелец: «о деле говорит задача, лента — для событий»): наш шаг — задача сотрудника
    // (`App\Tasks\Sync`), пуш у неё свой — срочное сразу, срок вышел.
    public function critical(): bool
    {
        return false;
    }

    public function quiet(): bool
    {
        return true;
    }

    public function important(): bool
    {
        return false;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => Text::lines($this->deal->offer, $this->deal->buyer?->name, \Illuminate\Support\Str::ucfirst($this->next())), 'button' => 'Открыть сделку'];
    }
}
