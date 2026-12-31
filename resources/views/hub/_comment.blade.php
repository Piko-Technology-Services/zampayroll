<li class="hub-c {{ $c->is_team ? 'team' : '' }}">
    <div class="hub-c-head">
        <span class="hub-c-av" aria-hidden="true">{{ $c->is_team ? 'ZP' : $c->initials() }}</span>
        <b>{{ $c->name }}</b>
        @if($c->is_team)<span class="hub-c-team">ZAMPAYROLL TEAM</span>@endif
        <small>{{ $c->created_at->diffForHumans() }}</small>
    </div>
    <p>{{ $c->body }}</p>
</li>
