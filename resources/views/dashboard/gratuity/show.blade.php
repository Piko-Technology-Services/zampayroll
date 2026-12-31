@extends('layouts.app')

@section('title', 'Gratuity · ' . $employee->full_name . ' · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-requests.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $s = $summary;
@endphp

@section('content')
<div class="pr pp rq">
    <div class="pr-head">
        <div>
            <h1>{{ $employee->full_name }} — gratuity</h1>
            <p>{{ $employee->employee_id }} · contract {{ $employee->contract_start?->format('j M Y') ?? '?' }} – {{ $employee->contract_end?->format('j M Y') ?? 'no end date' }}</p>
        </div>
        <div class="pr-head-actions">
            <a href="{{ route('gratuity.index') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-arrow-left"></i> Register</a>
            <a href="{{ route('employees.show', $employee) }}" class="pp-btn pp-btn-ghost"><i class="bi bi-person"></i> Profile</a>
            @if($openExit)
                <a href="{{ route('exits.show', $openExit) }}" class="pp-btn pp-btn-primary"><i class="bi bi-box-arrow-right"></i> Open exit</a>
            @elseif(strtolower((string) $employee->employment_status) === 'active')
                <a href="{{ route('exits.create', ['employee' => $employee->id, 'reason' => 'contract_end']) }}" class="pp-btn pp-btn-primary"><i class="bi bi-box-arrow-right"></i> Close out or renew</a>
            @endif
        </div>
    </div>

    @unless($s['eligible'])
        <div class="ex-warn"><i class="bi bi-info-circle"></i> {{ $employee->first_name }}'s employment type doesn't earn gratuity under your settings, so nothing new is recorded.</div>
    @endunless

    <div class="rq-kpis">
        <div class="rq-kpi main"><span>Recorded, not paid</span><b>{{ $k($s['accrued']) }}</b><small style="color:rgba(255,255,255,.7)">{{ $s['months_recorded'] }} month(s)</small></div>
        <div class="rq-kpi"><span>Months not recorded</span><b>{{ $s['months_missing'] }}</b><small>≈ {{ $k($s['estimate_missing']) }}</small></div>
        <div class="rq-kpi"><span>Per month</span><b>{{ $k($s['monthly']) }}</b><small>{{ rtrim(rtrim(number_format($s['rate'], 2), '0'), '.') }}% of {{ $k($employee->salary) }}</small></div>
        <div class="rq-kpi"><span>Projected at contract end</span><b>{{ $k($s['projected_total']) }}</b></div>
    </div>

    <div class="ex-grid">
        <section class="pr-card">
            <div class="pr-card-head"><h2>History</h2></div>
            <div class="ex-wrap"><table class="ex-table">
                <thead><tr><th>Month</th><th>From</th><th class="num">Basic</th><th class="num">Gratuity</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @forelse($accruals as $a)
                    <tr>
                        <td>{{ \Carbon\Carbon::createFromFormat('Y-m', $a->period)->format('M Y') }}{{ $a->source === 'opening' ? ' and before' : '' }}</td>
                        <td>{{ $a->sourceLabel() }}@if($a->note)<div class="muted">{{ $a->note }}</div>@endif</td>
                        <td class="num">{{ (float) $a->basic_pay > 0 ? $k($a->basic_pay) : '—' }}</td>
                        <td class="num"><b>{{ $k($a->amount) }}</b></td>
                        <td>@if($a->status === 'paid')<span class="rq-pill approved">Paid</span>@if($a->exitCase)<div class="muted"><a href="{{ route('exits.show', $a->exitCase) }}">{{ $a->paid_at?->format('j M Y') }}</a></div>@endif @else<span class="rq-pill pending">Owed</span>@endif</td>
                        <td class="num">
                            @if($a->status === 'accrued' && $a->source !== 'payroll')
                                <form method="POST" action="{{ route('gratuity.accruals.destroy', $a) }}" onsubmit="return confirm('Remove this entry?')">@csrf @method('DELETE')<button class="pp-btn pp-btn-sm pp-btn-ghost" title="Remove"><i class="bi bi-trash"></i></button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="rq-empty"><i class="bi bi-piggy-bank"></i>Nothing recorded yet. It starts with the next approved payroll.</div></td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>

        <aside>
            <form class="pr-card" method="POST" action="{{ route('gratuity.opening', $employee) }}">
                @csrf
                <h2 style="font-size:1.05rem;margin-bottom:.4rem">Add an opening balance</h2>
                <div class="ex-note" style="margin-bottom:.8rem">Gratuity earned on this contract before you used ZamPayroll, from your old payroll records. It covers every month up to the month you choose.</div>
                <div class="pp-field"><label>Amount (K)</label><input class="pp-input" type="number" step="0.01" min="0.01" name="amount" required></div>
                <div class="pp-field"><label>Up to and including</label><input class="pp-input" type="month" name="as_of" required value="{{ now()->subMonthNoOverflow()->format('Y-m') }}"></div>
                <div class="pp-field"><label>Note <small>(optional)</small></label><input class="pp-input" name="note" maxlength="255" placeholder="e.g. From Pastel, Jan 2025 – Aug 2026"></div>
                <button class="pp-btn pp-btn-primary" style="width:100%"><i class="bi bi-plus-lg"></i> Add opening balance</button>
            </form>
            <form class="pr-card" method="POST" action="{{ route('gratuity.rebuild', $employee) }}">
                @csrf
                <h2 style="font-size:1.05rem;margin-bottom:.4rem">Rebuild from past payslips</h2>
                <div class="ex-note" style="margin-bottom:.8rem">Adds gratuity for approved ZamPayroll payslips on this contract that don't have it yet (for example, payrolls approved before gratuity tracking was switched on).</div>
                <button class="pp-btn pp-btn-ghost" style="width:100%"><i class="bi bi-arrow-repeat"></i> Rebuild</button>
            </form>
        </aside>
    </div>
</div>
@endsection
