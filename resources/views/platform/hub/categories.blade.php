@extends('platform.layout')
@section('title', 'Categories · Partner hub')
@section('content')
@include('platform.hub._head')
<section class="pr-card">
    <h2 style="font-size:1.05rem;margin:0 0 .3rem">Training categories</h2>
    <p class="pp-muted" style="margin:0 0 1rem;font-size:.88rem">Shown as filters on the training page, in this order (lower number first). Only categories with live items appear there.</p>
    <div class="pr-tablewrap">
        <table class="pr-table">
            <thead><tr><th>Name</th><th style="width:120px">Order</th><th style="text-align:right">Items</th><th></th></tr></thead>
            <tbody>
            @foreach($categories as $c)
                <tr>
                    <td><input class="pp-input" form="cat{{ $c->id }}" name="name" value="{{ $c->name }}" maxlength="80" aria-label="Name"></td>
                    <td><input class="pp-input" form="cat{{ $c->id }}" type="number" name="sort" value="{{ $c->sort }}" aria-label="Order"></td>
                    <td class="num">{{ $c->materials_count }}</td>
                    <td style="white-space:nowrap;text-align:right">
                        <form id="cat{{ $c->id }}" method="POST" action="{{ route('platform.hub.categories.update', $c) }}" style="display:inline">@csrf @method('PUT')<button class="pp-btn pp-btn-ghost pp-btn-sm">Save</button></form>
                        <form method="POST" action="{{ route('platform.hub.categories.destroy', $c) }}" style="display:inline" onsubmit="return confirm('Delete {{ addslashes($c->name) }}? Its {{ $c->materials_count }} items are kept, without a category.')">@csrf @method('DELETE')<button class="pp-btn pp-btn-ghost pp-btn-sm" style="color:var(--zp-red)">Delete</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <form method="POST" action="{{ route('platform.hub.categories.store') }}" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:1rem;align-items:end">
        @csrf
        <div class="pp-field" style="margin:0;flex:1 1 240px"><label for="newcat">New category</label><input class="pp-input" id="newcat" name="name" maxlength="80" required placeholder="e.g. Templates"></div>
        <button class="pp-btn pp-btn-primary"><i class="bi bi-plus-lg"></i> Add</button>
    </form>
</section>
@endsection
