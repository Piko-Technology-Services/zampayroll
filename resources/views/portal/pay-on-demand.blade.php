@extends('layouts.portal')
@section('title', 'Pay on demand')

@php
    $k = fn ($n) => 'K' . number_format((float) $n, 2);
    $items = $history->map(fn ($r) => [
        'title'     => $k($r->amount) . ' · ' . \Carbon\Carbon::createFromFormat('Y-m', $r->period)->format('F Y'),
        'detail'    => 'Asked ' . $r->created_at->format('d M Y')
            . ($r->disbursed_at ? ' · paid ' . $r->disbursed_at->format('d M') . ' by ' . (\App\Services\PayOnDemand\PayOnDemandService::METHODS[$r->disbursement_method] ?? $r->disbursement_method) : '')
            . ((float) $r->fee > 0 ? ' · fee ' . $k($r->fee) : ''),
        'status'    => $r->status,
        'label'     => $r->statusLabel(),
        'note'      => $r->review_comment,
        'canCancel' => in_array($r->status, ['pending', 'approved'], true),
        'cancelUrl' => route('portal.pay-on-demand.cancel', $r),
    ]);
    $pct = (int) round($a['fraction'] * 100);
@endphp

@push('styles')
<style>.pt-status.paid { background: #EEF3FF; color: #2E4C9A; } .pt-status.recovered { background: var(--zp-mist); color: var(--zp-ink-3); }</style>
@endpush

@section('content')
<div class="pt-page-head">
    <div>
        <h1>Pay on demand</h1>
        <p>Draw part of the pay you have already earned this month. It isn't a loan: no interest, and it simply comes off this month's payslip.</p>
    </div>
    <div class="pt-stat">Earned so far in {{ now()->format('F') }}<b>{{ $k($a['earned']) }}</b></div>
</div>

<div class="pt-grid">
    <div class="pt-card pt-span-5">
        <h3>How much can I draw?</h3>
        <div style="margin:.4rem 0 1rem">
            <div class="d-flex justify-content-between small text-muted"><span>{{ $pct }}% of the month worked</span><span>Limit {{ (int) $settings['max_percent'] }}% of earned pay</span></div>
            <div class="zp-setup-meter" style="width:100%;background:#EEF2EF;margin-top:.35rem"><span style="width:{{ $pct }}%"></span></div>
        </div>
        <table class="pt-table">
            <tr><td>Take-home pay earned so far</td><td class="money">{{ $k($a['earned']) }}</td></tr>
            <tr><td>You can draw up to {{ (int) $settings['max_percent'] }}%</td><td class="money">{{ $k($a['limit']) }}</td></tr>
            @if($a['outstanding'] > 0)<tr><td>Already asked for this month</td><td class="money">− {{ $k($a['outstanding']) }}</td></tr>@endif
            @if($a['fee'] > 0)<tr><td>Fee per request</td><td class="money">− {{ $k($a['fee']) }}</td></tr>@endif
            <tr><td><b>Available now</b></td><td class="money"><b>{{ $k($a['available']) }}</b></td></tr>
        </table>

        @if($a['open'])
            <form method="POST" action="{{ route('portal.pay-on-demand.store') }}" class="mt-3" novalidate>
                @csrf
                <div class="zp-field">
                    <label class="zp-label" for="amount">Amount (ZMW)</label>
                    <input class="zp-input @error('amount') is-invalid @enderror" type="number" step="0.01" min="{{ max(1, $a['min']) }}" max="{{ $a['available'] }}" name="amount" id="amount" value="{{ old('amount') }}" required placeholder="{{ number_format(min($a['available'], 500), 2, '.', '') }}">
                    <div class="zp-hint">Between {{ $k(max(1, $a['min'])) }} and {{ $k($a['available']) }}. {{ $a['requests_left'] }} request{{ $a['requests_left'] === 1 ? '' : 's' }} left this month.</div>
                    @error('amount')<div class="zp-error">{{ $message }}</div>@enderror
                </div>
                <div class="zp-field">
                    <label class="zp-label" for="payout_to">Pay it to <small>(mobile money number or bank account)</small></label>
                    <input class="zp-input" name="payout_to" id="payout_to" maxlength="120" value="{{ old('payout_to', $employee->primary_phone) }}">
                </div>
                <div class="zp-field">
                    <label class="zp-label" for="reason">What is it for? <small>(optional)</small></label>
                    <input class="zp-input" name="reason" id="reason" maxlength="500" value="{{ old('reason') }}">
                </div>
                <button class="zp-btn zp-btn-copper zp-btn-block" type="submit"><i class="bi bi-lightning-charge"></i> Request {{ $settings['auto_approve'] ? 'now' : 'for approval' }}</button>
                <div class="zp-hint mt-2">Requests close {{ $a['closes_on']?->format('j M') }}, {{ (int) $settings['cutoff_days'] }} day(s) before payday.</div>
            </form>
        @else
            <div class="pt-empty mt-3"><i class="bi bi-info-circle"></i>{{ $a['reason'] }}</div>
        @endif
    </div>

    <div class="pt-span-7" style="display:flex;flex-direction:column;gap:1.25rem">
        <div class="pt-card">
            <h3>How it works</h3>
            <ol class="small" style="padding-left:1.1rem;margin:0;line-height:1.7">
                <li>The longer into the month, the more you have earned — and the more you can draw.</li>
                <li>{{ $settings['auto_approve'] ? 'Requests within the limit are approved straight away.' : 'Your request is approved by payroll or HR.' }} Then the money is sent to you.</li>
                <li>On payday, what you drew{{ $a['fee'] > 0 ? ' (plus the fee)' : '' }} comes off your payslip as "Pay on demand". Nothing carries over to next month.</li>
            </ol>
        </div>
        <div class="pt-card">
            <h3>My requests</h3>
            @include('portal._request-list', ['items' => $items, 'icon' => 'bi-lightning-charge', 'empty' => 'No pay on demand requests yet.'])
        </div>
    </div>
</div>
@endsection
