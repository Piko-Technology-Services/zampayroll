@extends('platform.layout')
@section('title', 'Statutory rates · ZamPayroll admin')
@section('content')
<div class="pr-head">
    <div>
        <h1>Statutory rates</h1>
        <p>PAYE, NAPSA, NHIMA, SDL and how gratuity and severance are taxed. Every company's payroll uses the latest <b>active</b> set on or before the pay month. Clients see these rates but cannot change them.</p>
    </div>
    <a class="pp-btn pp-btn-primary" href="{{ route('platform.statutory.create') }}"><i class="bi bi-plus-lg"></i> New rate set</a>
</div>

@if($current)
    <div class="pl-alert ok"><i class="bi bi-check-circle"></i> In use for {{ now()->format('F Y') }}: <b>{{ $current->label }}</b> (from {{ $current->effective_from->format('j M Y') }})</div>
@else
    <div class="pl-alert bad"><i class="bi bi-exclamation-triangle"></i> No active rate set covers {{ now()->format('F Y') }}. Payroll is using the built-in 2026 rates.</div>
@endif

@forelse($sets as $set)
    <section class="pr-card" style="margin-top:1rem">
        <div class="pr-card-head" style="display:flex;flex-wrap:wrap;align-items:center;gap:.6rem">
            <h2 style="font-size:1.1rem;margin:0">{{ $set->label }}</h2>
            <span class="pp-muted">from {{ $set->effective_from->format('j F Y') }}</span>
            @if($set->isActive())
                <span style="background:#E5F3EC;color:#0F5C38;border-radius:999px;padding:.15rem .6rem;font-size:.75rem;font-weight:700">Active</span>
            @else
                <span style="background:#FFF6EC;color:#8A4A12;border-radius:999px;padding:.15rem .6rem;font-size:.75rem;font-weight:700">Draft · not used</span>
            @endif
            <span style="margin-left:auto;display:flex;gap:.5rem">
                <a class="pp-btn" href="{{ route('platform.statutory.create', ['copy' => $set->id]) }}"><i class="bi bi-files"></i> Copy</a>
                <a class="pp-btn" href="{{ route('platform.statutory.edit', $set) }}"><i class="bi bi-pencil"></i> Edit</a>
            </span>
        </div>
        <ul style="margin:.6rem 0 0;padding-left:1.1rem;line-height:1.6">
            @foreach($summaries[$set->id] as $line)<li>{{ $line }}</li>@endforeach
        </ul>
        @if($set->notes)
            <p class="pp-muted" style="white-space:pre-line;margin:.6rem 0 0;font-size:.85rem">{{ $set->notes }}</p>
        @endif
    </section>
@empty
    <section class="pr-card" style="margin-top:1rem"><p>No rate sets yet. Run <code>php artisan migrate</code> to add the 2026 and draft 2027 sets.</p></section>
@endforelse
@endsection
