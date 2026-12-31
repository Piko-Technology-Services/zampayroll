@extends('platform.layout')
@section('title', 'Partner hub · ZamPayroll admin')
@section('content')
@include('platform.hub._head')
<form class="pl-filter" method="GET">
    <div class="pr-search" style="max-width:320px"><i class="bi bi-search"></i><input type="search" name="q" value="{{ $q }}" placeholder="Search titles"></div>
    @foreach(['' => 'All', 'published' => 'Published', 'scheduled' => 'Scheduled', 'draft' => 'Drafts'] as $v => $l)
        <a href="{{ route('platform.hub.materials', array_filter(['q' => $q, 'state' => $v])) }}" class="{{ (string) $state === $v ? 'on' : '' }}">{{ $l }}</a>
    @endforeach
</form>
<section class="pr-card">
    @if($materials->isEmpty())
        <p class="pp-muted" style="margin:0">Nothing here yet. <a href="{{ route('platform.hub.materials.create') }}">Add the first material</a>: a video, a PDF guide, slides or an article.</p>
    @else
    <div class="pr-tablewrap">
        <table class="pr-table pr-hist">
            <thead><tr><th>Title</th><th>Type</th><th>Category</th><th>Status</th><th style="text-align:right">Views</th><th style="text-align:right">Comments</th><th>Updated</th></tr></thead>
            <tbody>
            @foreach($materials as $m)
                @php $st = $m->state(); @endphp
                <tr onclick="location.href='{{ route('platform.hub.materials.edit', $m) }}'">
                    <td><a href="{{ route('platform.hub.materials.edit', $m) }}"><b>{{ $m->title }}</b></a>@if($m->pinned)<span class="hub-pin">PINNED</span>@endif</td>
                    <td>{{ $m->badge() }}</td>
                    <td class="pp-muted">{{ $m->category?->name ?? '—' }}</td>
                    <td><span class="hub-tag {{ $st }}">{{ ucfirst($st) }}</span>
                        @if($st === 'scheduled')<br><small class="pp-muted">{{ $m->published_at->copy()->timezone(config('hub.timezone'))->format('j M, H:i') }}</small>@endif</td>
                    <td class="num">{{ $st === 'published' ? number_format($m->views) : '—' }}</td>
                    <td class="num">{{ $m->comments_count }}@if($m->pending_count) <small style="color:#B54708">({{ $m->pending_count }} new)</small>@endif</td>
                    <td>{{ $m->updated_at->copy()->timezone(config('hub.timezone'))->format('j M Y') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="hub-note">Pinned items show first, then by the order number on each item (lower first), then newest. Every change is saved in the audit log.</p>
    @endif
</section>
@endsection
