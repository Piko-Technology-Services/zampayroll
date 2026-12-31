<?php

namespace App\Http\Controllers;

use App\Models\Payroll;
use App\Models\PayrollRun;
use App\Services\PayrollApprovals;
use App\Services\PayrollInsights;
use App\Support\PayrollMode;
use Illuminate\Http\Request;

/**
 * Simple payroll: three screens, few words.
 *   1 Pay   — this month, how many people, one "Calculate" button
 *   2 Check — anything to look at first, then everyone's pay; "Approve & pay"
 *   3 Done  — send payslips, bank file, mark as paid
 * Same pay runs, engine and approval trail as Advanced mode; only the screens differ.
 */
class SimplePayrollController extends Controller
{
    public function __construct(private PayrollApprovals $approvals, private PayrollInsights $insights)
    {
    }

    /** Remember Simple or Advanced for this person, then go back to the same page. */
    public function mode(Request $request)
    {
        $data = $request->validate(['mode' => 'required|in:simple,advanced', 'back' => 'nullable|string|max:2000']);
        $request->user()->forceFill(['payroll_mode' => $data['mode']])->save();

        $back = $data['back'] ?? null;
        $sameSite = $back && str_starts_with($back, url('/'));

        return $sameSite ? redirect()->to($back) : redirect()->route('payroll.runs.index');
    }

    /** Step 1: the payroll home in Simple mode. */
    public function home(Request $request)
    {
        $runs = PayrollRun::visible()->withCount('payrolls')->withSum('payrolls', 'net_pay')->get()
            ->filter(fn ($r) => $r->period_date)
            ->sortByDesc(fn ($r) => sprintf('%012d%010d', $r->period_date->timestamp, $r->id))->values();

        // Anything still being prepared or approved comes first.
        $open = $runs->first(fn ($r) => $r->isEditable() && $r->payrolls_count > 0) ?? $runs->first(fn ($r) => $r->isInReview());
        if ($open && ! $request->boolean('home')) {
            return redirect()->route('payroll.runs.show', $open);
        }

        // Which month to pay: this month, unless it's already done.
        $thisMonth = now()->startOfMonth();
        $doneThisMonth = $runs->contains(fn ($r) => $r->period_date->isSameMonth($thisMonth) && $r->isLocked());
        $month = $doneThisMonth ? $thisMonth->copy()->addMonthNoOverflow() : $thisMonth;

        $last = $runs->first(fn ($r) => $r->isLocked());

        return view('dashboard.payroll.simple.pay', [
            'month' => $month,
            'preview' => $this->insights->preview($month),
            'last' => $last,
            'history' => $runs->filter(fn ($r) => $r->isLocked())->take(4)->values(),
            'open' => $open,
        ]);
    }

    /** Steps 2 and 3 for one pay run. */
    public function run(Request $request, PayrollRun $run)
    {
        $run->load(['payrolls.employee', 'payrolls.items']);
        $user = $request->user();
        $totals = $this->approvals->totals($run);
        $insights = $this->insights->forRun($run);

        $rows = $run->payrolls->sortBy(fn ($p) => $p->employee?->full_name)->values()->map(function (Payroll $p) use ($insights) {
            $i = $p->items;
            $c = fn ($code) => (float) $i->where('code', $code)->sum('amount');
            $earn = (float) $i->where('type', 'earning')->sum('amount');
            $ded = (float) $i->where('type', 'deduction')->sum('amount');
            $tax = $c('D00') + $c('D01') + $c('D02');
            $known = $c('P00') + $c('P01') + $c('P02') + $c('P03');
            $flags = collect($insights['flags'][$p->employee_id] ?? []);

            return [
                'payroll' => $p,
                'name' => $p->employee?->full_name ?? 'Unknown',
                'role' => $p->employee?->position,
                'basic' => $c('P00'),
                'housing' => $c('P01'),
                'transport' => $c('P03'),
                'lunch' => $c('P02'),
                'other' => round($earn - $known, 2),
                'gross' => (float) $p->total_income ?: $earn,
                'tax' => $tax,
                'otherDed' => round($ded - $tax, 2),
                'net' => (float) $p->net_pay,
                'status' => $flags->contains('severity', 'fix') ? 'fix' : ($flags->contains('severity', 'check') ? 'check' : 'ok'),
            ];
        });

        $sum = fn ($k) => round($rows->sum($k), 2);
        $employer = (float) ($totals['employer_napsa'] ?? 0) + (float) ($totals['employer_nhima'] ?? 0) + (float) ($totals['sdl'] ?? 0);

        return view('dashboard.payroll.simple.run', [
            'run' => $run,
            'rows' => $rows,
            'sum' => $sum,
            'totals' => $totals,
            'employerCost' => $employer,
            'attention' => $insights['items']->whereIn('severity', ['fix', 'check'])->sortBy(fn ($x) => $x['severity'] === 'fix' ? 0 : 1)->values(),
            'fixes' => $insights['counts']['fix'],
            'canOneStep' => $run->isEditable() && $this->approvals->canApproveInOneStep($user),
            'canPrepare' => $user->hasPermission('payroll.run'),
            'canApprove' => $run->isInReview() && $this->approvals->canApprove($user, $run),
            'waitingFor' => ($s = $this->approvals->currentStep($run)) ? $this->approvals->stepWho($s) : null,
            'whyNot' => $run->isInReview() ? $this->approvals->whyCantApprove($user, $run) : null,
        ]);
    }
}
