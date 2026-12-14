<div id="requirement-files" class="flex flex-col">
    @foreach ($requirement->getMedia('files') as $media)
        <x-ui.file :name="\App\Media\DocName::of($media)" :mime="$media->mime_type" :bytes="$media->size" href="/files/{{ $media->id }}">
            <form method="post" action="/deals/{{ $requirement->deal_id }}/files/{{ $media->id }}">@csrf @method('delete')<button class="btn btn-ghost btn-s px-2 text-ink-muted" aria-label="Убрать"><x-ui.icon name="remove" class="size-5"/></button></form>
        </x-ui.file>
    @endforeach
</div>
