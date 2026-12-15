<?php

namespace App\Http\Site;

use App\Chats\Actions\DeleteMessage;
use App\Chats\Actions\EditMessage;
use App\Chats\Actions\FileToDeal;
use App\Chats\Actions\MarkChatRead;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\OpenDirect;
use App\Chats\Actions\OpenEnquiry;
use App\Chats\Actions\PostMessage;
use App\Chats\Actions\SniffPassport;
use App\Chats\Chat;
use App\Chats\Direct;
use App\Chats\File;
use App\Chats\GuestEnquiry;
use App\Chats\Message;
use App\Chats\Presence;
use App\Chats\StepAsk;
use App\Live\Publisher;
use App\Live\Topics;
use App\Media\Thumb;
use App\Media\WebpJpeg;
use App\Offers\Offer;
use App\Support\OfficePreview;
use App\Users\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Чат: одни и те же концы для витрины, CRM и гостя с обращением; читать — Chat::allows, писать — Chat::canPost. */
class ChatController
{
    /** Сколько последних сообщений отдаётся при открытии; старше — подгрузка «раньше». */
    public const PAGE = 50;

    public function __construct(private GuestEnquiry $guest) {}

    /** Первое сообщение покупателя: чат заводится здесь же, ответ — лента и её адрес в заголовках. */
    public function open(Request $request, Offer $offer, OpenChat $open, PostMessage $post)
    {
        abort_unless($offer->chatOpenFor($request->user()), 404);
        $this->validateMessage($request);
        $chat = $open($offer, $request->user());
        // «С кнопками» (CRM, 10.11.2026): сотрудник шлёт менеджеру своё сообщение с кнопками его открытого шага.
        $step = $request->integer('step') ?: null;
        $step = $step && $request->user()?->canEditDeals() && StepAsk::openFor($chat)?->id === $step ? $step : null;
        $this->guarded(fn () => $post($chat, $request->user(), $request->input('text'), $request->file('files', []), $request->integer('reply_to') ?: null, $step));
        $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->get();

        return response(view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $request->user()]))
            ->header('X-Chat-Id', (string) $chat->id)->header('X-Chat-Url', "/chats/{$chat->id}/messages");
    }

    /** Первое сообщение администрации из кабинета: обращение заводится здесь же, как чат по ТС в open(). */
    public function support(Request $request, OpenEnquiry $open, PostMessage $post)
    {
        $user = $request->user();
        abort_if($user->isAdmin(), 404);
        $this->validateMessage($request);
        $chat = $open($user, null, null);
        $this->guarded(fn () => $post($chat, $user, $request->input('text'), $request->file('files', []), $request->integer('reply_to') ?: null));
        $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->get();

        return response(view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $user]))
            ->header('X-Chat-Id', (string) $chat->id)->header('X-Chat-Url', "/chats/{$chat->id}/messages");
    }

    /** Первое сообщение лички (`Chats\Direct`): личка заводится здесь же, как чат по ТС в open(). */
    public function direct(Request $request, User $user, OpenDirect $open, PostMessage $post)
    {
        $me = $request->user();
        abort_unless(Direct::chatFor($me, $user) || Direct::canStart($me, $user), 404);
        $this->validateMessage($request);
        $chat = $open($me, $user);
        $this->guarded(fn () => $post($chat, $me, $request->input('text'), $request->file('files', []), $request->integer('reply_to') ?: null));
        $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->get();

        return response(view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $me]))
            ->header('X-Chat-Id', (string) $chat->id)->header('X-Chat-Url', "/chats/{$chat->id}/messages");
    }

    /** Догон «всё после N» или страница старых «до N» (before). */
    public function messages(Request $request, Chat $chat, MarkChatRead $read)
    {
        $token = $this->guest->token($request);
        abort_unless($chat->allows($request->user(), $token), 404);
        if ($before = (int) $request->query('before', 0)) {
            $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->where('seq', '<', $before)->reorder('seq', 'desc')->limit(self::PAGE)->get()->reverse()->values();

            return view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $request->user(), 'more' => $messages->isNotEmpty() && $messages->first()->seq > 1]);
        }
        $after = (int) $request->query('after', 0);
        $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->where('seq', '>', $after)->get();
        // Прочитано — только когда лента на экране; догон в закрытой шторке бейдж не гасит.
        if ($request->boolean('read', true)) {
            $read($chat, $request->user(), $token);
            Presence::touch($chat, $request->user());
        }

        return view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $request->user(), 'after' => $after]);
    }

    /** Один пузырь — после правки или удаления. */
    public function message(Request $request, Chat $chat, int $seq)
    {
        abort_unless($chat->allows($request->user(), $this->guest->token($request)), 404);
        $message = $chat->messages()->with(['author', 'files', 'deletedBy'])->where('seq', $seq)->firstOrFail();
        // Удалённое собеседнику — 404: лента уберёт пузырь сама (`chat_controller#refresh`).
        abort_if($message->hiddenFor($request->user(), $chat), 404);

        return view('chat.messages', ['chat' => $chat, 'messages' => collect([$message]), 'user' => $request->user(), 'single' => true]);
    }

    public function post(Request $request, Chat $chat, PostMessage $post)
    {
        abort_unless($chat->canPost($request->user(), $this->guest->token($request)), 404);
        $this->validateMessage($request);
        $after = (int) $request->input('after', 0);
        // «Это паспорт / реквизиты / договор / платёжка» в окне при отправке (`x-chat.doc-ask`): пустой текст — словом вида. В сделку
        // файлы кладёт второй запрос (`messageToDeal`, 12.12.2026, владелец: «шустро, как в Telegram»): договор с проходом шага шёл
        // до ответа по 3,5 с, а пузырь всё это время висел бледным. Ответ называет сообщение — `X-Chat-Deal`.
        $as = (string) $request->input('as');
        $deal = isset(FileToDeal::KINDS[$as]) && $request->file('files') ? FileToDeal::dealOf($chat) : null;
        $text = $request->input('text');
        $deal && blank($text) && $text = FileToDeal::MARKS[$as];
        $message = $this->guarded(fn () => $post($chat, $request->user(), $text, $request->file('files', []), $request->integer('reply_to') ?: null));
        $messages = $chat->messages()->with(['author', 'files', 'deletedBy'])->where('seq', '>', $after)->get();
        $response = response(view('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $request->user(), 'after' => $after]));

        return $deal && FileToDeal::allows($chat, $message, $request->user()) ? $response->header('X-Chat-Deal', (string) $message->seq) : $response;
    }

    /**
     * Файлы отправленного сообщения — в сделку чата видом из окна при отправке (`FileToDeal`; все файлы сообщения: паспорт из
     * нескольких фото — весь). Ответ — тост, куда открыть (покупатель черновиком) и плашка; отказ — 422 словами.
     */
    public function messageToDeal(Request $request, Chat $chat, int $seq)
    {
        abort_unless($chat->allows($request->user()), 404);
        $message = $chat->messages()->with('files')->where('seq', $seq)->firstOrFail();
        $as = (string) $request->input('as');
        $deal = FileToDeal::dealOf($chat);
        abort_unless($deal && $message->files->isNotEmpty() && FileToDeal::allows($chat, $message, $request->user()) && isset(FileToDeal::KINDS[$as]), 404);
        $done = $this->fileToDeal($deal, $message->files->sortBy('id')->values(), $as, $request->user());
        if (! empty($done['error'])) {
            return response()->json(['message' => $done['toast']], 422);
        }

        return response()->json($done + ['mark' => FileToDeal::MARKS[$as]]);
    }

    /**
     * Паспорт ли выбранные фото — пока менеджер отвечает на «Вы уверены?» (15.12.2026, `SniffPassport`). Только держатель чата
     * идущей сделки — тот, кому окно и показывается (`x-chat.box` `$askHref`).
     */
    public function sniff(Request $request, Chat $chat, SniffPassport $sniff)
    {
        $user = $request->user();
        abort_unless($user && $chat->allows($user) && $chat->user_id === $user->id && ! $chat->isCounterpart($user) && FileToDeal::dealOf($chat), 404);
        $request->validate(['files' => ['required', 'array', 'max:10'], 'files.*' => ['file', 'max:25600']]);

        return response()->json(['passport' => $sniff(array_values((array) $request->file('files')))]);
    }

    /** «Это…» в просмотре файла чата: файл — в сделку чата (`FileToDeal`); ответ — тост, плашка и, если покупатель черновиком, куда открыть. */
    public function toDeal(Request $request, Chat $chat, File $file)
    {
        abort_unless($chat->allows($request->user()), 404);
        $file->load('message');
        $as = (string) $request->input('as');
        $deal = FileToDeal::dealOf($chat);
        abort_unless($file->message->chat_id === $chat->id && $deal && FileToDeal::allows($chat, $file->message, $request->user()) && isset(FileToDeal::KINDS[$as]), 404);
        $done = $this->fileToDeal($deal, collect([$file]), $as, $request->user());
        if (! empty($done['error'])) {
            return response()->json(['message' => $done['toast']], 422);
        }

        return response()->json($done + ['mark' => FileToDeal::MARKS[$as]]);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, File>  $files
     * @return array{toast: string, open: ?string, error?: bool}
     */
    private function fileToDeal(\App\Offers\Deal $deal, $files, string $as, User $by): array
    {
        try {
            return app(FileToDeal::class)($deal, $files, $as, $by);
        } catch (ValidationException $e) {
            return ['toast' => $e->validator->errors()->first(), 'open' => null, 'error' => true];
        }
    }

    public function edit(Request $request, Chat $chat, int $seq, EditMessage $edit)
    {
        abort_unless($request->user() && $chat->canPost($request->user()), 404);
        $message = $this->own($chat, $seq);
        $this->guarded(fn () => $request->validate(['text' => ['nullable', 'string', 'max:4000']]));
        $this->guarded(fn () => $edit($message, $request->user(), $request->input('text')));

        return $this->message($request, $chat, $seq);
    }

    public function destroy(Request $request, Chat $chat, int $seq, DeleteMessage $delete)
    {
        abort_unless($request->user() && $chat->canPost($request->user()), 404);
        $message = $delete($this->own($chat, $seq), $request->user());

        // Собеседнику удалённого нет — пустой ответ, пузырь уходит из ленты; сотруднику — серый пузырь «Удалено: кто».
        return $message->hiddenFor($request->user(), $chat) ? response('') : $this->message($request, $chat, $seq);
    }

    /** «Печатает…» — только в хаб другой стороне, в базе следа нет. */
    public function typing(Request $request, Chat $chat, Publisher $publish)
    {
        $user = $request->user();
        abort_unless($chat->canPost($user, $this->guest->token($request)), 404);
        $topic = $chat->isCounterpart($user)
            ? ($chat->user_id ? Topics::user($chat->user_id) : Topics::chat($chat->id))
            : ($chat->manager_id ? Topics::user($chat->manager_id) : Topics::STAFF);
        $publish($topic, 'chat-typing', ['chat' => $chat->id, 'user' => $user?->id]);

        return response()->noContent();
    }

    private function own(Chat $chat, int $seq): Message
    {
        return $chat->messages()->with('files')->where('seq', $seq)->firstOrFail();
    }

    /** Лента ходит fetch-ом и ждёт HTML; ошибка проверки должна прийти JSON-ом 422, а не редиректом со страницей. */
    private function validateMessage(Request $request): void
    {
        $this->guarded(fn () => $request->validate(['text' => ['nullable', 'string', 'max:4000'], 'files' => ['nullable', 'array', 'max:10'], 'files.*' => ['file', 'max:20480'], 'reply_to' => ['nullable', 'integer']]));
    }

    private function guarded(callable $action): mixed
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            throw new HttpResponseException(response()->json(['message' => $e->validator->errors()->first()], 422));
        }
    }

    public function file(Request $request, Chat $chat, File $file)
    {
        abort_unless($chat->allows($request->user(), $this->guest->token($request)), 404);
        $file->load('message');
        abort_unless($file->message->chat_id === $chat->id, 404);
        // Шторка документов просит Word, Excel и текст HTML-фрагментом — как у файлов с закрытого диска.
        if ($request->boolean('preview')) {
            $disk = Storage::disk('private');
            abort_unless($disk->exists($file->path), 404);

            return OfficePreview::response($disk->path($file->path), $file->name);
        }
        // ?thumb — миниатюра 320 для ленты просмотра фото (с телефона приходят мегабайты), ?feed — 720 для пузыря в ленте чата
        // (12.12.2026: лента грузила полный кадр JPEG, в CRM в среднем 1,2 МБ на фото при пузыре в 280–350 px, полный — только в
        // просмотре); считаются раз в cache/mail.
        $size = $request->boolean('thumb') ? 320 : ($request->boolean('feed') ? 720 : 0);
        if ($size && $file->isImage() && $file->mime !== 'image/svg+xml') {
            $disk = Storage::disk('private');
            if ($disk->exists($file->path) && ($small = Thumb::of($disk->path($file->path), false, ($size === 320 ? 'chat-thumb-' : 'chat-feed-').$file->id, $size))) {
                return response()->file($small, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=86400']);
            }
        }
        // Кадр чата — webp на нашем диске: наружу JPEG (`WebpJpeg`).
        if (WebpJpeg::is($file->mime, $file->name) && Storage::disk('private')->exists($file->path)
            && ($jpeg = WebpJpeg::of(Storage::disk('private')->path($file->path), 'chat'.$file->id))) {
            return response()->file($jpeg, ['Content-Type' => 'image/jpeg', 'Content-Disposition' => "inline; filename*=UTF-8''".rawurlencode(WebpJpeg::name($file->name)),
                'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400']);
        }
        $contents = $file->contents();
        abort_if($contents === null, 404);
        $inline = $file->isImage() || $file->mime === 'application/pdf';

        return response($contents, 200, [
            'Content-Type' => $file->mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($file->name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
