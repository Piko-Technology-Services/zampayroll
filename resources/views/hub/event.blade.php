@php
    $seo = [
        'title' => $e->title . ' · ' . $e->dateLabel() . ' | ZamPayroll partner events',
        'description' => $e->summary ?: ($e->typeLabel() . ' for ZamPayroll partners on ' . $e->dateLabel() . '.'),
        'path' => '/partners/events/' . $e->slug,
    ];
    $taken = $e->registrations_count;
    $pct = $e->capacity ? min(100, (int) round($taken / $e->capacity * 100)) : 0;
@endphp
@extends('layouts.site')
@push('head')<link rel="stylesheet" href="{{ asset('assets/css/zp-hub.css') }}">@endpush

@section('content')
<div class="hub" style="padding-top:28px">
<div class="wrap">
    @if($preview)<div class="hub-alert info">Preview: this event is a draft. Only admins can see it.</div>@endif
    @if($e->isCancelled())<div class="hub-alert err">This event has been cancelled.</div>@endif
    <nav class="hub-crumbs" aria-label="Breadcrumb"><a href="{{ route('hub.events') }}">Events</a> › {{ $e->typeLabel() }}</nav>

    <div class="hub-two">
        <div class="hub-main">
            <span class="hub-badge {{ $e->type }}">{{ strtoupper($e->typeLabel()) }}</span>
            <h1 class="hub-title" style="margin-top:12px">{{ $e->title }}</h1>
            @if($e->summary)<p class="hub-sub">{{ $e->summary }}</p>@endif

            <div class="hub-facts">
                <div class="hub-fact"><span>Date</span><b>{{ $e->dateLabel() }}</b></div>
                <div class="hub-fact"><span>Time</span><b>{{ $e->timeLabel() }} Lusaka</b></div>
                @if($e->location)<div class="hub-fact"><span>Where</span><b>{{ $e->location }}</b></div>@endif
                @if($e->join_url && ! $e->isCancelled())<div class="hub-fact"><span>Join link</span><b><a href="{{ $e->join_url }}" target="_blank" rel="noopener nofollow">{{ \Illuminate\Support\Str::limit(preg_replace('~^https?://~', '', $e->join_url), 40) }}</a></b></div>@endif
            </div>

            @if($e->description)<div class="hub-prose">{!! $e->descriptionHtml() !!}</div>@endif

            @if($e->recording && $e->recording->isLive())
                <div class="hub-doc" style="margin-top:22px"><i class="bi bi-play-circle" aria-hidden="true"></i><div><b>Recording available</b><br><small style="color:var(--s-ink-3)">{{ $e->recording->title }}</small></div><a class="btn btn-primary" href="{{ route('hub.material', $e->recording) }}">Watch</a></div>
            @endif

            @unless($e->isCancelled() || $e->isPast())
                <div class="hub-actions">
                    <a class="btn btn-line" href="{{ $e->googleCalendarUrl() }}" target="_blank" rel="noopener"><i class="bi bi-google"></i> Add to Google Calendar</a>
                    <a class="btn btn-line" href="{{ route('hub.ics', $e) }}"><i class="bi bi-calendar-plus"></i> Download .ics</a>
                    <a class="btn btn-line" href="https://wa.me/?text={{ urlencode($e->title . ' · ' . $e->dateLabel() . ' ' . $e->timeLabel() . ' — ' . route('hub.event', $e)) }}" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Share on WhatsApp</a>
                </div>
            @endunless
        </div>

        <aside class="hub-side" id="register">
            <section class="hub-reg">
                @include('hub._flash')
                @if($e->isCancelled())
                    <h2>Cancelled</h2>
                    <p class="hub-small">See the <a href="{{ route('hub.events') }}">events page</a> for other sessions.</p>
                @elseif($e->isPast())
                    <h2>This event has ended</h2>
                    <p class="hub-small">See the <a href="{{ route('hub.events') }}">events page</a> for upcoming sessions.</p>
                @else
                    <h2>Register free</h2>
                    @if($e->capacity)
                        <p class="hub-small" style="margin:.3rem 0 0">{{ $taken }} of {{ $e->capacity }} places taken</p>
                        <div class="hub-bar" aria-hidden="true"><span style="width:{{ $pct }}%"></span></div>
                    @else
                        <div style="height:14px"></div>
                    @endif
                    @if($e->isFull())
                        <p class="hub-small">Sorry, all places are taken.</p>
                    @else
                        <form method="POST" action="{{ route('hub.register', $e) }}">
                            @csrf
                            <div class="hp" aria-hidden="true"><label for="r_website">Leave this empty</label><input type="text" name="website" id="r_website" tabindex="-1" autocomplete="off"></div>
                            <div class="fld"><label for="r_name">Full name</label><input id="r_name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name"></div>
                            <div class="fld"><label for="r_email">Email</label><input type="email" id="r_email" name="email" value="{{ old('email') }}" required autocomplete="email"></div>
                            <div class="fld"><label for="r_phone">WhatsApp number</label><input type="tel" id="r_phone" name="phone" value="{{ old('phone') }}" placeholder="+260" autocomplete="tel"></div>
                            <div class="fld"><label for="r_code">Partner code <span style="font-weight:500;color:var(--s-ink-3)">(if you have one)</span></label><input id="r_code" name="partner_code" value="{{ old('partner_code') }}" maxlength="20"></div>
                            <label class="hub-check"><input type="hidden" name="reminders" value="0"><input type="checkbox" name="reminders" value="1" checked>Send me reminders by email, and by WhatsApp when it's available</label>
                            <button class="btn btn-primary" type="submit" style="width:100%">Register</button>
                            <p class="hub-small">We'll email you the details and a calendar invite{{ $e->join_url ? ', with the join link' : '' }}.</p>
                        </form>
                    @endif
                @endif
            </section>
        </aside>
    </div>
</div>
</div>
@endsection
