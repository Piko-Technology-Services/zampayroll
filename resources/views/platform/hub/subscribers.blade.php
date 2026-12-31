@extends('platform.layout')
@section('title', 'Subscribers · Partner hub')
@section('content')
@include('platform.hub._head')
<div class="hub-stats">
    <div><span>Announcements reach</span><b>{{ number_format($audience) }}</b></div>
    <div><span>Subscribed</span><b>{{ number_format($countSubs) }}</b></div>
</div>
<p class="pp-muted" style="font-size:.88rem;margin:0 0 .8rem">Announcements go to every active partner and everyone who subscribed on the training or events pages. Each email has an unsubscribe link.</p>
<form class="pl-filter" method="GET">
    <div class="pr-search" style="max-width:320px"><i class="bi bi-search"></i><input type="search" name="q" value="{{ $q }}" placeholder="Email or name"></div>
    <a href="{{ route('platform.hub.subscribers', array_filter(['q' => $q, 'export' => 'csv'])) }}"><i class="bi bi-download"></i> Download CSV</a>
</form>
<section class="pr-card">
    <div class="pr-tablewrap">
        <table class="pr-table">
            <thead><tr><th>Email</th><th>Name</th><th>From</th><th>Since</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse($subscribers as $s)
                <tr>
                    <td><b>{{ $s->email }}</b></td>
                    <td>{{ $s->name ?: '—' }}</td>
                    <td>{{ ['form' => 'Sign-up form', 'partner' => 'Partner', 'event' => 'Event'][$s->source] ?? $s->source }}</td>
                    <td>{{ $s->created_at->format('j M Y') }}</td>
                    <td>@if($s->unsubscribed_at)<span class="hub-tag">Unsubscribed {{ $s->unsubscribed_at->format('j M') }}</span>@else<span class="hub-tag published">Subscribed</span>@endif</td>
                    <td style="text-align:right">
                        <form method="POST" action="{{ route('platform.hub.subscribers.action') }}">@csrf<input type="hidden" name="id" value="{{ $s->id }}">
                            @if($s->unsubscribed_at)<button class="pp-btn pp-btn-ghost pp-btn-sm" name="action" value="resubscribe">Resubscribe</button>
                            @else<button class="pp-btn pp-btn-ghost pp-btn-sm" name="action" value="unsubscribe">Unsubscribe</button>@endif
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="pp-muted">No subscribers yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $subscribers->links('pagination::bootstrap-5') }}
    <form method="POST" action="{{ route('platform.hub.subscribers.action') }}" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:1rem;align-items:end">
        @csrf<input type="hidden" name="action" value="add">
        <div class="pp-field" style="margin:0;flex:1 1 220px"><label for="sub_email">Add someone</label><input class="pp-input" type="email" id="sub_email" name="email" required placeholder="email@example.com"></div>
        <div class="pp-field" style="margin:0;flex:1 1 180px"><label for="sub_name">Name</label><input class="pp-input" id="sub_name" name="name" maxlength="120"></div>
        <button class="pp-btn pp-btn-primary">Add</button>
    </form>
</section>
@endsection
