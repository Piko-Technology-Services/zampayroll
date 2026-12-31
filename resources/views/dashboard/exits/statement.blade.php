@extends('layouts.app')

@section('title', 'Final settlement · ' . $case->employee->full_name)

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $e = $case->employee;
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $lines = collect($case->lines())->where('include', true);
    $items = $payroll?->items ?? collect();
    $code = fn ($c) => (float) $items->where('code', $c)->sum('amount');
@endphp

@section('content')
<div class="ex-print-bar pp">
    <a href="{{ route('exits.show', $case) }}" class="pp-btn pp-btn-ghost"><i class="bi bi-arrow-left"></i> Back</a>
    <button type="button" class="pp-btn pp-btn-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print or save as PDF</button>
</div>
<div class="ex-doc">
    <div class="head">
        <div>
            <h1>{{ $case->keeps_employment ? 'Contract completion — gratuity statement' : 'Final settlement statement' }}</h1>
            <div style="color:#555">{{ $company?->name }}@if($company?->address) · {{ $company->address }}@endif</div>
        </div>
        <div style="text-align:right;font-size:.82rem;color:#555">
            Ref EX-{{ str_pad((string) $case->id, 5, '0', STR_PAD_LEFT) }}<br>
            {{ $case->statusLabel() }}<br>
            Printed {{ now()->format('j M Y') }}
        </div>
    </div>

    <table class="ex-table" style="margin-bottom:1.2rem">
        <tr><td style="width:34%">Employee</td><td><b>{{ $e->full_name }}</b> · {{ $e->employee_id }}</td></tr>
        <tr><td>NRC · TPIN · NAPSA</td><td>{{ $e->nrc_no ?: '—' }} · {{ $e->tpin ?: '—' }} · {{ $e->ssn ?: '—' }}</td></tr>
        <tr><td>Position</td><td>{{ $e->position ?: '—' }}{{ $e->department ? ' · ' . $e->department : '' }}</td></tr>
        <tr><td>Service</td><td>{{ $e->contract_start?->format('j M Y') ?? '—' }} to {{ $case->last_working_day->format('j M Y') }}</td></tr>
        <tr><td>Reason</td><td>{{ $case->reasonLabel() }}</td></tr>
        @unless($case->keeps_employment)
            <tr><td>Notice</td><td>{{ $case->notice_given_on ? 'Given ' . $case->notice_given_on->format('j M Y') . ' · ' : '' }}{{ (int) $case->notice_days_served }} of {{ (int) $case->notice_days_required }} days served</td></tr>
        @endunless
    </table>

    <table class="ex-table">
        <thead><tr><th>Item</th><th>How it was worked out</th><th class="num">Amount</th></tr></thead>
        <tbody>
        @foreach($lines as $l)
            <tr><td><b>{{ $l['label'] }}</b></td><td class="muted">{{ $l['basis'] }}</td><td class="num">{{ $l['type'] === 'deduction' ? '− ' : '' }}{{ $k($l['amount']) }}</td></tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr><td colspan="2">Payments</td><td class="num">{{ $k($case->total_earnings) }}</td></tr>
            <tr><td colspan="2">Deductions</td><td class="num">− {{ $k($case->total_deductions) }}</td></tr>
            <tr><td colspan="2">Final pay items, before tax</td><td class="num">{{ $k($case->netBeforeTax()) }}</td></tr>
        </tfoot>
    </table>

    @if($payroll)
        <h3 style="font-size:1rem;margin:1.4rem 0 .5rem">Final payslip — {{ $case->run?->displayName() }}</h3>
        <table class="ex-table">
            <tr><td>Total earnings (salary and the items above)</td><td class="num">{{ $k($payroll->total_income) }}</td></tr>
            <tr><td>PAYE</td><td class="num">− {{ $k($code('D00')) }}</td></tr>
            <tr><td>NAPSA</td><td class="num">− {{ $k($code('D01')) }}</td></tr>
            <tr><td>NHIMA</td><td class="num">− {{ $k($code('D02')) }}</td></tr>
            <tr><td>Other deductions</td><td class="num">− {{ $k((float) $payroll->total_deductions - $code('D00') - $code('D01') - $code('D02')) }}</td></tr>
            <tr><td><b>Net pay</b></td><td class="num"><b>{{ $k($payroll->net_pay) }}</b></td></tr>
        </table>
    @else
        <p class="ex-note" style="margin-top:1rem">Tax (PAYE, NAPSA, NHIMA) is calculated when this is included in the {{ $case->last_working_day->format('F Y') }} payroll.</p>
    @endif

    <p class="ex-note" style="margin-top:1.2rem">Gratuity and severance follow section 54 of the Employment Code Act, 2019 and the employee's contract. Leave pay is for leave days earned and not taken.</p>

    <div class="sig">
        <div>Prepared by<br><b style="color:#1b1f1d">{{ $case->createdBy?->name }}</b> · {{ $case->created_at->format('j M Y') }}</div>
        <div>Approved by<br><b style="color:#1b1f1d">{{ $case->approvedBy?->name ?? '…………………………' }}</b>{{ $case->approved_at ? ' · ' . $case->approved_at->format('j M Y') : '' }}</div>
        <div>Received by the employee<br><b style="color:#1b1f1d">{{ $e->full_name }}</b> · date ……………</div>
    </div>
</div>
@endsection
