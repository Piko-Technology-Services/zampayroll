@extends('platform.layout')
@section('title', ($set->exists ? 'Edit' : 'New') . ' statutory rates · ZamPayroll admin')
@section('content')
@php
    $bands = old('bands', $rates['paye']['bands']);
    while (count($bands) < 6) { $bands[] = ['upto' => null, 'rate' => null]; }
    $profiles = ['taxable' => 'PAYE and NAPSA', 'napsa_only' => 'NAPSA only (no PAYE)', 'non_taxable' => 'No PAYE or NAPSA'];
    $v = fn ($key, $default) => old($key, $default);
@endphp
<div class="pr-head">
    <div>
        <h1>{{ $set->exists ? 'Edit ' . $set->label : 'New rate set' }}</h1>
        <p>@if($copiedFrom)Starting from a copy of <b>{{ $copiedFrom->label }}</b>. @endif Saved as <b>Draft</b>, a set is kept but not used. Switch it to <b>Active</b> once the law is in force.</p>
    </div>
    <a class="pp-btn" href="{{ route('platform.statutory.index') }}"><i class="bi bi-arrow-left"></i> Back</a>
</div>

<form method="POST" action="{{ $set->exists ? route('platform.statutory.update', $set) : route('platform.statutory.store') }}">
    @csrf
    @if($set->exists) @method('PUT') @endif

    <section class="pr-card">
        <div class="pp-grid">
            <div class="pp-field"><label for="label">Name</label>
                <input class="pp-input" id="label" name="label" value="{{ $v('label', $set->label) }}" placeholder="e.g. 2027 rates" required></div>
            <div class="pp-field"><label for="effective_from">Used for pay months from</label>
                <input class="pp-input" type="month" id="effective_from" name="effective_from" value="{{ $v('effective_from', $set->effective_from?->format('Y-m')) }}" required></div>
            <div class="pp-field"><label for="status">Status</label>
                <select class="pp-input" id="status" name="status">
                    <option value="draft" @selected($v('status', $set->status) === 'draft')>Draft — not used yet</option>
                    <option value="active" @selected($v('status', $set->status) === 'active')>Active — used for payroll</option>
                </select></div>
        </div>
    </section>

    <section class="pr-card" style="margin-top:1rem">
        <h2 style="font-size:1.05rem;margin:0 0 .3rem">PAYE bands (monthly)</h2>
        <p class="pp-muted" style="margin:0 0 .8rem;font-size:.85rem">Each band runs from the previous limit up to its own. Leave the last band's limit empty: it applies to everything above. Empty rows are ignored.</p>
        <table style="width:100%;max-width:520px;border-collapse:collapse">
            <thead><tr style="text-align:left;font-size:.8rem;color:#45524A"><th style="padding:.3rem">Up to (K)</th><th style="padding:.3rem">Rate (%)</th></tr></thead>
            <tbody>
            @foreach($bands as $i => $b)
                <tr>
                    <td style="padding:.3rem"><input class="pp-input" name="bands[{{ $i }}][upto]" value="{{ $b['upto'] }}" inputmode="decimal" aria-label="Band {{ $i + 1 }} upper limit"></td>
                    <td style="padding:.3rem"><input class="pp-input" name="bands[{{ $i }}][rate]" value="{{ $b['rate'] }}" inputmode="decimal" aria-label="Band {{ $i + 1 }} rate"></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </section>

    <section class="pr-card" style="margin-top:1rem">
        <h2 style="font-size:1.05rem;margin:0 0 .8rem">NAPSA</h2>
        <div class="pp-grid">
            <div class="pp-field"><label for="napsa_employee_rate">Employee rate (%)</label>
                <input class="pp-input" id="napsa_employee_rate" name="napsa_employee_rate" value="{{ $v('napsa_employee_rate', $rates['napsa']['employee_rate']) }}" inputmode="decimal" required></div>
            <div class="pp-field"><label for="napsa_employer_rate">Employer rate (%)</label>
                <input class="pp-input" id="napsa_employer_rate" name="napsa_employer_rate" value="{{ $v('napsa_employer_rate', $rates['napsa']['employer_rate']) }}" inputmode="decimal" required></div>
            <div class="pp-field"><label for="napsa_monthly_ceiling">Monthly earnings ceiling (K)</label>
                <input class="pp-input" id="napsa_monthly_ceiling" name="napsa_monthly_ceiling" value="{{ $v('napsa_monthly_ceiling', $rates['napsa']['monthly_ceiling']) }}" inputmode="decimal" required>
                <small class="pp-muted">The most anyone pays is this × the rate (K 37,236 × 5% = K 1,861.80 in 2026).</small></div>
        </div>
    </section>

    <section class="pr-card" style="margin-top:1rem">
        <h2 style="font-size:1.05rem;margin:0 0 .8rem">NHIMA</h2>
        <div class="pp-grid">
            <div class="pp-field"><label for="nhima_employee_rate">Employee rate (%)</label>
                <input class="pp-input" id="nhima_employee_rate" name="nhima_employee_rate" value="{{ $v('nhima_employee_rate', $rates['nhima']['employee_rate']) }}" inputmode="decimal" required></div>
            <div class="pp-field"><label for="nhima_employer_rate">Employer rate (%)</label>
                <input class="pp-input" id="nhima_employer_rate" name="nhima_employer_rate" value="{{ $v('nhima_employer_rate', $rates['nhima']['employer_rate']) }}" inputmode="decimal" required></div>
            <div class="pp-field"><label for="nhima_basis">Worked out on</label>
                <select class="pp-input" id="nhima_basis" name="nhima_basis">
                    <option value="basic" @selected($v('nhima_basis', $rates['nhima']['basis']) === 'basic')>Basic pay</option>
                    <option value="gross" @selected($v('nhima_basis', $rates['nhima']['basis']) === 'gross')>Gross pay (taxable earnings)</option>
                </select></div>
        </div>
    </section>

    <section class="pr-card" style="margin-top:1rem">
        <h2 style="font-size:1.05rem;margin:0 0 .8rem">Skills Development Levy and termination payments</h2>
        <div class="pp-grid">
            <div class="pp-field"><label for="sdl_rate">SDL, paid by the employer (%)</label>
                <input class="pp-input" id="sdl_rate" name="sdl_rate" value="{{ $v('sdl_rate', $rates['sdl']['rate']) }}" inputmode="decimal" required>
                <small class="pp-muted">On taxable gross emoluments. Shown as an employer cost; not deducted from pay.</small></div>
            <div class="pp-field"><label for="gratuity_profile">Gratuity is taxed with</label>
                <select class="pp-input" id="gratuity_profile" name="gratuity_profile">
                    @foreach($profiles as $k => $l)<option value="{{ $k }}" @selected($v('gratuity_profile', $rates['termination']['gratuity']) === $k)>{{ $l }}</option>@endforeach
                </select></div>
            <div class="pp-field"><label for="severance_profile">Severance and redundancy pay is taxed with</label>
                <select class="pp-input" id="severance_profile" name="severance_profile">
                    @foreach($profiles as $k => $l)<option value="{{ $k }}" @selected($v('severance_profile', $rates['termination']['severance']) === $k)>{{ $l }}</option>@endforeach
                </select></div>
        </div>
    </section>

    <section class="pr-card" style="margin-top:1rem">
        <div class="pp-field"><label for="notes">Notes and sources</label>
            <textarea class="pp-input" id="notes" name="notes" rows="4" placeholder="Where these rates come from (Act, statutory instrument, NAPSA notice)">{{ $v('notes', $set->notes) }}</textarea></div>
    </section>

    <p class="pp-muted" style="margin:1rem 0 .5rem;font-size:.85rem">Saving is recorded in the audit log. Approved payroll runs keep their payslips; runs not yet approved use these rates when recalculated.</p>
    <button class="pp-btn pp-btn-primary"><i class="bi bi-check2-circle"></i> Save rate set</button>
</form>
@endsection
