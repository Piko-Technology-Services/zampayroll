<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\ExitCase;
use App\Models\GratuityAccrual;
use App\Services\Exits\GratuityService;
use App\Support\Tenancy;
use App\Support\TeamScope;
use Illuminate\Http\Request;

/**
 * Gratuity register: what is owed on every fixed-term contract, month by month,
 * with tools to bring in balances from before ZamPayroll.
 */
class GratuityController extends Controller
{
    public function __construct(private GratuityService $gratuity)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $rows = $this->gratuity->register()->filter(fn ($r) => TeamScope::canSee($user, $r['employee']))->values();

        return view('dashboard.gratuity.index', [
            'rows'     => $rows,
            'settings' => $this->gratuity->settings(),
            'natures'  => EmployeeController::NATURES,
            'totals'   => [
                'accrued'   => $rows->sum(fn ($r) => $r['s']['accrued']),
                'missing'   => $rows->sum(fn ($r) => $r['s']['estimate_missing']),
                'projected' => $rows->sum(fn ($r) => $r['s']['projected_total']),
                'monthly'   => $rows->sum(fn ($r) => $r['s']['monthly']),
                'ending'    => $rows->filter(fn ($r) => $r['employee']->contract_end && $r['employee']->contract_end->lte(now()->addDays(90)))->count(),
            ],
            'paidThisYear' => (float) GratuityAccrual::where('status', 'paid')->whereYear('paid_at', now()->year)->sum('amount'),
        ]);
    }

    public function show(Request $request, Employee $employee)
    {
        abort_unless(TeamScope::canSee($request->user(), $employee), 404);

        return view('dashboard.gratuity.show', [
            'employee' => $employee,
            'summary'  => $this->gratuity->summary($employee),
            'accruals' => GratuityAccrual::with('exitCase')->where('employee_id', $employee->id)->orderByDesc('period')->orderByDesc('id')->get(),
            'openExit' => $employee->openExitCase(),
        ]);
    }

    public function rebuild(Request $request, Employee $employee)
    {
        abort_unless(TeamScope::canSee($request->user(), $employee), 404);
        $n = $this->gratuity->rebuildFromHistory($employee, $request->user());

        return back()->with('success', $n ? "Added gratuity from {$n} past payslip(s)." : 'No approved payslips without gratuity were found.');
    }

    public function opening(Request $request, Employee $employee)
    {
        abort_unless(TeamScope::canSee($request->user(), $employee), 404);
        $data = $request->validate(['amount' => 'required|numeric|min:0.01', 'as_of' => 'required|date_format:Y-m', 'note' => 'nullable|string|max:255']);
        $this->gratuity->addOpeningBalance($employee, (float) $data['amount'], $data['as_of'], $data['note'] ?? null, $request->user());

        return back()->with('success', 'Opening balance recorded.');
    }

    public function destroyAccrual(Request $request, GratuityAccrual $accrual)
    {
        abort_unless(TeamScope::canSee($request->user(), $accrual->employee), 404);
        $this->gratuity->removeAccrual($accrual);

        return back()->with('success', 'Entry removed.');
    }

    public function settings(Request $request)
    {
        abort_unless($request->user()->hasPermission('payroll.rules') || TeamScope::isHr($request->user()), 403);
        $data = $request->validate(['enabled' => 'nullable|boolean', 'rate' => 'required|numeric|min:25|max:100', 'natures' => 'required|array|min:1', 'natures.*' => 'string|max:30']);
        $this->gratuity->saveSettings(Tenancy::company(), $data + ['enabled' => $request->boolean('enabled')]);

        return back()->with('success', 'Gratuity settings saved. They apply to payrolls approved from now on.');
    }

    public function export(Request $request)
    {
        $rows = $this->gratuity->register()->filter(fn ($r) => TeamScope::canSee($request->user(), $r['employee']));
        $name = 'gratuity-register-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Employee number', 'Name', 'Contract start', 'Contract end', 'Rate %', 'Gratuity recorded (K)', 'Months recorded', 'Months not recorded', 'Estimate for months not recorded (K)', 'Earned per month (K)', 'Months left', 'Projected at contract end (K)']);
            foreach ($rows as $r) {
                $e = $r['employee'];
                $s = $r['s'];
                fputcsv($out, [$e->employee_id, $e->full_name, $e->contract_start?->toDateString(), $e->contract_end?->toDateString(), $s['rate'],
                    number_format($s['accrued'], 2, '.', ''), $s['months_recorded'], $s['months_missing'], number_format($s['estimate_missing'], 2, '.', ''),
                    number_format($s['monthly'], 2, '.', ''), $s['months_left'], number_format($s['projected_total'], 2, '.', '')]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }
}
