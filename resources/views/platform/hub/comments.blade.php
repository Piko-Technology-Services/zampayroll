@extends('platform.layout')
@section('title', 'Comments · Partner hub')
@section('content')
@include('platform.hub._head')
<form class="pl-filter" method="GET">
    @foreach(['pending' => 'Waiting', 'approved' => 'Approved', 'hidden' => 'Hidden'] as $v => $l)
        <a href="{{ route('platform.hub.comments', ['status' => $v]) }}" class="{{ $status === $v ? 'on' : '' }}">{{ $l }}</a>
    @endforeach
</form>
<p class="pp-muted" style="font-size:.88rem;margin:0 0 .8rem">New comments wait here until you approve them. Replies you post show with a ZamPayroll team badge.</p>

@forelse($comments as $c)
    <section class="pr-card hub-comment" style="margin-bottom:.8rem">
        <div>
            <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;font-size:.88rem">
                <b style="font-size:.95rem">{{ $c->name }}</b>
                @if($c->is_team)<span class="hub-tag published">TEAM</span>@endif
                <span class="pp-muted">{{ $c->email }}</span>
                <span class="pp-muted">· {{ $c->created_at->diffForHumans() }}</span>
                @if($c->hasLink())<span class="hub-tag cancelled">HAS A LINK</span>@endif
            </div>
            @if($c->parent)<p class="pp-muted" style="font-size:.85rem">Reply to {{ $c->parent->name }}: “{{ \Illuminate\Support\Str::limit($c->parent->body, 90) }}”</p>@endif
            <p>{{ $c->body }}</p>
            <p class="pp-muted" style="font-size:.85rem">On <a href="{{ route('hub.material', $c->material) }}#comments" target="_blank">{{ $c->material->title }}</a></p>
            @if(! $c->is_team)
                <details style="margin-top:.5rem">
                    <summary style="cursor:pointer;font-weight:600;font-size:.9rem">{{ $status === 'pending' ? 'Approve and reply' : 'Reply' }}</summary>
                    <form method="POST" action="{{ route('platform.hub.comments.action', $c) }}" style="margin-top:.5rem">
                        @csrf<input type="hidden" name="action" value="reply">
                        <textarea class="pp-input" name="reply" rows="3" maxlength="2000" required aria-label="Your reply"></textarea>
                        <button class="pp-btn pp-btn-primary pp-btn-sm" style="margin-top:.4rem">Post reply</button>
                    </form>
                </details>
            @endif
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:.4rem">
            @if($status !== 'approved')
                <form method="POST" action="{{ route('platform.hub.comments.action', $c) }}">@csrf<input type="hidden" name="action" value="approve"><button class="pp-btn pp-btn-primary pp-btn-sm">Approve</button></form>
            @endif
            @if($status !== 'hidden')
                <form method="POST" action="{{ route('platform.hub.comments.action', $c) }}">@csrf<input type="hidden" name="action" value="hide"><button class="pp-btn pp-btn-ghost pp-btn-sm">Hide</button></form>
            @endif
            <form method="POST" action="{{ route('platform.hub.comments.action', $c) }}" onsubmit="return confirm('Delete this comment?')">@csrf<input type="hidden" name="action" value="delete"><button class="pp-btn pp-btn-ghost pp-btn-sm" style="color:var(--zp-red)">Delete</button></form>
        </div>
    </section>
@empty
    <section class="pr-card"><p class="pp-muted" style="margin:0">{{ $status === 'pending' ? 'No comments waiting. You\'re up to date.' : 'None.' }}</p></section>
@endforelse
{{ $comments->links('pagination::bootstrap-5') }}
@endsection
