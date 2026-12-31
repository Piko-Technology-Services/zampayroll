@extends('layouts.app')

@section('title', 'Pay on demand · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-requests.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $u = auth()->user();
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $tabs = ['pending' => 'Waiting', 'approved' => 'To pay out', 'paid' => 'Paid', 'recovered' => 'Recovered', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'all' => 'All'];
    $methods = \App\Services\PayOnDemand\PayOnDemandService::METHODS;
@endphp

@section('content')
<div class="pr pp rq">
    <div class="pr-head">
        <div>
            <h1>Pay on demand</h1>
            <p>Employees draw part of the pay they have <b>already earned</b> this month. It is not a loan — it comes off that month's payslip automatically.</p>
        </div>
        <div class="pr-head-actions">
            <a href="{{ route('loan.dashboard') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-cash-coin"></i> Loans</a>
            @if($u->hasPermission('loans.manage'))<button type="button" class="pp-btn pp-btn-primary" data-rq-open="podSettings"><i class="bi bi-sliders"></i> Settings</button>@endif
        </div>
    </div>

    @unless($settings['enabled'])
        <div class="ex-warn"><i class="bi bi-pause-circle"></i> Pay on demand is switched off, so employees don't see it in their portal. @if($u->hasPermission('loans.manage'))<a href="#" data-rq-open="podSettings">Switch it on</a> and set your limits.@endif</div>
    @else
        <div class="ex-ok"><i class="bi bi-lightning-charge"></i> On: up to <b>{{ (int) $settings['max_percent'] }}%</b> of take-home pay earned so far · from {{ $k($settings['min_amount']) }} · {{ $settings['max_requests'] }} request(s) a month · closes {{ $settings['cutoff_days'] }} day(s) before payday{{ $settings['fee'] > 0 ? ' · fee ' . $k($settings['fee']) : '' }}{{ $settings['auto_approve'] ? ' · approved automatically within the limit' : '' }}.</div>
    @endunless

    <div class="rq-kpis">
        <div class="rq-kpi main"><span>Waiting for approval</span><b>{{ $counts['pending'] ?? 0 }}</b></div>
        <div class="rq-kpi"><span>Approved, to pay out</span><b>{{ $k($totals['awaiting']) }}</b></div>
        <div class="rq-kpi"><span>Paid, to recover in payroll</span><b>{{ $k($totals['to_recover']) }}</b></div>
        <div class="rq-kpi"><span>Drawn in {{ now()->format('F') }}</span><b>{{ $k($totals['this_month']) }}</b><small>{{ $totals['people'] }} people</small></div>
    </div>

    <div class="rq-bar">
        <nav class="rq-tabs">
            @foreach($tabs as $key => $label)
                <a href="{{ route('pay-on-demand.index', array_filter(['status' => $key, 'q' => request('q')])) }}" class="rq-tab {{ $status === $key ? 'on' : '' }}">{{ $label }} @isset($counts[$key])<span class="n">{{ $counts[$key] }}</span>@endisset</a>
            @endforeach
        </nav>
        <form class="rq-filters" method="GET"><input type="hidden" name="status" value="{{ $status }}"><input class="pp-input" type="search" name="q" value="{{ request('q') }}" placeholder="Search a name or number"></form>
    </div>

    <div class="rq-list">
        @forelse($list as $adv)
            @php $emp = $adv->employee; $decide = $service->canDecide($u, $adv); $pay = $service->canDisburse($u, $adv); @endphp
            <article class="rq-item {{ $decide || $pay ? 'attn' : '' }}">
                <div class="rq-av">{{ $emp?->initials }}</div>
                <div class="rq-main">
                    <div class="rq-who"><b>{{ $emp?->full_name ?? 'Former employee' }}</b><small>{{ $emp?->employee_id }}{{ $emp?->department ? ' · ' . $emp->department : '' }}</small>@if($adv->auto_approved)<span class="rq-type">approved automatically</span>@endif</div>
                    <div class="rq-what">
                        <span><i class="bi bi-lightning-charge"></i> <b>{{ $k($adv->amount) }}</b>{{ (float) $adv->fee > 0 ? ' + ' . $k($adv->fee) . ' fee' : '' }}</span>
                        <span><i class="bi bi-graph-up"></i> earned {{ $k($adv->earned_at_request) }} so far · could draw {{ $k($adv->available_at_request) }}</span>
                        <span><i class="bi bi-calendar"></i> {{ \Carbon\Carbon::createFromFormat('Y-m', $adv->period)->format('F Y') }} pay</span>
                        @if($adv->payout_to)<span><i class="bi bi-phone"></i> {{ $adv->payout_to }}</span>@endif
                    </div>
                    @if($adv->reason)<div class="rq-note">“{{ $adv->reason }}”</div>@endif
                    <div class="rq-trail">
                        <span><i class="bi bi-send"></i>Asked {{ $adv->created_at->diffForHumans() }}</span>
                        @if($adv->reviewed_at && ! $adv->auto_approved)<span><i class="bi bi-check2-circle"></i>{{ ucfirst($adv->status === 'rejected' ? 'rejected' : 'approved') }} by {{ $adv->reviewedBy?->name }} · {{ $adv->reviewed_at->format('j M') }}</span>@endif
                        @if($adv->disbursed_at)<span><i class="bi bi-cash-stack"></i>Paid {{ $adv->disbursed_at->format('j M') }} by {{ $methods[$adv->disbursement_method] ?? $adv->disbursement_method }}{{ $adv->disbursement_reference ? ' · ' . $adv->disbursement_reference : '' }}</span>@endif
                        @if($adv->run)<span><i class="bi bi-play-circle"></i><a href="{{ route('payroll.runs.show', $adv->run) }}">{{ $adv->run->displayName() }}</a></span>@endif
                        @if($adv->review_comment)<span><i class="bi bi-chat-left-text"></i>{{ $adv->review_comment }}</span>@endif
                    </div>
                </div>
                <div class="rq-side">
                    <span class="rq-pill {{ $adv->status }}">{{ $adv->statusLabel() }}</span>
                    @if($decide)
                        <form method="POST" action="{{ route('pay-on-demand.approve', $adv) }}">@csrf<button class="pp-btn pp-btn-sm pp-btn-primary"><i class="bi bi-check-lg"></i> Approve</button></form>
                        <form method="POST" action="{{ route('pay-on-demand.reject', $adv) }}" class="rq-decide">@csrf
                            <input class="pp-input" type="text" name="comment" placeholder="Reason (optional)" style="width:150px"><button class="pp-btn pp-btn-sm rq-btn-no"><i class="bi bi-x-lg"></i> Reject</button></form>
                    @endif
                    @if($pay)
                        <button type="button" class="pp-btn pp-btn-sm pp-btn-primary" data-rq-open="pay{{ $adv->id }}"><i class="bi bi-cash-coin"></i> Record payout</button>
                        @push('modals')
                            <div class="rq-modal-bg" id="pay{{ $adv->id }}">
                                <form class="rq-modal" method="POST" action="{{ route('pay-on-demand.disburse', $adv) }}">
                                    @csrf
                                    <h2 class="zp-display">Record payout</h2>
                                    <div class="sub">{{ $emp?->full_name }} · {{ $k($adv->amount) }}{{ $adv->payout_to ? ' to ' . $adv->payout_to : '' }}. Only record this once the money has been sent.</div>
                                    <div class="rq-grid2">
                                        <div class="pp-field"><label>Date paid</label><input class="pp-input" type="date" name="date" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required></div>
                                        <div class="pp-field"><label>How</label><select class="pp-select" name="method" required>@foreach($methods as $m => $label)<option value="{{ $m }}">{{ $label }}</option>@endforeach</select></div>
                                    </div>
                                    <div class="pp-field"><label>Reference <small>(mobile money or bank reference)</small></label><input class="pp-input" name="reference" maxlength="120"></div>
                                    <div class="rq-modal-actions"><button type="button" class="pp-btn pp-btn-ghost" data-rq-close>Close</button><button class="pp-btn pp-btn-primary"><i class="bi bi-check-lg"></i> Money was sent</button></div>
                                </form>
                            </div>
                        @endpush
                    @elseif($adv->status === 'approved' && $u->hasPermission('loans.disburse'))
                        <small style="color:var(--zp-ink-3);max-width:180px;text-align:right">Someone other than the approver records the payout.</small>
                    @endif
                    @if(in_array($adv->status, ['pending', 'approved'], true) && $u->hasPermission('loans.manage'))
                        <details class="rq-more"><summary><i class="bi bi-x-circle"></i> Cancel</summary>
                            <form method="POST" action="{{ route('pay-on-demand.cancel', $adv) }}">@csrf<input class="pp-input" type="text" name="reason" placeholder="Reason" style="width:150px;padding:.45rem .6rem;font-size:.8rem"><button class="pp-btn pp-btn-sm rq-btn-no">Cancel it</button></form>
                        </details>
                    @endif
                </div>
            </article>
        @empty
            <div class="rq-empty"><i class="bi bi-lightning-charge"></i>{{ $status === 'pending' ? 'No requests waiting.' : 'Nothing here.' }}</div>
        @endforelse
    </div>
    <div style="margin-top:1rem">{{ $list->links() }}</div>
</div>

@if($u->hasPermission('loans.manage'))
    @push('modals')
        <div class="rq-modal-bg" id="podSettings">
            <form class="rq-modal" method="POST" action="{{ route('pay-on-demand.settings') }}">
                @csrf
                <h2 class="zp-display">Pay on demand settings</h2>
                <div class="sub">Employees can only draw pay they've earned. You decide how much of it, how often and when it closes.</div>
                <label class="ex-switch" style="margin:.6rem 0"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])><span><b>Switch on for employees</b><small>Shows “Pay on demand” in the employee portal.</small></span></label>
                <div class="rq-grid2">
                    <div class="pp-field"><label>Up to (% of earned take-home)</label><input class="pp-input" type="number" min="1" max="100" step="1" name="max_percent" value="{{ $settings['max_percent'] }}"></div>
                    <div class="pp-field"><label>Smallest amount (K)</label><input class="pp-input" type="number" min="0" step="1" name="min_amount" value="{{ $settings['min_amount'] }}"></div>
                    <div class="pp-field"><label>Requests per month</label><input class="pp-input" type="number" min="1" max="10" name="max_requests" value="{{ $settings['max_requests'] }}"></div>
                    <div class="pp-field"><label>Close days before payday</label><input class="pp-input" type="number" min="0" max="20" name="cutoff_days" value="{{ $settings['cutoff_days'] }}"></div>
                    <div class="pp-field"><label>Fee per request (K)</label><input class="pp-input" type="number" min="0" step="0.01" name="fee" value="{{ $settings['fee'] }}"></div>
                </div>
                <label class="ex-switch"><input type="hidden" name="auto_approve" value="0"><input type="checkbox" name="auto_approve" value="1" @checked($settings['auto_approve'])><span>Approve automatically within the limit<small>The payout still needs to be recorded by someone allowed to.</small></span></label>
                <label class="ex-switch" style="margin-top:.4rem"><input type="hidden" name="exclude_probation" value="0"><input type="checkbox" name="exclude_probation" value="1" @checked($settings['exclude_probation'])><span>Not during probation</span></label>
                <div class="rq-modal-actions"><button type="button" class="pp-btn pp-btn-ghost" data-rq-close>Close</button><button class="pp-btn pp-btn-primary"><i class="bi bi-save"></i> Save</button></div>
            </form>
        </div>
    @endpush
@endif
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-rq-open]').forEach(b => b.addEventListener('click', e => { e.preventDefault(); document.getElementById(b.dataset.rqOpen).classList.add('open'); }));
    document.querySelectorAll('.rq-modal-bg').forEach(bg => bg.addEventListener('click', e => { if (e.target === bg || e.target.closest('[data-rq-close]')) bg.classList.remove('open'); }));
});
</script>
@endpush
