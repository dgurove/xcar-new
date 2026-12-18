{{-- Спор по сумме в карточке «Оценки из текста»: оставить вписанное (по умолчанию) или перезаписать текстом. --}}
<x-ui.segment class="valuation-choice shrink-0" size="s" :name="'keep['.$offer->id.']'" value="keep" action="valuation#count" :options="['keep' => 'Оставить', 'overwrite' => 'Перезаписать']"/>
