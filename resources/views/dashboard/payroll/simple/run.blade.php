@extends('layouts.app')

@section('title', $run->displayName() . ' · ZamPayroll')

@php
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $n = fn ($v) => number_format((float) $v, 2);
    $month = $run->period_date?->format('F') ?? $run->displayName();
    $step = $run->isLocked() ? 3 : 2;
    $people = $rows->count();
    $gross = $sum('gross');
    $tax = $sum('tax');
    $net = $sum('net');
    $hasOther = $rows->sum(fn ($r) => abs($r['other'])) > 0.004;
    $hasOtherDed = $rows->sum(fn ($r) => abs($r['otherDed'])) > 0.004;
@endphp

@section('content')
@include('dashboard.payroll.simple._styles')
<div class="zs">
    <div class="zs-top">
        <a href="{{ route('payroll.runs.index', ['home' => 1]) }}" style="text-decoration:none;font-weight:600;margin-right:8px">‹ Payroll</a>
        @include('dashboard.payroll.simple._steps', ['step' => $step])
        @include('dashboard.payroll._mode-switch')
    </div>

    @if($errors->any())<div class="zs-bad" style="margin-bottom:14px">{{ $errors->first() }}</div>@endif

    {{-- ─────────────── 3 · DONE ─────────────── --}}
    @if($run->isLocked())
        <section class="zs-done">
            <span class="big" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
            <div style="flex:1;min-width:240px">
                <h1>{{ $month }} payroll {{ $run->status === \App\Models\PayrollRun::PAID ? 'paid' : 'approved' }}</h1>
                <p>{{ $people }} {{ str('person')->plural($people) }} · {{ $k($net) }} take-home · locked so nothing changes by accident</p>
            </div>
        </section>

        <div class="zs-actions" style="margin-top:18px">
            <div class="zs-action">
                <span class="ico" aria-hidden="true"><i class="bi bi-envelope"></i></span>
                <h2>Send payslips</h2>
                <p>Email each person their payslip. They can also see it in their portal.</p>
                <form method="POST" action="{{ route('payroll.email.bulk', $run) }}">@csrf
                    <button class="zs-btn zs-btn-go" style="width:100%">Send {{ $people }} {{ str('payslip')->plural($people) }}</button>
                </form>
                <a href="{{ route('payroll.runs.payslips.pdf', $run) }}" class="zs-note" style="text-align:center">Download all as PDF</a>
            </div>
            <div class="zs-action">
                <span class="ico" aria-hidden="true"><i class="bi bi-bank"></i></span>
                <h2>Pay the bank</h2>
                <p>Download the payment file for your bank, ready to upload.</p>
                <a class="zs-btn zs-btn-line" href="{{ route('payroll.reports.bank_payments.csv', $run) }}">Download bank file</a>
            </div>
            <div class="zs-action">
                <span class="ico" aria-hidden="true"><i class="bi bi-check2-circle"></i></span>
                <h2>{{ $run->status === \App\Models\PayrollRun::PAID ? 'Paid' : 'Mark as paid' }}</h2>
                <p>{{ $run->status === \App\Models\PayrollRun::PAID ? 'Marked as paid on ' . optional($run->paid_at)->format('j M Y') . '.' : 'Once the money has left your account, mark it so your records are complete.' }}</p>
                @if($run->status !== \App\Models\PayrollRun::PAID && $canPrepare)
                    <form method="POST" action="{{ route('payroll.runs.paid', $run) }}">@csrf
                        <button class="zs-btn zs-btn-line" style="width:100%">Mark as paid</button>
                    </form>
                @endif
            </div>
        </div>

        <section class="zs-card" style="margin-top:18px;display:flex;flex-wrap:wrap;align-items:center;gap:16px;padding:20px 24px">
            <div style="flex:1;min-width:240px">
                <b>Returns are ready</b>
                <div class="zs-note" style="font-size:.95rem">PAYE {{ $k($totals['paye']) }} · NAPSA {{ $k($totals['napsa'] + ($totals['employer_napsa'] ?? 0)) }} · NHIMA {{ $k($totals['nhima'] + ($totals['employer_nhima'] ?? 0)) }}@if(($totals['sdl'] ?? 0) > 0) · SDL {{ $k($totals['sdl']) }}@endif (employee and employer shares)</div>
            </div>
            <a href="{{ route('payroll.reports.index', ['run_id' => $run->id]) }}" style="font-weight:700">Open returns</a>
        </section>

    {{-- ─────────────── 2 · CHECK (or waiting for approval) ─────────────── --}}
    @else
        <div style="display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:12px">
            <div>
                <h1>Check {{ $month }} pay</h1>
                <p class="sub">{{ $people }} {{ str('person')->plural($people) }} · total take-home <b>{{ $k($net) }}</b></p>
            </div>
            @if($run->isEditable() && $canPrepare)
                <form method="POST" action="{{ route('payroll.runs.store') }}">@csrf
                    <input type="hidden" name="period" value="{{ $run->period }}">
                    <input type="hidden" name="run_id" value="{{ $run->id }}">
                    <input type="hidden" name="include_overtime" value="{{ $run->include_overtime ? 1 : 0 }}">
                    <input type="hidden" name="run_type" value="{{ $run->run_type ?? 'regular' }}">
                    <input type="hidden" name="coverage" value="{{ $run->coverageMode() }}">
                    @foreach(($run->scope['departments'] ?? []) as $d)<input type="hidden" name="departments[]" value="{{ $d }}">@endforeach
                    @foreach(($run->scope['employees'] ?? []) as $e)<input type="hidden" name="employees[]" value="{{ $e }}">@endforeach
                    <button class="zs-btn zs-btn-line zs-btn-sm"><i class="bi bi-arrow-repeat"></i> Recalculate</button>
                </form>
            @endif
        </div>

        <div class="zs-kpis" style="margin-top:18px">
            <div class="zs-kpi zs-kpi-out"><small>Gross pay</small><b>{{ $k($gross) }}</b></div>
            <div class="zs-kpi zs-kpi-out"><small>Tax and contributions</small><b>{{ $k($tax) }}</b><span class="hint">PAYE, NAPSA, NHIMA</span></div>
            <div class="zs-kpi zs-kpi-out"><small>Take-home pay</small><b style="color:#0F5C38">{{ $k($net) }}</b></div>
            <div class="zs-kpi zs-kpi-out"><small>Cost to company</small><b>{{ $k($gross + $employerCost) }}</b><span class="hint">incl. employer NAPSA, NHIMA and SDL</span></div>
        </div>

        @if($run->isInReview())
            <div class="zs-warn" style="margin-top:16px">
                Waiting for approval{{ $waitingFor ? ' by ' . $waitingFor : '' }}.
                @if(! $canApprove && $whyNot) <span class="zs-note">{{ $whyNot }}</span>@endif
            </div>
        @endif

        @if($attention->isNotEmpty())
            <section class="zs-attn" aria-label="Needs attention" style="margin-top:16px">
                @foreach($attention->take(8) as $a)
                    <div class="zs-attn-row">
                        <i class="bi {{ $a['icon'] }} ic" aria-hidden="true"></i>
                        <span class="tx"><b>{{ $a['name'] ?? '' }}</b>{{ ! empty($a['name']) ? ' · ' : '' }}{{ $a['title'] }}@if(! empty($a['detail']))<span class="zs-note"> — {{ $a['detail'] }}</span>@endif</span>
                        @if(! empty($a['employee_id']))
                            <a class="zs-btn zs-btn-line zs-btn-sm" href="{{ route('employees.show', $a['employee_id']) }}">Open</a>
                        @endif
                    </div>
                @endforeach
                @if($attention->count() > 8)<div class="zs-attn-row zs-note">and {{ $attention->count() - 8 }} more. Switch to Advanced to see them all.</div>@endif
            </section>
        @endif

        <div class="zs-table-wrap" style="margin-top:16px">
            <table class="zs-table">
                <thead><tr>
                    <th scope="col">Employee</th><th scope="col">Basic</th><th scope="col">Housing</th><th scope="col">Transport</th><th scope="col">Lunch</th>
                    @if($hasOther)<th scope="col">Other pay</th>@endif
                    <th scope="col">Gross</th><th scope="col">Tax &amp; contributions</th>
                    @if($hasOtherDed)<th scope="col">Other deductions</th>@endif
                    <th scope="col" class="net">Take-home</th><th scope="col">Status</th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr>
                        <td class="who"><b>{{ $r['name'] }}</b>@if($r['role'])<small>{{ $r['role'] }}</small>@endif</td>
                        <td>{{ $n($r['basic']) }}</td><td>{{ $n($r['housing']) }}</td><td>{{ $n($r['transport']) }}</td><td>{{ $n($r['lunch']) }}</td>
                        @if($hasOther)<td>{{ $n($r['other']) }}</td>@endif
                        <td><b>{{ $n($r['gross']) }}</b></td>
                        <td style="color:#9B2C24">− {{ $n($r['tax']) }}</td>
                        @if($hasOtherDed)<td style="color:#9B2C24">− {{ $n($r['otherDed']) }}</td>@endif
                        <td class="net">{{ $n($r['net']) }}</td>
                        <td>
                            @if($r['status'] === 'ok')<span class="zs-ok"><i class="bi bi-check-lg"></i> Ready</span>
                            @else<span class="zs-check"><i class="bi bi-exclamation-triangle"></i> {{ $r['status'] === 'fix' ? 'Fix' : 'Check' }}</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr>
                    <td>Total</td><td>{{ $n($sum('basic')) }}</td><td>{{ $n($sum('housing')) }}</td><td>{{ $n($sum('transport')) }}</td><td>{{ $n($sum('lunch')) }}</td>
                    @if($hasOther)<td>{{ $n($sum('other')) }}</td>@endif
                    <td>{{ $n($gross) }}</td><td>− {{ $n($tax) }}</td>
                    @if($hasOtherDed)<td>− {{ $n($sum('otherDed')) }}</td>@endif
                    <td class="net">{{ $n($net) }}</td><td></td>
                </tr></tfoot>
            </table>
        </div>
        <p class="zs-note" style="margin:8px 0 0">Tax &amp; contributions = PAYE + NAPSA + NHIMA. The split between basic and allowances follows your <a href="{{ route('payroll.rules.structure') }}">pay structure</a>.</p>

        <div class="zs-foot" style="margin-top:20px">
            @if($run->isEditable() && $canPrepare)
                <form method="POST" action="{{ $canOneStep ? route('payroll.runs.approveAndLock', $run) : route('payroll.runs.submit', $run) }}" style="display:flex;flex-wrap:wrap;align-items:center;gap:14px;justify-content:flex-end">
                    @csrf
                    @if($fixes > 0)
                        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="acknowledged" value="1" required> I've looked at the {{ $fixes }} {{ str('item')->plural($fixes) }} to fix</label>
                    @endif
                    <button class="zs-btn zs-btn-go">{{ $canOneStep ? 'Approve & pay ' . $k($net) : 'Submit for approval' }}</button>
                </form>
            @elseif($canApprove)
                <form method="POST" action="{{ route('payroll.runs.approve', $run) }}">@csrf
                    <button class="zs-btn zs-btn-go">Approve {{ $k($net) }}</button>
                </form>
            @endif
        </div>
    @endif
</div>
@endsection
