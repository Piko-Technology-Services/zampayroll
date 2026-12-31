@extends('layouts.app')

@section('title', 'Exits & final pay · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-requests.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $u = auth()->user();
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $tabs = ['open' => 'Open', 'paid' => 'Paid & closed', 'cancelled' => 'Cancelled', 'all' => 'All'];
@endphp

@section('content')
<div class="pr pp rq">
    <div class="pr-head">
        <div>
            <h1>Exits &amp; final pay</h1>
            <p>Work out what a leaver is owed — leave not taken, notice, gratuity, redundancy — approve it, and it is paid in the payroll for their last month.</p>
        </div>
        <div class="pr-head-actions">
            <a href="{{ route('gratuity.index') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-piggy-bank"></i> Gratuity register</a>
            <a href="{{ route('exits.create') }}" class="pp-btn pp-btn-primary"><i class="bi bi-box-arrow-right"></i> Start an exit</a>
        </div>
    </div>

    <div class="rq-kpis">
        <div class="rq-kpi main"><span>Open exits</span><b>{{ $counts['open'] }}</b><small style="color:rgba(255,255,255,.7)">{{ $awaiting }} waiting for approval</small></div>
        <div class="rq-kpi"><span>Contracts ending in 90 days</span><b>{{ $ending->count() }}</b></div>
        <div class="rq-kpi"><span>Paid &amp; closed</span><b>{{ $counts['paid'] }}</b></div>
        <div class="rq-kpi"><span>Cancelled</span><b>{{ $counts['cancelled'] }}</b></div>
    </div>

    @if($ending->isNotEmpty())
        <section class="pr-card" style="margin-bottom:1rem">
            <div class="pr-card-head">
                <div><h2><i class="bi bi-hourglass-split" style="color:var(--zp-copper)"></i> Contracts ending soon</h2><div class="sub">Renew (pays the gratuity and keeps the person) or close out the contract.</div></div>
            </div>
            <div class="ex-wrap"><table class="ex-table">
                <thead><tr><th>Employee</th><th>Contract ends</th><th class="num">Gratuity recorded</th><th></th></tr></thead>
                <tbody>
                @foreach($ending as $e)
                    @php $g = app(\App\Services\Exits\GratuityService::class)->balance($e); @endphp
                    <tr>
                        <td><b>{{ $e->full_name }}</b><div class="muted">{{ $e->employee_id }}{{ $e->position ? ' · ' . $e->position : '' }}</div></td>
                        <td>{{ $e->contract_end->format('j M Y') }}<div class="muted">{{ $e->contract_end->isPast() ? 'ended ' : 'in ' }}{{ $e->contract_end->diffForHumans(null, ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]) }}</div></td>
                        <td class="num">{{ $g > 0 ? $k($g) : '—' }}</td>
                        <td class="num">
                            <a class="pp-btn pp-btn-sm pp-btn-ghost" href="{{ route('exits.create', ['employee' => $e->id, 'reason' => 'contract_renewal']) }}">Renew</a>
                            <a class="pp-btn pp-btn-sm pp-btn-primary" href="{{ route('exits.create', ['employee' => $e->id, 'reason' => 'contract_end']) }}">Close out</a>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @endif

    <div class="rq-bar">
        <nav class="rq-tabs">
            @foreach($tabs as $key => $label)
                <a href="{{ route('exits.index', ['status' => $key]) }}" class="rq-tab {{ $status === $key ? 'on' : '' }}">{{ $label }} @isset($counts[$key])<span class="n">{{ $counts[$key] }}</span>@endisset</a>
            @endforeach
        </nav>
    </div>

    <div class="rq-list">
        @forelse($cases as $case)
            @php $e = $case->employee; @endphp
            <article class="rq-item {{ $service->canApprove($u, $case) ? 'attn' : '' }}">
                <div class="rq-av">{{ $e?->initials }}</div>
                <div class="rq-main">
                    <div class="rq-who"><b>{{ $e?->full_name ?? 'Former employee' }}</b><small>{{ $e?->employee_id }}{{ $e?->department ? ' · ' . $e->department : '' }}</small><span class="rq-type">{{ $case->reasonLabel() }}</span></div>
                    <div class="rq-what">
                        <span><i class="bi bi-calendar-x"></i> last day {{ $case->last_working_day->format('j M Y') }}</span>
                        <span><i class="bi bi-cash"></i> <b>{{ $k($case->netBeforeTax()) }}</b> before tax</span>
                        <span><i class="bi bi-list-check"></i> checklist {{ $case->checklistDone() }}/{{ count($case->checklist ?? []) }}</span>
                    </div>
                    <div class="rq-trail">
                        @if($case->approved_at)<span><i class="bi bi-check2-circle"></i>Approved by {{ $case->approvedBy?->name }} · {{ $case->approved_at->format('j M') }}</span>@endif
                        @if($case->run)<span><i class="bi bi-play-circle"></i>{{ $case->run->displayName() }}</span>@endif
                    </div>
                </div>
                <div class="rq-side">
                    <span class="rq-pill {{ $case->status }}">{{ $case->statusLabel() }}</span>
                    <a class="pp-btn pp-btn-sm {{ $service->canApprove($u, $case) ? 'pp-btn-primary' : 'pp-btn-ghost' }}" href="{{ route('exits.show', $case) }}">{{ $service->canApprove($u, $case) ? 'Review & approve' : 'Open' }}</a>
                </div>
            </article>
        @empty
            <div class="rq-empty"><i class="bi bi-door-open"></i>{{ $status === 'open' ? 'Nobody is leaving right now.' : 'Nothing here.' }}</div>
        @endforelse
    </div>
    <div style="margin-top:1rem">{{ $cases->links() }}</div>
</div>
@endsection
