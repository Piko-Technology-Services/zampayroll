@once
<style>
    .hub-tabs{display:flex;flex-wrap:wrap;gap:2px;border-bottom:1px solid #DCE5DE;margin:0 0 1rem}
    .hub-tabs a{padding:.7rem 1rem;font-weight:600;font-size:.92rem;color:#45524A;text-decoration:none;border-bottom:3px solid transparent;margin-bottom:-1px}
    .hub-tabs a.on{color:#0A3B22;font-weight:700;border-bottom-color:#0A3B22}
    .hub-tabs em{font-style:normal;background:#EF7D00;color:#15201A;border-radius:999px;padding:0 .45rem;font-size:.72rem;font-weight:800;margin-left:.25rem}
    .hub-tag{display:inline-block;font-size:.75rem;font-weight:700;padding:.15rem .55rem;border-radius:999px;background:#EEF1EF;color:#45524A}
    .hub-tag.published{background:#E5F3EC;color:#0A3B22}.hub-tag.scheduled{background:#E8EEF9;color:#1F3B73}.hub-tag.cancelled{background:#FDE3E1;color:#8A1C14}
    .hub-pin{font-size:.7rem;font-weight:800;color:#B54708;margin-left:.4rem}
    .hub-kinds{display:flex;flex-wrap:wrap;gap:.5rem}
    .hub-kinds label{display:flex;align-items:center;gap:.45rem;min-height:42px;padding:0 .85rem;border:1px solid #C9D3CC;border-radius:11px;font-weight:600;font-size:.9rem;cursor:pointer;background:#fff}
    .hub-kinds input:checked+span{color:#0A3B22}.hub-kinds label:has(input:checked){border:2px solid #0A3B22;background:#E5F3EC}
    .hub-two{display:flex;flex-wrap:wrap;gap:1.2rem;align-items:flex-start}.hub-two>.l{flex:999 1 560px;min-width:0;display:flex;flex-direction:column;gap:1rem}.hub-two>.r{flex:1 1 300px;min-width:0;display:flex;flex-direction:column;gap:1rem}
    .hub-files-admin{list-style:none;margin:.5rem 0 0;padding:0;display:flex;flex-direction:column;gap:.4rem}
    .hub-files-admin li{display:flex;flex-wrap:wrap;align-items:center;gap:.6rem;padding:.55rem .75rem;border:1px solid #DCE5DE;border-radius:10px;font-size:.9rem}
    .hub-files-admin li>span{flex:1;min-width:0;color:#45524A;word-break:break-all}
    .hub-check{display:flex;gap:.55rem;align-items:flex-start;font-size:.92rem;margin:.35rem 0}.hub-check input{width:18px;height:18px;margin:.1rem 0 0;flex:none}
    .hub-note{font-size:.82rem;color:#5C6B62;margin:.3rem 0 0}
    .hub-warn{background:#FFF4E5;border:1px solid #F6D5A8;color:#7A3B00;border-radius:10px;padding:.6rem .8rem;font-size:.85rem}
    .hub-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.7rem;margin:.6rem 0}
    .hub-stats div{background:#fff;border:1px solid #DCE5DE;border-radius:12px;padding:.7rem .9rem}.hub-stats span{display:block;font-size:.72rem;font-weight:700;color:#5C6B62;letter-spacing:.04em;text-transform:uppercase}.hub-stats b{font-size:1.4rem}
    .hub-comment{display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-start}.hub-comment>div:first-child{flex:1 1 480px;min-width:0}
    .hub-comment p{margin:.4rem 0 0;white-space:pre-line}
    .hub-js [data-kind-show]:not(.show){display:none}
    .hub-progress{height:8px;border-radius:4px;background:#D3E6DA;overflow:hidden;margin-top:.5rem}.hub-progress span{display:block;height:100%;width:0;background:#00742D;transition:width .2s}
</style>
@endonce
<nav class="hub-tabs" aria-label="Partner hub">
    <a href="{{ route('platform.hub.materials') }}" class="{{ request()->routeIs('platform.hub.materials*') ? 'on' : '' }}">Materials · {{ $countMaterials }}</a>
    <a href="{{ route('platform.hub.events') }}" class="{{ request()->routeIs('platform.hub.events*') ? 'on' : '' }}">Events · {{ $countEvents }}</a>
    <a href="{{ route('platform.hub.comments') }}" class="{{ request()->routeIs('platform.hub.comments*') ? 'on' : '' }}">Comments @if($countPending)<em>{{ $countPending }}</em>@endif</a>
    <a href="{{ route('platform.hub.categories') }}" class="{{ request()->routeIs('platform.hub.categories*') ? 'on' : '' }}">Categories</a>
    <a href="{{ route('platform.hub.subscribers') }}" class="{{ request()->routeIs('platform.hub.subscribers*') ? 'on' : '' }}">Subscribers · {{ $countSubs }}</a>
</nav>
