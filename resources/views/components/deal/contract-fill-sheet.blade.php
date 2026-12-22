{{-- «Заполнить договор» (19.11.2026, вариант Б владельца): 1) скачать Word с номером договора (`dkp.docx?edit=1`), 2) приложить
     заполненный (`EditContract`). Один кусок готового (`x-deal.contract-doc`) и неготового договора (`x-deal.contract-gaps-sheet`;
     23.11.2026, владелец: «мало ли что бывает» — шаблон с прочерками заполняют руками). --}}
@props(['id', 'base', 'name'])
@php use App\Offers\ContractEdit; @endphp
<div class="contents" data-controller="dkp-options">
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" title="Заполнить договор">
        <form method="post" action="{{ $base }}/contract/edited" enctype="multipart/form-data" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="_sheet" value="{{ $id }}">
            <div class="edit-step">
                <span class="edit-step-n">1</span>
                <div class="min-w-0 flex-1">
                    <div>Скачать Word и заполнить</div>
                    {{-- Строкой документа сделки (`x-deal.doc-row`, как «Счёт за ТС» рядом; 20.11.2026, владелец: чип «⤓ ДКП … .docx» — «уродство»). --}}
                    <div class="list mt-2">
                        <x-deal.doc-row :href="$base.'/dkp.docx?edit=1'" :title="$name" :name="$name.'.docx'" mime="application/vnd.openxmlformats-officedocument.wordprocessingml.document">
                            <x-slot:dl><button type="button" class="btn btn-ghost btn-s px-1.5 text-ink-muted" data-action="dkp-options#open" data-dkp-options-format-param="docx" aria-label="Скачать" title="Скачать" aria-haspopup="dialog"><x-ui.icon name="download" class="size-5"/></button></x-slot:dl>
                        </x-deal.doc-row>
                    </div>
                </div>
            </div>
            <div class="edit-step">
                <span class="edit-step-n">2</span>
                <div class="min-w-0 flex-1">
                    <div>Приложить заполненный</div>
                    {{-- Своим id: на странице полей файла много (05.12.2026: была копия `x-ui.file-field` руками). --}}
                    <x-ui.file-field name="file" :id="$id.'-file'" span="mt-2" :accept="ContractEdit::ACCEPT" placeholder="Выбрать файл .docx или .pdf" required/>
                </div>
            </div>
            {{-- «Сохранить и отправить» — сразу менеджеру, «Сохранить» — только приложить (23.11.2026, владелец). --}}
            <div class="flex flex-col gap-2">
                <x-ui.button type="submit" name="send" value="1" class="w-full">Сохранить и отправить</x-ui.button>
                <x-ui.button type="submit" variant="secondary" class="w-full">Сохранить</x-ui.button>
            </div>
        </form>
    </x-ui.sheet>
</div>
{{-- Окно выбора — вне формы шторки. --}}
<x-deal.dkp-options :id="$id.'-docx'" :base="$base" :name="$name" format="docx" edit/>
</div>
