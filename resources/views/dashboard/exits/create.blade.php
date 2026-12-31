@extends('layouts.app')

@section('title', 'Start an exit · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $e = $selected ? \App\Models\Employee::find($selected->id) : null;
    $g = $e ? $gratuity->summary($e) : null;
    $loanBal = $e ? (float) \App\Models\Loan::where('employee_id', $e->id)->where('status', 'active')->sum('balance') : 0;
    $defaultDay = $e?->contract_end && $reason === 'contract_end' ? $e->contract_end->toDateString() : now()->endOfMonth()->toDateString();
@endphp

@section('content')
<div class="pr pp">
    <div class="pr-head">
        <div>
            <h1>Start an exit</h1>
            <p>Tell us who is leaving, when and why. ZamPayroll works out the final pay; you can check and change every line before it is approved.</p>
        </div>
        <div class="pr-head-actions"><a href="{{ route('exits.index') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-arrow-left"></i> Exits</a></div>
    </div>

    <div class="ex-grid">
        <form class="pr-card" method="POST" action="{{ route('exits.store') }}">
            @csrf
            <div class="ex-form">
                <div class="pp-field full">
                    <label>Employee</label>
                    <select class="pp-select" name="employee_id" id="employeePick" required>
                        <option value="">Choose a person…</option>
                        @foreach($employees as $p)
                            <option value="{{ $p->id }}" @selected($selected?->id === $p->id)>{{ $p->full_name }} · {{ $p->employee_id }}{{ $p->position ? ' · ' . $p->position : '' }}</option>
                        @endforeach
                    </select>
                    @error('employee')<div class="zp-error">{{ $message }}</div>@enderror
                </div>

                <div class="pp-field full">
                    <label>Why is the employment ending?</label>
                    <select class="pp-select" name="reason" id="reason" required>
                        @foreach(\App\Models\ExitCase::REASONS as $key => $label)
                            <option value="{{ $key }}" @selected(old('reason', $reason) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('reason')<div class="zp-error">{{ $message }}</div>@enderror
                </div>

                <div class="pp-field">
                    <label>Last working day</label>
                    <input class="pp-input" type="date" name="last_working_day" value="{{ old('last_working_day', $defaultDay) }}" required>
                    @error('last_working_day')<div class="zp-error">{{ $message }}</div>@enderror
                </div>
                <div class="pp-field" data-hide-for="contract_end contract_renewal death">
                    <label>Notice given on <small>(optional)</small></label>
                    <input class="pp-input" type="date" name="notice_given_on" value="{{ old('notice_given_on') }}">
                    @error('notice_given_on')<div class="zp-error">{{ $message }}</div>@enderror
                </div>
                <div class="pp-field" data-hide-for="contract_end contract_renewal death">
                    <label>Notice required (days)</label>
                    <input class="pp-input" type="number" min="0" max="365" name="notice_days_required" value="{{ old('notice_days_required') }}" placeholder="From the contract, or 30">
                    <div class="ex-note">Leave empty to use the Employment Code Act default (30 days after 3 months' service).</div>
                </div>
                <div class="pp-field" data-hide-for="contract_end contract_renewal death">
                    <label>Notice days served</label>
                    <input class="pp-input" type="number" min="0" max="365" name="notice_days_served" value="{{ old('notice_days_served') }}" placeholder="Worked out from the dates">
                </div>
                <div class="pp-field" data-show-for="contract_renewal">
                    <label>New contract ends</label>
                    <input class="pp-input" type="date" name="renewal_end" value="{{ old('renewal_end') }}">
                </div>
                <div class="pp-field" data-hide-for="contract_renewal">
                    <label>Leave days to pay <small>(optional)</small></label>
                    <input class="pp-input" type="number" step="0.5" min="-365" max="365" name="leave_days" value="{{ old('leave_days') }}" placeholder="{{ $e ? 'Balance: ' . (float) $e->leave_days_balance : 'Uses the leave balance' }}">
                </div>

                <label class="ex-switch full" data-hide-for="contract_renewal"><input type="hidden" name="prorate_final_month" value="0"><input type="checkbox" name="prorate_final_month" value="1" @checked(old('prorate_final_month', true))>
                    <span>Only pay the final month up to the last working day<small>Working days after it come off as "Days not worked".</small></span></label>
                <label class="ex-switch full" data-hide-for="contract_renewal"><input type="hidden" name="recover_loans" value="0"><input type="checkbox" name="recover_loans" value="1" @checked(old('recover_loans', true))>
                    <span>Recover loan balances from the final pay<small>The whole balance comes off in the final payroll instead of monthly instalments.</small></span></label>

                <div class="pp-field full">
                    <label>Notes <small>(optional)</small></label>
                    <textarea class="pp-input" name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea>
                </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1rem">
                <a href="{{ route('exits.index') }}" class="pp-btn pp-btn-ghost">Cancel</a>
                <button class="pp-btn pp-btn-primary"><i class="bi bi-calculator"></i> Work out the final pay</button>
            </div>
        </form>

        <aside class="pr-card">
            @if($e)
                <h2 style="font-size:1.05rem;margin-bottom:.8rem">{{ $e->full_name }}</h2>
                <div class="ex-facts">
                    <div><span>Started</span><b>{{ $e->contract_start?->format('j M Y') ?? 'Not set' }}</b></div>
                    <div><span>Type</span><b>{{ \App\Http\Controllers\EmployeeController::NATURES[$e->employment_nature] ?? ($e->employment_nature ?: '—') }}</b></div>
                    <div><span>Contract ends</span><b>{{ $e->contract_end?->format('j M Y') ?? '—' }}</b></div>
                    <div><span>Basic pay</span><b>{{ $e->salary ? $k($e->salary) : '—' }}</b></div>
                    <div><span>Leave balance</span><b>{{ $e->leave_days_balance !== null ? (float) $e->leave_days_balance . ' days' : '—' }}</b></div>
                    <div><span>Loans owed</span><b>{{ $loanBal > 0 ? $k($loanBal) : 'None' }}</b></div>
                    @if($g['eligible'])
                        <div><span>Gratuity recorded</span><b>{{ $k($g['accrued']) }}</b></div>
                        <div><span>Months not recorded</span><b>{{ $g['months_missing'] ?: 'None' }}</b></div>
                    @endif
                </div>
                @if($g['eligible'] && $g['months_missing'] > 0)
                    <div class="ex-warn" style="margin-top:1rem"><i class="bi bi-info-circle"></i> {{ $g['months_missing'] }} month(s) of this contract have no payslip in ZamPayroll. They'll be estimated — or <a href="{{ route('gratuity.show', $e) }}">add the opening balance</a> from your old records first.</div>
                @endif
            @else
                <div class="ex-note"><i class="bi bi-person-badge"></i> Choose a person to see their start date, leave balance, loans and gratuity.</div>
            @endif
            <hr>
            <div class="ex-note">
                <b>What ZamPayroll works out</b><br>
                Leave not taken · notice pay (or notice not served) · gratuity on fixed-term contracts (25% of basic) · redundancy, death or medical-discharge severance (Employment Code Act s.54) · days not worked in the last month · loans and pay on demand still owed.<br><br>
                Amounts are before PAYE, NAPSA and NHIMA. Tax is calculated in the payroll run using each line's payroll rule.
            </div>
        </aside>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const reason = document.getElementById('reason');
    const pick = document.getElementById('employeePick');
    function sync() {
        document.querySelectorAll('[data-hide-for]').forEach(el => el.hidden = el.dataset.hideFor.split(' ').includes(reason.value));
        document.querySelectorAll('[data-show-for]').forEach(el => el.hidden = ! el.dataset.showFor.split(' ').includes(reason.value));
    }
    reason.addEventListener('change', sync); sync();
    pick.addEventListener('change', () => { if (pick.value) location.href = '{{ route('exits.create') }}?employee=' + pick.value + '&reason=' + reason.value; });
});
</script>
@endpush
