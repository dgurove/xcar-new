{{-- Кнопка и окно неразобранных писем живьём: ответ списка (`live/unhandled`) и `/live/badges`. Окно — только когда сменилось, заперто ли
     оно; страницу, где письмо заводят (`here`), не трогаем. --}}
@php $state = \App\Mail\Unhandled::state(\App\Mail\Unhandled::items(auth()->user())); @endphp
<turbo-stream action="replace" targets="[data-letters-button='phone']"><template><x-mail.unhandled-button/></template></turbo-stream>
<turbo-stream action="replace" targets="[data-letters-button='wide']"><template><x-mail.unhandled-button wide/></template></turbo-stream>
<turbo-stream action="replace" targets="[data-unhandled]:not([data-unhandled='{{ $state }}'], [data-unhandled='here'])"><template><x-mail.unhandled/></template></turbo-stream>
