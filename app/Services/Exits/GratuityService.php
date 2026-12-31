<?php

namespace App\Services\Exits;

use App\Models\Company;
use App\Models\Employee;
use App\Models\GratuityAccrual;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PayrollRule;
use App\Models\PayrollRun;
use App\Models\User;
use App\Support\Audit;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gratuity for fixed-term contracts.
 *
 * The Employment Code Act (s.54) gives employees on fixed-duration contracts a gratuity of
 * not less than 25% of the basic pay earned during the contract. Rather than working that
 * out at the end, every approved payslip records what was earned that month, so the
 * company always knows what it owes and the final payout is exact.
 *
 *   - recordForRun()  — run approved: one accrual per eligible payslip (idempotent)
 *   - reverseForRun() — run unlocked: those accruals come off again
 *   - rebuildFromHistory() / addOpeningBalance() — for contracts that started before this feature
 */
class GratuityService
{
    public const DEFAULTS = [
        'enabled' => true,
        'rate'    => 25,              // % of basic pay
        'natures' => ['CONTRACT'],    // employment_nature values that earn gratuity
    ];

    public function settings(?int $companyId = null): array
    {
        $companyId ??= Tenancy::companyId();
        $saved = $companyId ? (Company::query()->whereKey($companyId)->value('gratuity_settings') ?? []) : [];
        if (is_string($saved)) {
            $saved = json_decode($saved, true) ?: [];
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key((array) $saved, self::DEFAULTS));
        $s['rate'] = (float) $s['rate'];
        $s['natures'] = array_values(array_filter(array_map(fn ($n) => strtoupper(trim((string) $n)), (array) $s['natures'])));
        $s['enabled'] = (bool) $s['enabled'];

        return $s;
    }

