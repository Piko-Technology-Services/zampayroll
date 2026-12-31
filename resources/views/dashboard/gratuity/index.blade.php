@extends('layouts.app')

@section('title', 'Gratuity · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-requests.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $u = auth()->user();
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $canSettings = $u->hasPermission('payroll.rules') || \App\Support\TeamScope::isHr($u);
@endphp

@section('content')
<div class="pr pp rq">
    <div class="pr-head">
        <div>
            <h1>Gratuity</h1>
            <p>Gratuity on fixed-term contracts is recorded every time a payroll is approved ({{ rtrim(rtrim(number_format($settings['rate'], 2), '0'), '.') }}% of basic pay), so you always know what you owe.</p>
        </div>
        <div class="pr-head-actions">
            <a href="{{ route('gratuity.export') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-download"></i> Export CSV</a>
            <a href="{{ route('exits.index') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-box-arrow-right"></i> Exits</a>
        </div>
    </div>

    @unless($settings['enabled'])
        <div class="ex-warn"><i class="bi bi-pause-circle"></i> Gratuity tracking is switched off. Switch it on below to start recording it with each approved payroll.</div>
    @endunless

    <div class="rq-kpis">
        <div class="rq-kpi main"><span>Owed now (recorded)</span><b>{{ $k($totals['accrued']) }}</b><small style="color:rgba(255,255,255,.7)">{{ $rows->count() }} contract(s)</small></div>
        <div class="rq-kpi"><span>Months not recorded (estimate)</span><b>{{ $k($totals['missing']) }}</b></div>
        <div class="rq-kpi"><span>Added each month</span><b>{{ $k($totals['monthly']) }}</b></div>
        <div class="rq-kpi"><span>Projected at contract ends</span><b>{{ $k($totals['projected']) }}</b><small>{{ $k($paidThisYear) }} paid this year</small></div>
    </div>

    <section class="pr-card">
        <div class="pr-card-head"><div><h2>Gratuity register</h2><div class="sub">People on the employment types below who are active today.</div></div></div>
        <div class="ex-wrap"><table class="ex-table">
            <thead><tr><th>Employee</th><th>Contract</th><th class="num">Recorded</th><th class="num">Not recorded</th><th class="num">Per month</th><th class="num">Projected at end</th><th></th></tr></thead>
            <tbody>
            @forelse($rows as $r)
                @php $e = $r['employee']; $s = $r['s']; $soon = $e->contract_end && $e->contract_end->lte(now()->addDays(90)); @endphp
                <tr>
                    <td><a href="{{ route('gratuity.show', $e) }}"><b>{{ $e->full_name }}</b></a><div class="muted">{{ $e->employee_id }}{{ $e->position ? ' · ' . $e->position : '' }}</div></td>
                    <td>{{ $e->contract_start?->format('M Y') ?? '?' }} – {{ $e->contract_end?->format('M Y') ?? 'open' }}
                        @if($soon)<div class="muted" style="color:var(--zp-copper)"><i class="bi bi-hourglass-split"></i> ends {{ $e->contract_end->format('j M') }}</div>@endif</td>
                    <td class="num">{{ $k($s['accrued']) }}<div class="muted">{{ $s['months_recorded'] }} month(s)</div></td>
                    <td class="num">@if($s['months_missing'])<span style="color:var(--zp-copper)">{{ $s['months_missing'] }} mo · ≈ {{ $k($s['estimate_missing']) }}</span>@else — @endif</td>
                    <td class="num">{{ $k($s['monthly']) }}</td>
                    <td class="num"><b>{{ $k($s['projected_total']) }}</b>@if($s['months_left'])<div class="muted">{{ $s['months_left'] }} month(s) left</div>@endif</td>
                    <td class="num">@if($soon)<a class="pp-btn pp-btn-sm pp-btn-primary" href="{{ route('exits.create', ['employee' => $e->id, 'reason' => 'contract_end']) }}">Close out</a>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7"><div class="rq-empty"><i class="bi bi-piggy-bank"></i>Nobody on a fixed-term contract yet. Set the employment type to “Contract” on an employee's profile.</div></td></tr>
            @endforelse
            </tbody>
        </table></div>
        <div class="ex-note" style="margin-top:.6rem">“Not recorded” are months of a contract with no approved payslip in ZamPayroll (usually before you started using it). Open the person and add an opening balance from your old records, or rebuild from past payslips.</div>
    </section>

    @if($canSettings)
        <form class="pr-card" method="POST" action="{{ route('gratuity.settings') }}">
            @csrf
            <div class="pr-card-head"><div><h2>Settings</h2><div class="sub">Changes apply to payrolls approved from now on.</div></div></div>
            <div class="ex-form">
                <label class="ex-switch full"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])><span>Record gratuity when a payroll is approved</span></label>
                <div class="pp-field"><label>Rate (% of basic pay)</label><input class="pp-input" type="number" step="0.01" min="25" max="100" name="rate" value="{{ $settings['rate'] }}"><div class="ex-note">The Employment Code Act sets at least 25%. Some contracts pay more.</div></div>
                <div class="pp-field"><label>Employment types that earn gratuity</label>
                    <div style="display:flex;flex-wrap:wrap;gap:.6rem;margin-top:.3rem">
                        @foreach($natures as $key => $label)
                            @continue($key === 'BOARD')
                            <label class="ex-switch"><input type="checkbox" name="natures[]" value="{{ $key }}" @checked(in_array($key, $settings['natures'], true))><span>{{ $label }}</span></label>
                        @endforeach
                    </div></div>
            </div>
            <div style="display:flex;justify-content:flex-end;margin-top:1rem"><button class="pp-btn pp-btn-primary"><i class="bi bi-save"></i> Save settings</button></div>
        </form>
    @endif
</div>
@endsection
