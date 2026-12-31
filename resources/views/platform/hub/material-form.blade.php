@extends('platform.layout')
@section('title', ($m->exists ? 'Edit ' . $m->title : 'New material') . ' · Partner hub')
@section('content')
@php
    $v = fn ($key, $default = null) => old($key, $default);
    $kind = $v('kind', $m->kind);
    $state = $m->exists ? $m->state() : 'draft';
    $publish = $v('publish', ['draft' => 'draft', 'published' => 'now', 'scheduled' => 'schedule'][$state]);
    $publishAt = $v('publish_at', $m->published_at && $state === 'scheduled' ? $m->published_at->copy()->timezone($tz)->format('Y-m-d\TH:i') : now($tz)->addDay()->setTime(8, 0)->format('Y-m-d\TH:i'));
    $captions = $m->exists ? $m->files->where('role', 'caption')->sortByDesc('is_default')->values() : collect();
    $attachments = $m->exists ? $m->files->where('role', 'attachment')->values() : collect();
    $main = $m->exists ? $m->files->firstWhere('role', 'main') : null;
    $checked = fn ($key, $current) => old('_token') ? (bool) old($key) : (bool) $current;
@endphp
<div class="pr-head">
    <div>
        <h1>{{ $m->exists ? $m->title : 'New material' }}
            @if($m->exists)<span class="hub-tag {{ $state }}" style="vertical-align:middle;font-family:var(--zp-font)">{{ ucfirst($state) }}</span>@endif</h1>
        <p>@if($m->exists)<a href="{{ route('hub.material', $m) }}" target="_blank">{{ route('hub.material', $m) }}</a>@else Videos, documents, slides, articles and links for /partners/training.@endif</p>
    </div>
    <div class="pr-head-actions">
        @if($m->exists)<a class="pp-btn pp-btn-ghost" href="{{ route('hub.material', $m) }}" target="_blank"><i class="bi bi-eye"></i> {{ $state === 'published' ? 'View' : 'Preview' }}</a>@endif
        <a class="pp-btn" href="{{ route('platform.hub.materials') }}"><i class="bi bi-arrow-left"></i> Back</a>
    </div>
</div>
@include('platform.hub._tabs')