    public function saveSettings(Company $company, array $data): void
    {
        $before = $this->settings($company->id);
        $new = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'rate'    => round((float) ($data['rate'] ?? 25), 2),
            'natures' => array_values(array_unique(array_map('strtoupper', (array) ($data['natures'] ?? ['CONTRACT'])))),
        ];
        if ($new['rate'] < 25) {
            throw ValidationException::withMessages(['rate' => 'The Employment Code Act sets gratuity at no less than 25% of basic pay.']);
        }
        $company->forceFill(['gratuity_settings' => $new])->save();
        Audit::record('gratuity.settings_updated', $company, 'Gratuity settings changed', ['from' => $before, 'to' => $new], $company->id);
    }

    public function isEligible(Employee $employee, ?array $settings = null): bool
    {
        $settings ??= $this->settings($employee->company_id);

        return $settings['enabled']
            && in_array(strtoupper(trim((string) $employee->employment_nature)), $settings['natures'], true);
    }

    /** The basic pay on a payslip (the rule in the "basic" category, P00 by default). */
    public function basicOn(Payroll $payroll): float
    {
        $code = PayrollRule::where('category', 'basic')->value('code') ?? 'P00';
        $items = $payroll->relationLoaded('items') ? $payroll->items : $payroll->items()->get();

        return round((float) $items->where('type', 'earning')->where('code', $code)->sum('amount'), 2);
    }

    /** Approved run: record gratuity earned on each eligible payslip. Safe to call twice. */
    public function recordForRun(PayrollRun $run): int
    {
        $settings = $this->settings($run->company_id);
        if (! $settings['enabled']) {
            return 0;
        }
        $period = $this->periodOf($run);
        $count = 0;

        foreach ($run->payrolls()->with(['employee', 'items'])->get() as $payroll) {
            if (! $payroll->employee || ! $this->isEligible($payroll->employee, $settings)) {
                continue;
            }
            $basic = $this->basicOn($payroll);
            if ($basic <= 0) {
                continue;
            }
            GratuityAccrual::updateOrCreate(
                ['payroll_id' => $payroll->id],
                [
                    'employee_id'    => $payroll->employee_id,
                    'payroll_run_id' => $run->id,
                    'period'         => $period,
                    'basic_pay'      => $basic,
                    'rate'           => $settings['rate'],
                    'amount'         => round($basic * $settings['rate'] / 100, 2),
                    'source'         => 'payroll',
                ]
            );
            $count++;
        }

        return $count;
    }

    /** Unlocked run: the accruals it created come off (paid ones are handled by ExitService first). */
    public function reverseForRun(PayrollRun $run): int
    {
        return GratuityAccrual::where('payroll_run_id', $run->id)->where('source', 'payroll')->where('status', 'accrued')->delete();
    }

    /** Gratuity earned and not yet paid. */
    public function balance(Employee $employee): float
    {
        return round((float) GratuityAccrual::where('employee_id', $employee->id)->where('status', 'accrued')->sum('amount'), 2);
    }

    /** What one month of the current basic pay earns. */
    public function monthlyAccrual(Employee $employee, ?array $settings = null): float
    {
        $settings ??= $this->settings($employee->company_id);

        return round((float) ($employee->salary ?? 0) * $settings['rate'] / 100, 2);
    }

    /**
     * The full picture for one contract: what is recorded, months of the contract that have no
     * record yet (e.g. before the company used ZamPayroll), and the projected total at contract end.
     */
    public function summary(Employee $employee, ?array $settings = null): array
    {
        $settings ??= $this->settings($employee->company_id);
        $open = GratuityAccrual::where('employee_id', $employee->id)->where('status', 'accrued')->get();
        $recordedPeriods = $open->pluck('period')->unique();
        $monthly = $this->monthlyAccrual($employee, $settings);

        $start = $employee->contract_start?->copy()->startOfMonth();
        $lastPaidPeriod = GratuityAccrual::where('employee_id', $employee->id)->where('status', 'paid')->max('period');
        if ($lastPaidPeriod) {
            $afterPaid = Carbon::createFromFormat('Y-m', $lastPaidPeriod)->startOfMonth()->addMonthNoOverflow();
            $start = $start && $start->gt($afterPaid) ? $start : $afterPaid;
        }
        // An opening balance covers every month up to the month it was brought in for.
        $openingUpTo = $open->where('source', 'opening')->max('period');
        $lastApproved = $this->lastApprovedPeriod();
        $missing = 0;
        if ($start && $lastApproved && $start->lte($lastApproved)) {
            for ($m = $start->copy(); $m->lte($lastApproved); $m->addMonthNoOverflow()) {
                $p = $m->format('Y-m');
                if (! $recordedPeriods->contains($p) && ! ($openingUpTo && $p <= $openingUpTo)) {
                    $missing++;
                }
            }
        }

        $monthsLeft = 0;
        if ($employee->contract_end && $employee->contract_end->isFuture()) {
            $from = ($lastApproved ?? now()->startOfMonth())->copy()->addMonthNoOverflow();
            $monthsLeft = max(0, (int) $from->diffInMonths($employee->contract_end->copy()->startOfMonth()) + 1);
        }

        $accrued = round((float) $open->sum('amount'), 2);
        $estimateMissing = round($missing * $monthly, 2);

        return [
            'eligible'         => $this->isEligible($employee, $settings),
            'rate'             => $settings['rate'],
            'accrued'          => $accrued,
            'months_recorded'  => $recordedPeriods->count(),
            'months_missing'   => $missing,
            'estimate_missing' => $estimateMissing,
            'monthly'          => $monthly,
            'months_left'      => $monthsLeft,
            'projected_total'  => round($accrued + $estimateMissing + $monthsLeft * $monthly, 2),
            'contract_end'     => $employee->contract_end,
        ];
    }

    /** Everyone currently earning gratuity, with their summary. */
    public function register(): Collection
    {
        $settings = $this->settings();

        return Employee::query()->where('employment_status', 'Active')
            ->whereIn(DB::raw('UPPER(employment_nature)'), $settings['natures'] ?: ['__none__'])
            ->orderBy('contract_end')->orderBy('first_name')->get()
            ->map(fn (Employee $e) => ['employee' => $e, 's' => $this->summary($e, $settings)]);
    }

    /**
     * For contracts that started before gratuity was tracked: record gratuity from the employee's
     * approved payslips that don't have an accrual yet.
     */
    public function rebuildFromHistory(Employee $employee, User $by): int
    {
        $settings = $this->settings($employee->company_id);
        if (! $this->isEligible($employee, $settings)) {
            throw ValidationException::withMessages(['employee' => 'This person is not on a contract that earns gratuity.']);
        }
        $paidUpTo = GratuityAccrual::where('employee_id', $employee->id)->where('status', 'paid')->max('period');

        $payrolls = Payroll::with(['items', 'run'])->where('employee_id', $employee->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID]))
            ->whereNotIn('id', GratuityAccrual::whereNotNull('payroll_id')->select('payroll_id'))
            ->get();

        $count = 0;
        foreach ($payrolls as $payroll) {
            $period = $this->periodOf($payroll->run);
            if (($employee->contract_start && $period < $employee->contract_start->format('Y-m')) || ($paidUpTo && $period <= $paidUpTo)) {
                continue;
            }
            $basic = $this->basicOn($payroll);
            if ($basic <= 0) {
                continue;
            }
            GratuityAccrual::create([
                'employee_id' => $employee->id, 'payroll_run_id' => $payroll->payroll_run_id, 'payroll_id' => $payroll->id,
                'period' => $period, 'basic_pay' => $basic, 'rate' => $settings['rate'],
                'amount' => round($basic * $settings['rate'] / 100, 2), 'source' => 'history', 'created_by' => $by->id,
            ]);
            $count++;
        }

        Audit::record('gratuity.rebuilt', $employee, "{$employee->full_name}: gratuity rebuilt from {$count} past payslip(s)", [], $employee->company_id);

        return $count;
    }

    /** Gratuity earned before the company used ZamPayroll (from the old payroll records). */
    public function addOpeningBalance(Employee $employee, float $amount, string $asOf, ?string $note, User $by): GratuityAccrual
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the gratuity already earned.']);
        }
        if (! preg_match('/^\d{4}-\d{2}$/', $asOf)) {
            throw ValidationException::withMessages(['as_of' => 'Choose the month this balance runs up to.']);
        }
        $accrual = GratuityAccrual::create([
            'employee_id' => $employee->id, 'period' => $asOf, 'basic_pay' => 0, 'rate' => $this->settings($employee->company_id)['rate'],
            'amount' => round($amount, 2), 'source' => 'opening', 'note' => $note, 'created_by' => $by->id,
        ]);
        Audit::record('gratuity.opening_balance', $employee, "{$employee->full_name}: opening gratuity balance K " . number_format($amount, 2) . " up to {$asOf}", [], $employee->company_id);

        return $accrual;
    }

    public function removeAccrual(GratuityAccrual $accrual): void
    {
        if ($accrual->status !== 'accrued' || $accrual->source === 'payroll') {
            throw ValidationException::withMessages(['accrual' => 'Only unpaid opening balances or rebuilt entries can be removed. Payroll entries follow the payroll run.']);
        }
        Audit::record('gratuity.accrual_removed', $accrual->employee, ($accrual->employee?->full_name ?? 'Employee') . ': gratuity entry of K ' . number_format((float) $accrual->amount, 2) . ' for ' . $accrual->period . ' removed', [], $accrual->company_id);
        $accrual->delete();
    }

    /* ------------------------------------------------------------------ */

    public function periodOf(?PayrollRun $run): string
    {
        if ($run?->period_date) {
            return $run->period_date->format('Y-m');
        }
        try {
            return Carbon::parse((string) $run?->period)->format('Y-m');
        } catch (\Throwable $e) {
            return now()->format('Y-m');
        }
    }

    /** The most recent month with an approved payroll (gratuity is only "known" up to there). */
    private function lastApprovedPeriod(): ?Carbon
    {
        $runs = PayrollRun::query()->whereIn('status', [PayrollRun::APPROVED, PayrollRun::PAID])->get();
        $latest = $runs->map(fn ($r) => $r->period_date)->filter()->max();

        return $latest?->copy()->startOfMonth();
    }
}
