@php
    $seo = [
        'title' => $m->title . ' | ZamPayroll partner training',
        'description' => $m->summary ?: 'Free training for ZamPayroll partners.',
        'path' => '/partners/training/' . $m->slug,
    ];
    $main = $m->files->firstWhere('role', 'main');
    $captions = $m->files->where('role', 'caption')->sortByDesc('is_default')->values();
    $attachments = $m->allow_downloads ? $m->files->where('role', 'attachment')->values() : collect();
    $chapters = $m->chapterList();
    $embed = $m->kind === 'video_link' ? $m->embedUrl() : null;
@endphp
@extends('layouts.site')
@push('head')<link rel="stylesheet" href="{{ asset('assets/css/zp-hub.css') }}">@endpush

@section('content')
<div class="hub" style="padding-top:28px">
<div class="wrap">
    @if($preview)<div class="hub-alert info">Preview: only admins can see this. It's {{ $m->state() === 'scheduled' ? 'scheduled for ' . $m->published_at->copy()->timezone(config('hub.timezone'))->format('D j M Y, H:i') : 'a draft' }}.</div>@endif
    @include('hub._flash')
    <nav class="hub-crumbs" aria-label="Breadcrumb"><a href="{{ route('hub.training') }}">Training</a>@if($m->category) › <a href="{{ route('hub.training', ['category' => $m->category->slug]) }}">{{ $m->category->name }}</a>@endif</nav>

    <div class="hub-two">
        <div class="hub-main">
            @if($m->kind === 'video_file')
                <div class="hub-player">
                    <video id="hubVideo" controls preload="metadata" playsinline @if($m->cover_path) poster="{{ route('hub.cover', $m) }}" @endif>
                        <source src="{{ route('hub.video', $m) }}" type="{{ $m->video_mime ?: 'video/mp4' }}">
                        @foreach($captions as $c)
                            <track kind="captions" src="{{ route('hub.file', $c) }}" srclang="{{ $c->lang }}" label="{{ $c->label }}" @if($c->is_default) default @endif>
                        @endforeach
                        Your browser can't play this video. <a href="{{ route('hub.video', $m) }}">Download it</a>.
                    </video>
                </div>
            @elseif($embed)
                <div class="hub-player"><iframe src="{{ $embed }}" title="{{ $m->title }}" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>
            @endif

            <h1 class="hub-item-title">{{ $m->title }}</h1>
            <p class="hub-item-meta">
                {{ $m->badge() }}@if($m->meta() && $m->kind !== 'article') · {{ $m->meta() }}@endif
                · Updated {{ $m->updated_at->copy()->timezone(config('hub.timezone'))->format('j M Y') }}
                @if($captions->isNotEmpty()) · Captions in {{ $captions->pluck('label')->join(', ', ' and ') }}@endif
            </p>
            @if($m->summary && $m->kind !== 'article')<p class="hub-prose" style="margin-top:12px">{{ $m->summary }}</p>@endif

            @if($main)
                <div class="hub-doc" style="margin-top:18px">
                    <i class="bi bi-file-earmark-{{ $main->extension() === 'pdf' ? 'pdf' : 'text' }}" aria-hidden="true"></i>
                    <div><b>{{ $main->original_name }}</b><br><small style="color:var(--s-ink-3)">{{ $main->typeLabel() }} · {{ $main->sizeLabel() }}</small></div>
                    @if($main->opensInline())<a class="btn btn-line" href="{{ route('hub.file', $main) }}" target="_blank" rel="noopener">Open</a>@endif
                    <a class="btn btn-primary" href="{{ route('hub.file', ['file' => $main, 'download' => 1]) }}"><i class="bi bi-download"></i> Download</a>
                </div>
                @if($main->extension() === 'pdf')<iframe class="hub-pdf" src="{{ route('hub.file', $main) }}" title="{{ $main->original_name }}"></iframe>@endif
            @endif

            @if($m->kind === 'link' && $m->url)
                <div class="hub-doc" style="margin-top:18px">
                    <i class="bi bi-link-45deg" aria-hidden="true"></i>
                    <div><b>{{ parse_url($m->url, PHP_URL_HOST) }}</b><br><small style="color:var(--s-ink-3);word-break:break-all">{{ $m->url }}</small></div>
                    <a class="btn btn-primary" href="{{ $m->url }}" target="_blank" rel="noopener nofollow">Open the link <i class="bi bi-box-arrow-up-right"></i></a>
                </div>
            @endif

            @if($m->body)<div class="hub-prose">{!! $m->bodyHtml() !!}</div>@endif

            @if($chapters)
                <h2 class="hub-sec-title">Chapters</h2>
                <ol class="hub-chapters">
                    @foreach($chapters as $ch)
                        <li><button type="button" data-seek="{{ $ch['seconds'] }}" @if($m->kind !== 'video_file') disabled @endif><b>{{ $ch['time'] }}</b>{{ $ch['label'] }}</button></li>
                    @endforeach
                </ol>
            @endif

            @if($m->allow_comments)
                <section class="hub-comments" id="comments" aria-labelledby="cm">
                    <h2 class="hub-sec-title" id="cm">Questions and comments · {{ $comments->count() + $comments->sum(fn ($c) => $c->replies->count()) }}</h2>
                    <form class="hub-cform" method="POST" action="{{ route('hub.comment', $m) }}">
                        @csrf
                        <div class="hp" aria-hidden="true"><label for="c_website">Leave this empty</label><input type="text" name="website" id="c_website" tabindex="-1" autocomplete="off"></div>
                        <div class="fld"><label for="c_name">Your name</label><input id="c_name" name="name" value="{{ old('name') }}" required maxlength="80" autocomplete="name"></div>
                        <div class="fld"><label for="c_email">Email <span style="font-weight:500;color:var(--s-ink-3)">(not shown)</span></label><input type="email" id="c_email" name="email" value="{{ old('email') }}" required autocomplete="email"></div>
                        <div class="fld wide"><label for="c_body">Comment or question</label><textarea id="c_body" name="body" required maxlength="2000">{{ old('body') }}</textarea></div>
                        <div class="wide" style="display:flex;flex-wrap:wrap;align-items:center;gap:12px"><button class="btn btn-primary" type="submit">Post comment</button><small style="color:var(--s-ink-3)">Comments appear after the ZamPayroll team checks them.</small></div>
                    </form>
                    @if($comments->isNotEmpty())
                        <ul class="hub-clist">
                            @foreach($comments as $c)
                                @include('hub._comment', ['c' => $c])
                                @foreach($c->replies as $r)@include('hub._comment', ['c' => $r])@endforeach
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </div>

        <aside class="hub-side">
            @if($attachments->isNotEmpty() || ($m->allow_downloads && $captions->isNotEmpty()))
                <section class="hub-panel">
                    <h2>Downloads</h2>
                    <ul class="hub-files">
                        @foreach($attachments as $f)
                            <li><a href="{{ route('hub.file', ['file' => $f, 'download' => 1]) }}"><i class="bi bi-download" aria-hidden="true"></i><span><b>{{ $f->label ?: $f->original_name }}</b><small>{{ $f->typeLabel() }} · {{ $f->sizeLabel() }}</small></span></a></li>
                        @endforeach
                        @if($m->allow_downloads)
                            @foreach($captions as $c)
                                <li><a href="{{ route('hub.file', $c) }}" download="{{ $m->slug }}.{{ $c->lang }}.vtt"><i class="bi bi-badge-cc" aria-hidden="true"></i><span><b>Captions</b><small>{{ $c->label }} · .vtt</small></span></a></li>
                            @endforeach
                        @endif
                    </ul>
                </section>
            @endif
            @if($related->isNotEmpty())
                <section class="hub-panel">
                    <h2>Watch next</h2>
                    <div class="hub-related">
                        @foreach($related as $r)
                            <a href="{{ route('hub.material', $r) }}">{{ $r->title }}<small>{{ $r->badge() }}@if($r->meta()) · {{ $r->meta() }}@endif</small></a>
                        @endforeach
                    </div>
                </section>
            @endif
            <a class="btn btn-line" href="https://wa.me/?text={{ urlencode($m->title . ' — ' . route('hub.material', $m)) }}" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Share on WhatsApp</a>
        </aside>
    </div>

    @include('hub._subscribe')
</div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const v = document.getElementById('hubVideo');
        if (!v) return;
        document.querySelectorAll('[data-seek]').forEach(function (b) {
            b.addEventListener('click', function () { v.currentTime = +b.dataset.seek; v.play(); v.scrollIntoView({ behavior: 'smooth', block: 'center' }); });
        });
    })();
</script>
@endpush
