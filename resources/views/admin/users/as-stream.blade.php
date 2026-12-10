{{-- Ответ «Войти как»: шторка со ссылкой сразу, без подтверждения, редиректа и перерисовки страницы (13.10.2026: через
     back() и flash ссылка терялась — popstate шторки подтверждения, чужой запрос сессии, окошко у списка). Повторное
     нажатие заменяет прежнюю шторку. --}}
<turbo-stream action="remove" target="as-sheet"></turbo-stream>
<turbo-stream action="append" targets="body"><template>
    <div id="as-sheet" data-controller="sheet" class="contents" data-turbo-temporary>
        <x-ui.sheet id="as-dialog" :title="'Вход как '.$user->shortName()" open>
            <x-ui.share-link :url="$url" :title="'Вход как '.$user->shortName()" show-url>
                <x-slot:below><p class="text-sm text-ink-muted">Только в окне инкогнито, иначе этот вход закончится</p></x-slot:below>
            </x-ui.share-link>
        </x-ui.sheet>
    </div>
</template></turbo-stream>
