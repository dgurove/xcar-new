<?php

namespace App\Http\Site;

use App\Billing\Party;
use App\Cars\Car;
use App\Logistics\FileAccess;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Media\DocName;
use App\Media\ForManagers;
use App\Media\PhotoIngest;
use App\Media\Thumb;
use App\Media\WebpJpeg;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Park\Vehicle;
use App\Support\InternalRefs;
use App\Support\OfficePreview;
use App\Support\Surface;
use App\Users\Section;
use App\Users\User;
use App\Workflow\Requirement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Файлы с закрытого диска — одной дверью: документы предложения (ПТС,
 * договоры), документы машины на стоянке, файлы просьб по сделке. Кто видит —
 * решает владелец файла; остальным 404, чтобы не подсказывать, что он есть.
 */
final class FileController
{
    public function show(Request $request, Media $media, PhotoIngest $photos)
    {
        abort_unless($media->disk === 'private' && $this->allowed($request->user(), $media), 404);
        if ($request->boolean('preview')) {
            return OfficePreview::response($media->getPath(), $media->file_name);
        }
        // HEIC с айфона для шторки документов: Chrome его не рисует — JPEG, посчитанный раз (cache, storage:gc).
        if ($request->boolean('jpeg') && preg_match('/\.hei[cf]$/i', $media->file_name)) {
            $jpeg = Storage::disk('cache')->path("files/jpeg-{$media->id}.jpg");
            if (! is_file($jpeg)) {
                @mkdir(dirname($jpeg), 0775, true);
                try {
                    rename($photos->toJpeg($media->getPath()), $jpeg);
                } catch (\Throwable) {
                }
            }
            if (is_file($jpeg)) {
                return response()->file($jpeg, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
            }
        }
        // webp наружу — JPEG (15.11.2026, владелец: «всех бесит этот webp»): открыть, скачать, переслать — `.jpg`.
        if (! $request->boolean('thumb') && WebpJpeg::is($media->mime_type, $media->file_name) && ($jpeg = WebpJpeg::of($media->getPath(), 'm'.$media->id))) {
            return response()->file($jpeg, [
                'Content-Type' => 'image/jpeg',
                'Content-Disposition' => "inline; filename*=UTF-8''".rawurlencode(WebpJpeg::name(Surface::current() === Surface::Site ? InternalRefs::fileName(DocName::of($media), InternalRefs::refsOf($media->model)) : DocName::of($media))),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=86400',
            ]);
        }
        $image = (str_starts_with((string) $media->mime_type, 'image/') && $media->mime_type !== 'image/svg+xml') || preg_match('/\.hei[cf]$/i', $media->file_name) === 1;
        $pdf = $media->mime_type === 'application/pdf';
        // ?thumb — плитка документа в «✨ Распознать»: первая страница PDF или ужатая картинка, раз и в cache/mail.
        if ($request->boolean('thumb') && ($image || $pdf)) {
            $small = Thumb::of($media->getPath(), $pdf, "thumb-m{$media->id}");
            abort_unless($small, 404);

            return response()->file($small, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=86400']);
        }
        $inline = (str_starts_with((string) $media->mime_type, 'image/') && $media->mime_type !== 'image/svg+xml') || $pdf;

        return response()->file($media->getPath(), [
            'Content-Type' => $media->mime_type,
            // Счёт поставщика — своим именем «Счёт поставщика от …» (`SupplierInvoice::mark`), а не номером со сканера: его
            // пересылают тому, кто платит (10.11.2026).
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($media->getCustomProperty('supplier_invoice') && $media->name
                ? $media->name.'.'.pathinfo($media->file_name, PATHINFO_EXTENSION)
                : (Surface::current() === Surface::Site ? InternalRefs::fileName(DocName::of($media), InternalRefs::refsOf($media->model)) : DocName::of($media))),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    private function allowed(User $user, Media $media): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        // Файл машины (`Cars\Car`) — её продажи и её хранения.
        $car = $media->model_type === Car::class ? Car::find($media->model_id) : null;
        $offer = $car?->offer;
        // Логистика (19.10.2026): файл машины задачи вывоза — ведущим, логисту и исполнителю, что ему открыт глазом
        // (`Logistics\FileAccess`). До модератора: Катя и Лиза ведут вывоз и машин, что не правят в CRM.
        // Привезённая и отменённая задача логисту и исполнителю доступа не даёт (`FileAccess::live`): отметки глаза — у файла
        // машины, и исполнитель прошлого отрезка иначе видел бы открытое следующему.
        if ($car && Transport::where('car_id', $car->id)->where('state', '!=', TransportState::Cancelled)->get()->contains(fn (Transport $t) => FileAccess::belongs($t, $media) && FileAccess::visible($t, $user, $media))) {
            return true;
        }
        // Модератору — документы и фото только тех предложений, что ему можно открыть в CRM; скан паспорта — покупателя по
        // договору сделки (14.11.2026: модератор ведёт данные ДКП, `canEditDeals`).
        // Подписанный договор сделки (`AttachSignedContract`) — сотрудникам, что ведут документы сделок, и её менеджеру.
        if ($media->model_type === Deal::class) {
            return $user->canEditDeals() || Deal::whereKey($media->model_id)->where('buyer_id', $user->id)->exists();
        }
        // Скан оригинала сделки (`Offers\Original`, 26.11.2026) — только тем, кто ведёт документы сделок.
        if ($media->model_type === \App\Offers\Original::class) {
            return $user->canEditDeals();
        }
        // Файл просьбы шага сделки (подписанный договор, документ об оплате) — и тем, кто ведёт сделки: модератор видит его в
        // шторке «Оригиналов» и в файлах договора (ревью 26.11.2026: модератору отвечало 403 — `$offer` есть только у файла ТС).
        if ($media->model_type === Requirement::class && $user->canEditDeals() && Requirement::whereKey($media->model_id)->whereNotNull('deal_id')->exists()) {
            return true;
        }
        // Паспорт сотрудника и исполнителя вывоза — тем, кто его правит (`PersonPassport`: модератор, логист своего).
        if ($media->model_type === Party::class && \App\Users\PersonPassport::partyAllows($user, (int) $media->model_id)) {
            return true;
        }
        // Документ об оплате и файлы счёта сделки (10.12.2026: модератору документ об оплате отвечал 404, а прикладывает и убирает
        // он его сам — «Приложить за менеджера»).
        if (in_array($media->model_type, [\App\Billing\Payment::class, \App\Billing\Invoice::class], true) && $user->canEditDeals()) {
            $invoice = $media->model_type === \App\Billing\Invoice::class ? $media->model_id
                : \App\Billing\Payment::whereKey($media->model_id)->value('invoice_id');
            if ($invoice && \App\Billing\Invoice::whereKey($invoice)->whereNotNull('deal_id')->exists()) {
                return true;
            }
        }
        if ($user->isModerator()) {
            // Скан паспорта покупателя, черновика покупателя и собственника (продавца ДКП) — сторон договора сделки (10.12.2026:
            // паспорт собственника модератору отвечал 404, хотя данные собственника ведёт он).
            if ($media->model_type === Party::class) {
                $id = (int) $media->model_id;

                return $user->canEditDeals() && (DealContract::where('seller_party_id', $id)->orWhere('draft_party_id', $id)->exists()
                    || DealContract::whereHas('buyer', fn ($q) => $q->where('party_id', $id))->exists());
            }

            return (bool) $offer?->isEditableBy($user);
        }
        // Файлы ТС — менеджеру, который с ней работает как продавец (гараж, сделка); документы — только отмеченные админом.
        // Исполнитель вывоза — только через `FileAccess` выше (19.10.2026: «Видно менеджеру» и скрытые кадры ему не открывать).
        $works = fn () => $offer && $offer->managedBy($user) && ($media->collection_name !== 'papers' || ForManagers::is($media));

        return match ($media->model_type) {
            // На парковке — ТС, которую человек видит: у управляющего с городом область `Park\City` прячет чужие.
            Car::class => $works() || ($user->canAccess(Section::Park) && Vehicle::where('car_id', $car?->id)->exists()),
            // Файл просьбы — тому, кого просили.
            Requirement::class => Requirement::whereKey($media->model_id)->where('user_id', $user->id)->exists(),
            // Скан паспорта — самому человеку и его менеджеру.
            Party::class => (bool) Party::find($media->model_id)?->managedBy($user),
            default => false,
        };
    }
}
