@php
    $seo = [
        'title' => 'Partner events: training sessions and meetings | ZamPayroll',
        'description' => 'Online training, webinars and in-person meetings for ZamPayroll partners. Free to join.',
        'path' => '/partners/events',
    ];
@endphp
@extends('layouts.site')
@push('head')<link rel="stylesheet" href="{{ asset('assets/css/zp-hub.css') }}">@endpush

@section('content')
<div class="hub">
<div class="wrap">
    @include('hub._flash')
    <p class="hub-kicker">Partner events</p>
    <h1 class="hub-title">Training sessions and meetings</h1>
    <p class="hub-sub">Online and in person. All times are Lusaka time.</p>

    <div class="hub-filters">
        <nav class="hub-seg" aria-label="When">
            <a href="{{ route('hub.events', array_filter(['type' => $type])) }}" class="{{ $tab === 'upcoming' ? 'on' : '' }}" @if($tab === 'upcoming') aria-current="page" @endif>Upcoming</a>
            <a href="{{ route('hub.events', array_filter(['when' => 'past', 'type' => $type])) }}" class="{{ $tab === 'past' ? 'on' : '' }}" @if($tab === 'past') aria-current="page" @endif>Past</a>
        </nav>
        <nav class="hub-chips" style="margin:0" aria-label="Type">
            <a class="hub-chip {{ $type ? '' : 'on' }}" href="{{ route('hub.events', array_filter(['when' => $tab === 'past' ? 'past' : null])) }}">All</a>
            @foreach($types as $k => $label)
                <a class="hub-chip {{ $type === $k ? 'on' : '' }}" href="{{ route('hub.events', array_filter(['when' => $tab === 'past' ? 'past' : null, 'type' => $k])) }}">{{ $label }}</a>
            @endforeach
        </nav>
        @if($tab === 'upcoming' && $events->where('status', 'published')->isNotEmpty())<a class="cal" href="{{ route('hub.ics.all') }}"><i class="bi bi-calendar-plus"></i> Add all to my calendar</a>@endif
    </div>

    @if($events->isEmpty())
        <p class="hub-empty" style="margin-top:24px">{{ $tab === 'past' ? 'No past events yet.' : 'No upcoming events right now. Subscribe below to hear about the next one.' }}</p>
    @else
        <ul class="hub-events">
            @foreach($events as $e)
                @php $start = $e->localStart(); $left = $e->placesLeft(); @endphp
                <li class="hub-ev {{ $e->isCancelled() ? 'cancelled' : '' }}">
                    <div class="hub-date" aria-hidden="true"><span class="m">{{ strtoupper($start->format('M')) }}</span><span class="d">{{ $start->format('d') }}</span><span class="w">{{ $start->format('D') }}</span></div>
                    <div class="hub-ev-body">
                        <div class="hub-badges">
                            <span class="hub-badge {{ $e->type }}">{{ $e->typeLabel() }}</span>
                            @if($e->isCancelled())<span class="hub-badge red">CANCELLED</span>@endif
                            @if($tab === 'past' && $e->recording)<span class="hub-badge grey">RECORDING AVAILABLE</span>@endif
                        </div>
                        <h2><a href="{{ route('hub.event', $e) }}">{{ $e->title }}</a></h2>
                        <p>{{ $e->dateLabel() }} · {{ $e->timeLabel() }}@if($e->location) · {{ $e->location }}@endif</p>
                    </div>
                    <div class="hub-ev-act">
                        @if($tab === 'past')
                            @if($e->recording && $e->recording->isLive())
                                <a class="btn btn-line" href="{{ route('hub.material', $e->recording) }}">Watch recording</a>
                            @else
                                <a class="btn btn-line" href="{{ route('hub.event', $e) }}">Details</a>
                            @endif
                        @elseif($e->isCancelled())
                            <a class="btn btn-line" href="{{ route('hub.event', $e) }}">Details</a>
                        @else
                            <a class="btn btn-primary" href="{{ route('hub.event', $e) }}#register">{{ $e->isFull() ? 'Full · details' : 'Register' }}</a>
                            <small>{{ $left === null ? 'Open to all' : ($left === 0 ? 'No places left' : $left . ' ' . \Illuminate\Support\Str::plural('place', $left) . ' left') }}</small>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @include('hub._subscribe')
</div>
</div>
@endsection
