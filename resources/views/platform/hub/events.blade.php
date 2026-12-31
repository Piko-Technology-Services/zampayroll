@extends('platform.layout')
@section('title', 'Events · Partner hub')
@section('content')
@include('platform.hub._head')
@php
    $tz = config('hub.timezone');
    $groups = ['Upcoming' => $upcoming, 'Drafts' => $drafts, 'Past' => $past];
@endphp
@foreach($groups as $label => $list)
    @continue($label !== 'Upcoming' && $list->isEmpty())
    <section class="pr-card" style="margin-bottom:1rem">
        <h2 style="font-size:1.05rem;margin:0 0 .6rem">{{ $label }}</h2>
        @if($list->isEmpty())
            <p class="pp-muted" style="margin:0">No upcoming events. <a href="{{ route('platform.hub.events.create') }}">Add one</a>.</p>
        @else
        <div class="pr-tablewrap">
            <table class="pr-table pr-hist">
                <thead><tr><th>Event</th><th>Type</th><th>When (Lusaka)</th><th>Status</th><th style="text-align:right">Registered</th></tr></thead>
                <tbody>
                @foreach($list as $e)
                    <tr onclick="location.href='{{ route('platform.hub.events.edit', $e) }}'">
                        <td><a href="{{ route('platform.hub.events.edit', $e) }}"><b>{{ $e->title }}</b></a><br><small class="pp-muted">{{ $e->location }}</small></td>
                        <td>{{ $e->typeLabel() }}</td>
                        <td>{{ $e->dateLabel() }}<br><small class="pp-muted">{{ $e->timeLabel() }}</small></td>
                        <td><span class="hub-tag {{ $e->status }}">{{ ucfirst($e->status) }}</span></td>
                        <td class="num">{{ $e->registrations_count }}{{ $e->capacity ? ' / ' . $e->capacity : '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </section>
@endforeach
@endsection
