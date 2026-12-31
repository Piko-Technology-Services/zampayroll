@extends('layouts.app')

@section('title', 'Pay structure · ZamPayroll')

@php
    $k = fn ($n) => 'K ' . number_format((float) $n, 2);
    $pcts = $plan['percentages'];
    $housingPct = $pcts['P01'] ?? collect($current['allowances'])->firstWhere('code', 'P01')['value'] ?? 0;
    $housingShare = $share * $housingPct / 100;
    $otherShare = max(0, 100 - $share - $housingShare);
    $changed = abs($share - $current['share']) >= 0.01;
    $lower = $share < $current['share'] - 0.001;
@endphp

@section('content')
@include('dashboard.payroll.simple._styles')
<div class="zs">
    <a href="{{ route('payroll.runs.index') }}" style="text-decoration:none;font-weight:600">‹ Payroll</a>
    <div class="zs-top" style="margin-top:8px">
        <div>
            <h1>Pay structure</h1>
            <p class="sub">How each salary is split into basic pay and allowances. Take-home pay stays as agreed.</p>
        </div>
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:18px;align-items:flex-start">
        <div style="flex:999 1 560px;min-width:0;display:flex;flex-direction:column;gap:18px">
            <section class="zs-card">
                <h2 style="font-size:1.1rem;font-weight:800;margin:0">Basic pay as a share of gross</h2>
                <p class="zs-note" style="margin:.3rem 0 .9rem">Today: <b>{{ rtrim(rtrim(number_format($current['share'], 2), '0'), '.') }}%</b>. Pick a share to see what it costs.</p>
                <div class="zs-chips" role="group" aria-label="Basic pay share">
                    @foreach($options as $o)
                        <a class="zs-chip" href="{{ route('payroll.rules.structure', ['share' => $o]) }}" aria-pressed="{{ abs($o - $share) < 0.01 ? 'true' : 'false' }}">{{ $o }}%{{ abs($o - $current['share']) < 0.6 ? ' (today)' : '' }}</a>
                    @endforeach
                    <form method="GET" action="{{ route('payroll.rules.structure') }}" style="display:flex;gap:6px;align-items:center">
                        <label for="ps-share" class="zs-note">Other</label>
                        <input id="ps-share" name="share" type="number" step="0.5" min="{{ \App\Services\PayStructure::MIN_SHARE }}" max="99" value="{{ $share }}" class="form-control" style="width:90px">
                        <button class="zs-btn zs-btn-line zs-btn-sm">Show</button>
                    </form>
                </div>

                @foreach($plan['errors'] as $e)<div class="zs-bad" style="margin-top:14px">{{ $e }}</div>@endforeach

                @if(! $plan['errors'])
                    <div class="zs-bar" aria-hidden="true" style="margin-top:18px">
                        <span style="width:{{ $share }}%;background:#0A3B22">Basic {{ round($share) }}%</span>
                        <span style="width:{{ $housingShare }}%;background:#00742D">Housing</span>
                        <span style="width:{{ $otherShare }}%;background:#C8742B">Other</span>
                    </div>
                    <div class="zs-table-wrap" style="margin-top:14px">
                        <table class="zs-table">
                            <thead><tr><th>Allowance</th><th>Today (% of basic)</th><th>New (% of basic)</th></tr></thead>
                            <tbody>
                            @foreach($current['allowances'] as $a)
                                <tr><td>{{ $a['name'] }}</td><td>{{ number_format($a['value'], 2) }}%</td><td>{{ number_format($pcts[$a['code']] ?? $a['value'], 2) }}%</td></tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            @if(! $plan['errors'])
            <section class="zs-table-wrap">
                <table class="zs-table">
                    <caption style="caption-side:top;text-align:left;padding:16px 16px 4px;font-size:1.1rem;font-weight:800;color:#15201A">What it costs the company, per month</caption>
                    <thead><tr><th>For {{ $preview['people'] }} {{ str('person')->plural($preview['people']) }} on payroll</th><th>Today</th><th>At {{ $share }}%</th></tr></thead>
                    <tbody>
                        <tr><td>PAYE and NAPSA</td><td>No change</td><td>No change</td></tr>
                        <tr><td>Basic pay</td><td>{{ $k($preview['now']['basic']) }}</td><td>{{ $k($preview['new']['basic']) }}</td></tr>
                        <tr><td>Gratuity build-up ({{ $preview['gratuity_rate'] }}% of basic)</td><td>{{ $k($preview['now']['gratuity']) }}</td><td><b>{{ $k($preview['new']['gratuity']) }}</b></td></tr>
                        <tr><td>Employer NHIMA (on {{ $preview['nhima_basis'] }} pay)</td><td>{{ $k($preview['now']['nhima']) }}</td><td>{{ $k($preview['new']['nhima']) }}</td></tr>
                    </tbody>
                    <tfoot><tr><td>Difference a month</td><td></td><td style="color:#0F5C38">
                        @if(abs($preview['difference']) < 0.01) No change @elseif($preview['difference'] > 0) {{ $k($preview['difference']) }} less @else {{ $k(-$preview['difference']) }} more @endif
                    </td></tr></tfoot>
                </table>
                <p class="zs-note" style="padding:0 16px 14px;margin:6px 0 0">Worked out from each person's latest payslip. Take-home pay doesn't change.</p>
            </section>
            @endif
        </div>

        <aside style="flex:1 1 300px;display:flex;flex-direction:column;gap:14px">
            <section class="zs-card" style="padding:20px">
                <h2 style="font-size:1rem;font-weight:800;margin:0 0 .6rem">Legal checks</h2>
                <ul style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:10px;font-size:.9rem">
                    <li>✓ Housing allowance stays at {{ number_format($housingPct, 0) }}% of basic pay</li>
                    <li>🔒 Gratuity stays at 25% of basic pay or more</li>
                    <li>✓ PAYE, NAPSA and NHIMA follow ZamPayroll's statutory rates</li>
                    @foreach($plan['warnings'] as $w)<li class="zs-check">⚠ {{ $w }}</li>@endforeach
                </ul>
                <p class="zs-note" style="margin:.8rem 0 0">Minimum wages by grade are checked once ZamPayroll has loaded the wage orders for your industry.</p>
            </section>

            @if($changed && ! $plan['errors'])
            <form method="POST" action="{{ route('payroll.rules.structure.update') }}" class="zs-card" style="padding:20px;display:flex;flex-direction:column;gap:12px">
                @csrf
                <input type="hidden" name="share" value="{{ $share }}">
                <h2 style="font-size:1rem;font-weight:800;margin:0">Apply {{ $share }}%</h2>
                <label style="display:flex;gap:8px;align-items:flex-start"><input type="radio" name="scope" value="new" checked style="margin-top:4px"> <span><b>New hires only</b><br><small class="zs-note">{{ $active - $keepingOwn }} current {{ str('person')->plural($active - $keepingOwn) }} keep their split</small></span></label>
                <label style="display:flex;gap:8px;align-items:flex-start"><input type="radio" name="scope" value="everyone" style="margin-top:4px"> <span><b>Everyone</b><br><small class="zs-note">From the next payroll calculation</small></span></label>
                @if($lower)
                    <div class="zs-warn" style="font-size:.88rem">Lowering basic pay for people already employed needs their written agreement. Without it, the law can treat the change as a redundancy.
                        <label style="display:flex;gap:8px;margin-top:8px"><input type="checkbox" name="agreed" value="1"> I have written agreement from everyone affected</label>
                    </div>
                @endif
                <button class="zs-btn zs-btn-go">Save pay structure</button>
                <small class="zs-note">Recorded in the audit log.</small>
            </form>
            @endif
        </aside>
    </div>
</div>
@endsection
