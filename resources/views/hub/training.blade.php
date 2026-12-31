@php
    $seo = [
        'title' => 'Partner training: videos, guides and slides | ZamPayroll',
        'description' => 'Free training for ZamPayroll partners: videos, guides, slides and templates on selling, onboarding clients and running payroll in Zambia.',
        'path' => '/partners/training',
    ];
@endphp
@extends('layouts.site')
@push('head')<link rel="stylesheet" href="{{ asset('assets/css/zp-hub.css') }}">@endpush

@section('content')
<div class="hub">
<div class="wrap">
    @include('hub._flash')
    <div class="hub-top">
        <div>
            <p class="hub-kicker">Partner training</p>
            <h1 class="hub-title">Everything you need to sell and support ZamPayroll</h1>
            <p class="hub-sub">Videos, guides, slides and templates. Free to watch and download.</p>
        </div>
        <form class="hub-search" role="search" method="GET" action="{{ route('hub.training') }}">
            @if($category)<input type="hidden" name="category" value="{{ $category->slug }}">@endif
            <label for="hub_q" style="position:absolute;width:1px;height:1px;overflow:hidden">Search training</label>
            <input id="hub_q" type="search" name="q" value="{{ $q }}" placeholder="Search videos, guides, slides">
            <button class="btn btn-primary" type="submit">Search</button>
        </form>
    </div>

    @if($categories->isNotEmpty())
        <nav class="hub-chips" aria-label="Categories">
            <a class="hub-chip {{ $category ? '' : 'on' }}" href="{{ route('hub.training', array_filter(['q' => $q])) }}" @unless($category) aria-current="page" @endunless>All</a>
            @foreach($categories as $c)
                <a class="hub-chip {{ $category?->id === $c->id ? 'on' : '' }}" href="{{ route('hub.training', array_filter(['category' => $c->slug, 'q' => $q])) }}" @if($category?->id === $c->id) aria-current="page" @endif>{{ $c->name }}</a>
            @endforeach
        </nav>
    @endif

    @if($featured || $nextEvent)
        <div class="hub-lead" @unless($featured) style="grid-template-columns:1fr" @endunless>
            @if($featured)
                <a class="hub-feature" href="{{ route('hub.material', $featured) }}">
                    <div class="hub-feature-media">
                        @if($featured->cover_path)<img src="{{ route('hub.cover', $featured) }}" alt="">@endif
                        <span class="hub-play" aria-hidden="true"><i class="bi {{ $featured->isVideo() ? 'bi-play-fill' : 'bi-file-earmark-text' }}"></i></span>
                    </div>
                    <div class="hub-feature-body">
                        <span class="hub-start">START HERE</span>
                        <h2>{{ $featured->title }}</h2>
                        @if($featured->summary)<p>{{ $featured->summary }}</p>@endif
                        <span class="go">{{ $featured->isVideo() ? 'Watch now' : 'Open' }} →</span>
                    </div>
                </a>
            @endif
            @if($nextEvent)
                <aside class="hub-next">
                    <p class="hub-eyebrow">Next event</p>
                    <h2>{{ $nextEvent->typeLabel() }}: {{ $nextEvent->title }}</h2>
                    <p>{{ $nextEvent->dateLabel() }} · {{ $nextEvent->timeLabel() }}@if($nextEvent->location) · {{ $nextEvent->location }}@endif</p>
                    @if($nextEvent->capacity)<p>{{ $nextEvent->registrations_count }} of {{ $nextEvent->capacity }} places taken</p>@endif
                    <a class="btn btn-primary" href="{{ route('hub.event', $nextEvent) }}">Register free</a>
                    <a href="{{ route('hub.events') }}" style="text-align:center;font-weight:600">All events</a>
                </aside>
            @endif
        </div>
    @endif

    <div class="hub-h2">
        <h2>{{ $q !== '' ? 'Results for “' . $q . '”' : ($category?->name ?? 'All materials') }}</h2>
        <span>{{ $materials->count() }} {{ \Illuminate\Support\Str::plural('item', $materials->count()) }}</span>
    </div>

    @if($materials->isEmpty())
        <p class="hub-empty">{{ $q !== '' ? 'Nothing matches that search. Try another word.' : 'Nothing here yet. Subscribe below to hear when new training is posted.' }}</p>
    @else
        <div class="hub-grid">
            @foreach($materials as $m)
                <a class="hub-card" href="{{ route('hub.material', $m) }}">
                    @if($m->cover_path)<div class="thumb"><img src="{{ route('hub.cover', $m) }}" alt="" loading="lazy"></div>@endif
                    <div class="hub-badges"><span class="hub-badge {{ $m->badge() }}">{{ $m->badge() }}</span>@if($m->isNew())<span class="hub-new">NEW</span>@endif</div>
                    <h3>{{ $m->title }}</h3>
                    @if($m->summary)<p>{{ $m->summary }}</p>@endif
                    <span class="meta">{{ $m->meta() }}</span>
                </a>
            @endforeach
        </div>
    @endif

    @include('hub._subscribe')
</div>
</div>
@endsection