<form id="hubForm" method="POST" enctype="multipart/form-data" action="{{ $m->exists ? route('platform.hub.materials.update', $m) : route('platform.hub.materials.store') }}">
    @csrf
    @if($m->exists) @method('PUT') @endif
    <div id="hubErrors" class="pl-alert bad" role="alert" hidden></div>

    <div class="hub-two">
        <div class="l">
            <section class="pr-card">
                <fieldset style="border:0;margin:0 0 1rem;padding:0">
                    <legend style="font-size:.85rem;font-weight:700;margin-bottom:.5rem">What are you adding?</legend>
                    <div class="hub-kinds">
                        @foreach(\App\Models\Hub\HubMaterial::KINDS as $k => $label)
                            <label><input type="radio" name="kind" value="{{ $k }}" @checked($kind === $k)><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="pp-field"><label for="title">Title</label><input class="pp-input" id="title" name="title" value="{{ $v('title', $m->title) }}" maxlength="200" required></div>
                <div class="pp-field"><label for="summary">One-line summary <small class="pp-muted">(shown on the card)</small></label><input class="pp-input" id="summary" name="summary" value="{{ $v('summary', $m->summary) }}" maxlength="300"></div>
                <div class="pp-grid">
                    <div class="pp-field"><label for="category_id">Category</label>
                        <select class="pp-input" id="category_id" name="category_id">
                            <option value="">No category</option>
                            @foreach($categories as $c)<option value="{{ $c->id }}" @selected((string) $v('category_id', $m->category_id) === (string) $c->id)>{{ $c->name }}</option>@endforeach
                        </select>
                        <p class="hub-note"><a href="{{ route('platform.hub.categories') }}">Manage categories</a></p></div>
                    <div class="pp-field"><label for="tags">Tags <small class="pp-muted">(help search)</small></label><input class="pp-input" id="tags" name="tags" value="{{ $v('tags', $m->tags) }}" maxlength="300" placeholder="PAYE, NAPSA, onboarding"></div>
                </div>
            </section>

            {{-- Uploaded video --}}
            <section class="pr-card" data-kind-show="video_file">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">Video file</h2>
                @if($m->video_path)
                    <ul class="hub-files-admin"><li><i class="bi bi-camera-video"></i><span>Current video · {{ number_format(($m->video_size ?? 0) / 1048576, 1) }} MB</span><a href="{{ route('hub.video', $m) }}" target="_blank">Play</a></li></ul>
                    <p class="hub-note">Choose a new file only to replace it.</p>
                @endif
                <input class="pp-input" type="file" name="video" id="video" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov,.m4v" style="margin-top:.5rem">
                <div id="hubUpload" hidden><p class="hub-note" id="hubUploadText">Uploading…</p><div class="hub-progress"><span id="hubUploadBar"></span></div></div>
                <p class="hub-note">MP4 (best for phones), WebM or MOV, up to {{ number_format($maxVideoMb) }} MB. Keep this page open while it uploads.</p>
                @if($phpLimitMb < $maxVideoMb)
                    <p class="hub-warn">This server only accepts uploads up to {{ $phpLimitMb }} MB. To allow bigger videos, raise <code>upload_max_filesize</code> and <code>post_max_size</code> in php.ini and restart Apache.</p>
                @endif
            </section>

            {{-- YouTube / Vimeo / web link --}}
            <section class="pr-card" data-kind-show="video_link link">
                <div class="pp-field" style="margin:0"><label for="url">Link</label><input class="pp-input" type="url" id="url" name="url" value="{{ $v('url', $m->url) }}" placeholder="https://www.youtube.com/watch?v=… or https://vimeo.com/…"></div>
                <p class="hub-note" data-kind-show="video_link">YouTube (public or unlisted) or Vimeo. The video plays on the training page.</p>
            </section>

            {{-- Video details: captions, cover, chapters --}}
            <section class="pr-card" data-kind-show="video_file video_link">
                <h2 style="font-size:1.05rem;margin:0 0 .3rem">Captions</h2>
                <p class="hub-note" style="margin-top:0" data-kind-show="video_link">For YouTube and Vimeo, captions added there show in their player. Files added here are offered as downloads.</p>
                @if($captions->isNotEmpty())
                    <ul class="hub-files-admin">
                        @foreach($captions as $c)
                            <li><b style="min-width:80px">{{ $c->label }}</b><span>{{ $c->original_name }}{{ $c->is_default ? ' · shown by default' : '' }}</span>
                                @unless($c->is_default)<button class="pp-btn pp-btn-ghost pp-btn-sm" type="submit" form="def{{ $c->id }}">Make default</button>@endunless
                                <button class="pp-btn pp-btn-ghost pp-btn-sm" type="submit" form="del{{ $c->id }}" style="color:var(--zp-red)">Remove</button></li>
                        @endforeach
                    </ul>
                @endif
                <div id="capRows" style="display:flex;flex-direction:column;gap:.5rem;margin-top:.6rem">
                    <div class="pp-grid" style="align-items:end">
                        <div class="pp-field" style="margin:0"><label>Language</label><select class="pp-input" name="caption_lang[]">@foreach($languages as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select></div>
                        <div class="pp-field" style="margin:0"><label>Captions file (.vtt or .srt)</label><input class="pp-input" type="file" name="captions[]" accept=".vtt,.srt"></div>
                    </div>
                </div>
                <button type="button" class="pp-btn pp-btn-ghost pp-btn-sm" id="addCap" style="margin-top:.6rem"><i class="bi bi-plus"></i> Another language</button>
                <p class="hub-note">A new file for a language that's already there replaces it. .srt files are converted so browsers can show them.</p>

                <div class="pp-grid" style="margin-top:1rem">
                    <div class="pp-field"><label for="duration">Length <small class="pp-muted">(e.g. 18:40)</small></label><input class="pp-input" id="duration" name="duration" value="{{ $v('duration', $m->duration) }}" maxlength="20" placeholder="18:40"></div>
                    <div class="pp-field"><label for="chapters">Chapters <small class="pp-muted">(one per line)</small></label><textarea class="pp-input" id="chapters" name="chapters" rows="4" placeholder="0:00 What ZamPayroll does&#10;2:15 Signing up a company">{{ $v('chapters', $m->chapters) }}</textarea></div>
                </div>
            </section>

            {{-- Document / slides --}}
            <section class="pr-card" data-kind-show="document slides">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">File</h2>
                @if($main)
                    <ul class="hub-files-admin"><li><i class="bi bi-file-earmark"></i><span>{{ $main->original_name }} · {{ $main->sizeLabel() }} · {{ number_format($main->downloads) }} downloads</span><a href="{{ route('hub.file', $main) }}" target="_blank">Open</a></li></ul>
                    <p class="hub-note">Choose a new file only to replace it. The page link stays the same.</p>
                @endif
                <input class="pp-input" type="file" name="main_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.csv,.txt,.zip,.png,.jpg,.jpeg" style="margin-top:.5rem">
                <p class="hub-note">PDF works best: it opens right on the page. Up to {{ $maxFileMb }} MB.</p>
            </section>

            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem" data-kind-show="video_file video_link document slides link">Description</h2>
                <h2 style="font-size:1.05rem;margin:0 0 .6rem" data-kind-show="article">Article</h2>
                <textarea class="pp-input" name="body" id="body" rows="{{ $kind === 'article' ? 16 : 6 }}" maxlength="100000">{{ $v('body', $m->body) }}</textarea>
                <p class="hub-note">Plain text, or Markdown: **bold**, ## headings, - lists, [links](https://…).</p>

                <h2 style="font-size:1.05rem;margin:1.2rem 0 .3rem">Downloads</h2>
                @if($attachments->isNotEmpty())
                    <ul class="hub-files-admin">
                        @foreach($attachments as $f)
                            <li><i class="bi bi-paperclip"></i><span>{{ $f->original_name }} · {{ $f->sizeLabel() }} · {{ number_format($f->downloads) }} downloads</span>
                                <button class="pp-btn pp-btn-ghost pp-btn-sm" type="submit" form="del{{ $f->id }}" style="color:var(--zp-red)">Remove</button></li>
                        @endforeach
                    </ul>
                @endif
                <input class="pp-input" type="file" name="attachments[]" multiple style="margin-top:.5rem">
                <p class="hub-note">Slides, checklists, templates. Up to {{ $maxFileMb }} MB each.</p>

                <h2 style="font-size:1.05rem;margin:1.2rem 0 .3rem">Cover picture</h2>
                @if($m->cover_path)<img src="{{ route('hub.cover', $m) }}" alt="" style="max-width:240px;border-radius:10px;display:block;margin:.3rem 0">@endif
                <input class="pp-input" type="file" name="cover" accept="image/*">
                <p class="hub-note">Optional. Shown on the card and before the video plays. 16:9 works best.</p>
            </section>
        </div>

        <div class="r">
            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">Publishing</h2>
                <label class="hub-check"><input type="radio" name="publish" value="draft" @checked($publish === 'draft')>Draft <small class="pp-muted">(only admins see it)</small></label>
                <label class="hub-check"><input type="radio" name="publish" value="now" @checked($publish === 'now')>{{ $state === 'published' ? 'Published' : 'Publish now' }}</label>
                <label class="hub-check"><input type="radio" name="publish" value="schedule" @checked($publish === 'schedule')>Schedule</label>
                <div class="pp-field" style="margin:.4rem 0 .8rem"><label for="publish_at">Goes live (Lusaka time)</label><input class="pp-input" type="datetime-local" id="publish_at" name="publish_at" value="{{ $publishAt }}"></div>
                <label class="hub-check"><input type="checkbox" name="pinned" value="1" @checked($checked('pinned', $m->pinned))>Pin to the top of Training <small class="pp-muted">(the first pinned item is shown as “Start here”)</small></label>
                <label class="hub-check"><input type="checkbox" name="allow_comments" value="1" @checked($checked('allow_comments', $m->allow_comments))>Allow comments (approved before they show)</label>
                <label class="hub-check"><input type="checkbox" name="allow_downloads" value="1" @checked($checked('allow_downloads', $m->allow_downloads))>Allow downloads</label>
                <div class="pp-field" style="margin:.6rem 0 0"><label for="sort">Order <small class="pp-muted">(lower shows first)</small></label><input class="pp-input" type="number" id="sort" name="sort" value="{{ $v('sort', $m->sort ?? 0) }}"></div>
            </section>

            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">Tell people when it goes live</h2>
                @if($m->notified_at)
                    <p class="hub-note" style="margin:0">Announced by email on {{ $m->notified_at->copy()->timezone($tz)->format('j M Y, H:i') }}.</p>
                @else
                    <label class="hub-check"><input type="checkbox" name="notify_email" value="1" @checked($checked('notify_email', $m->notify_email))><span>Email<br><small class="pp-muted">{{ number_format($audience) }} active partners and subscribers</small></span></label>
                @endif
                <label class="hub-check" style="color:#6B7A70"><input type="checkbox" disabled><span>WhatsApp<br><small>Coming soon, once the WhatsApp API is connected</small></span></label>
                <p class="hub-note">Sent once, within 5 minutes of going live.</p>
            </section>

            <button class="pp-btn pp-btn-primary" type="submit" style="justify-content:center;min-height:48px">Save</button>
        </div>
    </div>
</form>

@if($m->exists)
    @foreach($m->files as $f)
        <form id="del{{ $f->id }}" method="POST" action="{{ route('platform.hub.files.destroy', $f) }}" onsubmit="return confirm('Remove {{ addslashes($f->original_name) }}?')">@csrf @method('DELETE')</form>
        @if($f->role === 'caption')<form id="def{{ $f->id }}" method="POST" action="{{ route('platform.hub.files.default', $f) }}">@csrf</form>@endif
    @endforeach
    <form method="POST" action="{{ route('platform.hub.materials.destroy', $m) }}" onsubmit="return confirm('Delete “{{ addslashes($m->title) }}” and its files and comments? This can\'t be undone.')" style="margin-top:1.5rem">
        @csrf @method('DELETE')
        <button class="pp-btn pp-btn-ghost" style="color:var(--zp-red)"><i class="bi bi-trash"></i> Delete this material</button>
    </form>
@endif
@endsection

@push('scripts')
<script>
(function () {
    const form = document.getElementById('hubForm');
    form.classList.add('hub-js');
    const show = () => {
        const k = (form.querySelector('input[name=kind]:checked') || {}).value;
        form.querySelectorAll('[data-kind-show]').forEach(el => el.classList.toggle('show', el.dataset.kindShow.split(' ').includes(k)));
        document.getElementById('body').rows = k === 'article' ? 16 : 6;
    };
    form.querySelectorAll('input[name=kind]').forEach(r => r.addEventListener('change', show));
    show();

    document.getElementById('addCap').addEventListener('click', function () {
        const rows = document.getElementById('capRows');
        const row = rows.firstElementChild.cloneNode(true);
        row.querySelector('input[type=file]').value = '';
        rows.appendChild(row);
    });

    // Big videos: upload in the background with a progress bar
    form.addEventListener('submit', function (ev) {
        const video = document.getElementById('video');
        const kind = (form.querySelector('input[name=kind]:checked') || {}).value;
        if (kind !== 'video_file' || !video.files.length || !window.FormData) return;
        ev.preventDefault();
        const box = document.getElementById('hubUpload'), bar = document.getElementById('hubUploadBar'), txt = document.getElementById('hubUploadText');
        const errs = document.getElementById('hubErrors');
        const btns = form.querySelectorAll('button[type=submit]');
        box.hidden = false; errs.hidden = true; btns.forEach(b => b.disabled = true);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', form.action);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.upload.onprogress = e => { if (e.lengthComputable) { const p = Math.round(e.loaded / e.total * 100); bar.style.width = p + '%'; txt.textContent = p < 100 ? 'Uploading… ' + p + '%' : 'Saving…'; } };
        xhr.onload = function () {
            let data = {}; try { data = JSON.parse(xhr.responseText); } catch (e) {}
            if (xhr.status >= 200 && xhr.status < 300 && data.redirect) { location.href = data.redirect; return; }
            btns.forEach(b => b.disabled = false); box.hidden = true;
            const list = data.errors ? Object.values(data.errors).flat() : [xhr.status === 413 ? 'The video is bigger than the server allows.' : 'The upload didn\'t finish. Please try again.'];
            errs.textContent = list.join(' '); errs.hidden = false; errs.scrollIntoView({ behavior: 'smooth', block: 'center' });
        };
        xhr.onerror = function () { btns.forEach(b => b.disabled = false); box.hidden = true; errs.textContent = 'The connection dropped while uploading. Please try again.'; errs.hidden = false; };
        xhr.send(new FormData(form));
    });
})();
</script>
@endpush
