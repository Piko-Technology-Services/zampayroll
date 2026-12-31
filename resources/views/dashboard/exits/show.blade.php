@extends('layouts.app')

@section('title', 'Final pay · ' . $case->employee->full_name . ' · ZamPayroll')

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/zp-people.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-payroll.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-requests.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/zp-exits.css') }}">
@endpush

@php
    $u = auth()->user();
    $e = $case->employee;
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $draft = $case->isEditable();
    $order = ['draft' => 0, 'approved' => 1, 'in_payroll' => 2, 'paid' => 3];
    $at = $order[$case->status] ?? -1;
    $steps = ['Prepared', 'Approved', 'In payroll', 'Paid & closed'];
    $taxLabels = ['taxable' => 'PAYE + NAPSA', 'napsa_only' => 'NAPSA only', 'non_taxable' => 'Not taxed'];
    $rules = \App\Models\PayrollRule::whereIn('code', collect($case->lines())->pluck('code')->filter()->unique())->get()->keyBy('code');
    $facts = $case->settlement['facts'] ?? [];
@endphp

@section('content')
<div class="pr pp rq">
    <div class="pr-head">
        <div>
            <h1>{{ $e->full_name }} — {{ $case->keeps_employment ? 'contract renewal' : 'final pay' }}</h1>
            <p>{{ $case->reasonLabel() }} · last working day <b>{{ $case->last_working_day->format('j F Y') }}</b> · {{ $e->employee_id }}{{ $e->position ? ' · ' . $e->position : '' }}</p>
        </div>
        <div class="pr-head-actions">
            <a href="{{ route('exits.index') }}" class="pp-btn pp-btn-ghost"><i class="bi bi-arrow-left"></i> Exits</a>
            <a href="{{ route('exits.statement', $case) }}" class="pp-btn pp-btn-ghost" target="_blank"><i class="bi bi-printer"></i> Settlement statement</a>
        </div>
    </div>

    <div class="ex-steps">
        @if($case->status === 'cancelled')
            <span class="ex-step"><i class="bi bi-x-circle"></i> Cancelled {{ $case->cancelled_at?->format('j M Y') }}{{ $case->cancel_reason ? ' — ' . $case->cancel_reason : '' }}</span>
        @else
            @foreach($steps as $i => $label)
                <span class="ex-step {{ $i < $at || $case->status === 'paid' ? 'done' : ($i === $at ? 'now' : '') }}"><i class="bi {{ $i < $at || $case->status === 'paid' ? 'bi-check2' : 'bi-circle' }}"></i> {{ $label }}</span>
            @endforeach
        @endif
    </div>

    @if($case->status === 'approved')
        <div class="ex-ok"><i class="bi bi-check2-circle"></i> Approved by {{ $case->approvedBy?->name }} on {{ $case->approved_at->format('j M Y') }}. Calculate the <b>{{ $case->last_working_day->format('F Y') }}</b> payroll and these lines are added to {{ $e->first_name }}'s payslip automatically.</div>
    @elseif($case->status === 'in_payroll')
        <div class="ex-ok"><i class="bi bi-play-circle"></i> In <a href="{{ route('payroll.runs.show', $case->run) }}">{{ $case->run?->displayName() }}</a>. When that payroll is approved, {{ $case->keeps_employment ? 'the gratuity is marked as paid and the new contract dates are saved' : $e->first_name . ' is marked as having left, gratuity is marked paid and the leave balance is cleared' }}.</div>
    @elseif($case->status === 'paid')
        <div class="ex-ok"><i class="bi bi-patch-check"></i> Paid in {{ $case->run?->displayName() }} and closed {{ $case->closed_at?->format('j M Y') }}.</div>
    @endif

    <div class="ex-grid">
        <div>
            <form class="pr-card" method="POST" action="{{ route('exits.lines', $case) }}">
                @csrf
                <div class="pr-card-head">
                    <div><h2>What {{ $e->first_name }} is owed and owes</h2><div class="sub">Before PAYE, NAPSA and NHIMA — the payroll run works those out with each line's rule.</div></div>
                    @if($draft)<button class="pp-btn pp-btn-sm pp-btn-ghost" formaction="{{ route('exits.recalculate', $case) }}" formmethod="POST"><i class="bi bi-arrow-repeat"></i> Recalculate</button>@endif
                </div>
                <div class="ex-wrap"><table class="ex-table">
                    <thead><tr><th style="width:36px">Pay</th><th>Item</th><th class="num">Amount (K)</th></tr></thead>
                    <tbody>
                    @foreach($case->lines() as $l)
                        @php $rule = $l['code'] ? $rules->get($l['code']) : null; $tax = $l['type'] === 'earning' ? ($l['tax_profile'] ?? $rule?->tax_profile) : null; @endphp
                        <tr class="{{ empty($l['include']) ? 'off' : '' }} {{ !empty($l['auto']) ? 'auto' : '' }}">
                            <td>
                                @if(!empty($l['auto']))<i class="bi bi-lock" title="Recovered automatically by its own module"></i>
                                @else<input type="checkbox" name="lines[{{ $l['key'] }}][include]" value="1" @checked(!empty($l['include'])) @disabled(! $draft) style="accent-color:var(--zp-green);width:1.05rem;height:1.05rem">@endif
                            </td>
                            <td>
                                <b>{{ $l['label'] }}</b>
                                <span class="ex-tag {{ $l['type'] === 'earning' ? 'earn' : 'ded' }}">{{ $l['type'] === 'earning' ? 'Pay' : 'Deduct' }}</span>
                                @if($tax)<span class="ex-tag">{{ $taxLabels[$tax] ?? $tax }}</span>@endif
                                @if(!empty($l['override']))<span class="ex-tag edit">{{ !empty($l['custom']) ? 'Added' : 'Changed' }}</span>@endif
                                <div class="muted">{{ $l['basis'] }}@if(!empty($l['override']) && isset($l['calculated'])) · calculated {{ $k($l['calculated']) }}@endif</div>
                            </td>
                            <td class="num">
                                @if(!empty($l['auto']) || ! $draft)
                                    {{ $l['type'] === 'deduction' ? '−' : '' }}{{ number_format((float) $l['amount'], 2) }}
                                @else
                                    <input class="ex-amt" type="number" step="0.01" min="0" name="lines[{{ $l['key'] }}][amount]" value="{{ number_format((float) $l['amount'], 2, '.', '') }}">
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @if($draft)
                        @foreach([0, 1] as $i)
                            <tr>
                                <td><i class="bi bi-plus-lg" style="color:var(--zp-ink-3)"></i></td>
                                <td style="display:flex;gap:.4rem;flex-wrap:wrap">
                                    <input class="pp-input" name="extra[{{ $i }}][label]" placeholder="Add a line, e.g. Ex-gratia or Laptop not returned" style="flex:1;min-width:200px;padding:.45rem .6rem">
                                    <select class="pp-select" name="extra[{{ $i }}][type]" style="width:auto;padding:.45rem .6rem"><option value="earning">Pay</option><option value="deduction">Deduct</option></select>
                                    <select class="pp-select" name="extra[{{ $i }}][tax_profile]" style="width:auto;padding:.45rem .6rem" title="Tax on a payment">@foreach($taxLabels as $tk => $tl)<option value="{{ $tk }}">{{ $tl }}</option>@endforeach</select>
                                </td>
                                <td class="num"><input class="ex-amt" type="number" step="0.01" min="0" name="extra[{{ $i }}][amount]" placeholder="0.00"></td>
                            </tr>
                        @endforeach
                    @endif
                    </tbody>
                </table></div>
                <div class="ex-total"><span>Payments</span><b>{{ $k($case->total_earnings) }}</b></div>
                <div class="ex-total"><span>Deductions</span><b>− {{ $k($case->total_deductions) }}</b></div>
                <div class="ex-total big"><span>Final pay lines, before tax</span><b>{{ $k($case->netBeforeTax()) }}</b></div>
                <div class="ex-note">The normal salary for {{ $case->last_working_day->format('F') }} is paid by the payroll as usual; these lines are added to it. Locked lines (loans, pay on demand) come off through their own modules.</div>
                @if($draft)
                    <div style="display:flex;justify-content:flex-end;margin-top:1rem"><button class="pp-btn pp-btn-primary"><i class="bi bi-save"></i> Save changes</button></div>
                @endif
            </form>

            @if($draft)
                <details class="pr-card" style="margin-top:1rem">
                    <summary style="cursor:pointer;font-weight:700"><i class="bi bi-pencil"></i> Change dates, reason or options</summary>
                    <form method="POST" action="{{ route('exits.update', $case) }}" style="margin-top:1rem">
                        @csrf @method('PUT')
                        <div class="ex-form">
                            <div class="pp-field full"><label>Reason</label>
                                <select class="pp-select" name="reason">@foreach(\App\Models\ExitCase::REASONS as $key => $label)<option value="{{ $key }}" @selected($case->reason === $key)>{{ $label }}</option>@endforeach</select></div>
                            <div class="pp-field"><label>Last working day</label><input class="pp-input" type="date" name="last_working_day" value="{{ $case->last_working_day->toDateString() }}" required></div>
                            <div class="pp-field"><label>Notice given on</label><input class="pp-input" type="date" name="notice_given_on" value="{{ $case->notice_given_on?->toDateString() }}"></div>
                            <div class="pp-field"><label>Notice required (days)</label><input class="pp-input" type="number" min="0" name="notice_days_required" value="{{ $case->notice_days_required }}"></div>
                            <div class="pp-field"><label>Notice days served</label><input class="pp-input" type="number" min="0" name="notice_days_served" value="{{ $case->notice_days_served }}"></div>
                            <div class="pp-field"><label>Leave days to pay</label><input class="pp-input" type="number" step="0.5" name="leave_days" value="{{ $case->leave_days !== null ? (float) $case->leave_days : '' }}" placeholder="Balance: {{ (float) $e->leave_days_balance }}"></div>
                            <div class="pp-field"><label>New contract ends <small>(renewals)</small></label><input class="pp-input" type="date" name="renewal_end" value="{{ $case->renewal_end?->toDateString() }}"></div>
                            <label class="ex-switch full"><input type="hidden" name="prorate_final_month" value="0"><input type="checkbox" name="prorate_final_month" value="1" @checked($case->prorate_final_month)><span>Only pay the final month up to the last working day</span></label>
                            <label class="ex-switch full"><input type="hidden" name="recover_loans" value="0"><input type="checkbox" name="recover_loans" value="1" @checked($case->recover_loans)><span>Recover loan balances from the final pay</span></label>
                            <div class="pp-field full"><label>Notes</label><textarea class="pp-input" name="notes" rows="2">{{ $case->notes }}</textarea></div>
                        </div>
                        <div style="display:flex;justify-content:flex-end;margin-top:1rem"><button class="pp-btn pp-btn-primary"><i class="bi bi-arrow-repeat"></i> Save and recalculate</button></div>
                    </form>
                </details>
            @endif
        </div>

        <aside>
            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin-bottom:.8rem">Next step</h2>
                @if($draft)
                    @if($service->canApprove($u, $case))
                        <form method="POST" action="{{ route('exits.approve', $case) }}">
                            @csrf
                            <div class="pp-field"><label>Note <small>(optional)</small></label><input class="pp-input" name="comment" maxlength="500"></div>
                            <button class="pp-btn pp-btn-primary" style="width:100%"><i class="bi bi-check2-circle"></i> Approve final pay</button>
                        </form>
                    @else
                        <div class="ex-note">
                            @if((int) $case->created_by === (int) $u->id && ! $u->isCompanyAdmin())
                                You prepared this, so someone else with <b>“Approve final pay”</b> needs to approve it.
                            @else
                                Waiting for someone with <b>“Approve final pay”</b> permission.
                            @endif
                        </div>
                    @endif
                @elseif(in_array($case->status, ['approved', 'in_payroll'], true))
                    <div class="ex-note" style="margin-bottom:.8rem">{{ $case->status === 'approved' ? 'Calculate the ' . $case->last_working_day->format('F Y') . ' payroll to include it.' : 'Approve the payroll run to pay it and close the exit.' }}</div>
                    @if($case->run)<a class="pp-btn pp-btn-ghost" style="width:100%;margin-bottom:.5rem" href="{{ route('payroll.runs.show', $case->run) }}"><i class="bi bi-play-circle"></i> Open the payroll run</a>@endif
                    <form method="POST" action="{{ route('exits.reopen', $case) }}">@csrf<button class="pp-btn pp-btn-ghost" style="width:100%"><i class="bi bi-pencil"></i> Reopen for changes</button></form>
                @elseif($case->status === 'paid')
                    <div class="ex-note">Done. Print the settlement statement for the employee's file.</div>
                @endif
                @if($case->isOpen())
                    <details class="rq-more" style="margin-top:.8rem"><summary><i class="bi bi-x-circle"></i> Cancel this exit</summary>
                        <form method="POST" action="{{ route('exits.cancel', $case) }}" style="display:flex;gap:.4rem;margin-top:.5rem">@csrf
                            <input class="pp-input" name="reason" placeholder="Reason" style="flex:1"><button class="pp-btn pp-btn-sm rq-btn-no">Cancel exit</button></form>
                    </details>
                @endif
            </section>

            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin-bottom:.8rem">Details used</h2>
                <div class="ex-facts">
                    <div><span>Service from</span><b>{{ $e->contract_start?->format('j M Y') ?? 'Not set' }}</b></div>
                    <div><span>Completed years</span><b>{{ $facts['years'] ?? '—' }}</b></div>
                    <div><span>Basic pay</span><b>{{ $k($facts['basic'] ?? 0) }}</b></div>
                    <div><span>Monthly pay (gross)</span><b>{{ $k($facts['gross'] ?? 0) }}</b></div>
                    <div><span>Daily rate</span><b>{{ $k($facts['daily_rate'] ?? 0) }}</b></div>
                    @unless($case->keeps_employment)
                        <div><span>Notice</span><b>{{ (int) $case->notice_days_served }} of {{ (int) $case->notice_days_required }} days</b></div>
                    @endunless
                    @if($gratuity['eligible'])
                        <div><span>Gratuity rate</span><b>{{ rtrim(rtrim(number_format($gratuity['rate'], 2), '0'), '.') }}% of basic</b></div>
                        <div><span>Gratuity recorded</span><b><a href="{{ route('gratuity.show', $e) }}">{{ $k($gratuity['accrued']) }}</a></b></div>
                    @endif
                </div>
                <div class="ex-note" style="margin-top:.8rem">Prepared by {{ $case->createdBy?->name ?? '—' }} · {{ $case->created_at->format('j M Y') }}@if($case->notes)<br>{!! nl2br(e($case->notes)) !!}@endif</div>
            </section>

            <section class="pr-card">
                <div class="pr-card-head" style="margin-bottom:.4rem"><h2 style="font-size:1.05rem">Exit checklist</h2><span class="ex-tag" id="ckCount">{{ $case->checklistDone() }}/{{ count($case->checklist ?? []) }}</span></div>
                <ul class="ex-check">
                    @foreach($case->checklist ?? [] as $item)
                        <li class="{{ !empty($item['done']) ? 'done' : '' }}">
                            <input type="checkbox" data-ck="{{ route('exits.checklist', [$case, $item['key']]) }}" @checked(!empty($item['done'])) @disabled($case->status === 'cancelled')>
                            <div><span>{{ $item['label'] }}</span>@if(!empty($item['done']) && !empty($item['by']))<small>{{ $item['by'] }} · {{ \Carbon\Carbon::parse($item['at'])->format('j M') }}</small>@endif</div>
                        </li>
                    @endforeach
                </ul>
                @if($case->status !== 'cancelled')
                    <form method="POST" action="{{ route('exits.checklist.add', $case) }}" style="display:flex;gap:.4rem;margin-top:.6rem">@csrf
                        <input class="pp-input" name="label" placeholder="Add a checklist item" maxlength="150" style="flex:1;padding:.45rem .6rem"><button class="pp-btn pp-btn-sm pp-btn-ghost"><i class="bi bi-plus-lg"></i></button></form>
                @endif
            </section>
        </aside>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    document.querySelectorAll('[data-ck]').forEach(box => box.addEventListener('change', async () => {
        const li = box.closest('li');
        li.classList.toggle('done', box.checked);
        const r = await fetch(box.dataset.ck, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ done: box.checked ? 1 : 0 }) });
        if (r.ok) { const d = await r.json(); const c = document.getElementById('ckCount'); c.textContent = d.done + c.textContent.slice(c.textContent.indexOf('/')); }
        else { box.checked = ! box.checked; li.classList.toggle('done', box.checked); }
    }));
});
</script>
@endpush
