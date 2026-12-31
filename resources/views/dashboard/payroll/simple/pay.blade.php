@extends('layouts.app')

@section('title', 'Pay ' . $month->format('F') . ' · ZamPayroll')

@php $k = fn ($n) => 'K ' . number_format((float) $n, 2); @endphp

@section('content')
@include('dashboard.payroll.simple._styles')
<div class="zs">
    <div class="zs-top">
        @include('dashboard.payroll.simple._steps', ['step' => 1])
        @include('dashboard.payroll._mode-switch')
    </div>

    @if($errors->any())<div class="zs-bad" style="margin-bottom:14px">{{ $errors->first() }}</div>@endif

    <section class="zs-card zs-hero">
        <div style="font-size:.8rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#0F5C38">{{ $month->format('F Y') }}</div>
        <h1 style="margin-top:8px">Pay your team for {{ $month->format('F') }}</h1>

        <div class="zs-kpis" style="max-width:760px;margin:30px auto 0">
            <div class="zs-kpi"><small>Employees</small><b>{{ $preview['people'] }}</b></div>
            <div class="zs-kpi"><small>Agreed take-home</small><b>{{ $k($preview['expected_net']) }}</b></div>
            <div class="zs-kpi"><small>Last payroll</small><b>{{ $last ? $k($last->payrolls_sum_net_pay) : '—' }}</b>@if($last)<span class="hint">{{ $last->period_date?->format('F Y') }}</span>@endif</div>
        </div>

        @if($preview['people'] > 0)
            <form method="POST" action="{{ route('payroll.runs.store') }}" style="margin-top:30px">
                @csrf
                <input type="hidden" name="period" value="{{ $month->format('Y-m') }}">
                <input type="hidden" name="coverage" value="all">
                <input type="hidden" name="run_type" value="regular">
                <input type="hidden" name="include_overtime" value="1">
                <button class="zs-btn zs-btn-go" style="padding:16px 40px">Calculate payroll <i class="bi bi-arrow-right"></i></button>
            </form>
            <p class="zs-note" style="margin:14px 0 0">Includes approved overtime, leave and loan repayments. PAYE, NAPSA and NHIMA are worked out for you.</p>
        @else
            <p style="margin:26px 0 0">Add your employees first. <a href="{{ route('employees.index') }}">Go to Employees</a></p>
        @endif

        @if($preview['no_pay'] || $preview['no_bank'])
            <div class="zs-warn" style="max-width:640px;margin:22px auto 0;text-align:left">
                @if($preview['no_pay']){{ $preview['no_pay'] }} {{ str('person')->plural($preview['no_pay']) }} without agreed pay. @endif
                @if($preview['no_bank']){{ $preview['no_bank'] }} without a bank account. @endif
                <a href="{{ route('employees.index') }}">Fix in Employees</a>
            </div>
        @endif
    </section>

    @if($history->isNotEmpty())
        <section aria-label="Previous pay runs" style="margin-top:20px;display:flex;flex-wrap:wrap;align-items:center;gap:10px">
            <b>Previous</b>
            @foreach($history as $h)
                <a class="zs-chip" href="{{ route('payroll.runs.show', $h) }}">{{ $h->period_date?->format('F Y') }} · {{ $h->statusLabel() }}</a>
            @endforeach
        </section>
    @endif
</div>
@endsection
