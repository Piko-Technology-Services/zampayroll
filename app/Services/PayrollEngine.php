<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PayrollRule;
use App\Models\PayrollAssignment;
use App\Models\PayrollRunAdjustment;
use App\Services\Statutory\StatutoryCalculator;
use App\Services\Statutory\StatutoryRates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * PayrollEngine — fully rule-driven
 *
 * Company payroll rules (allowances, other earnings and deductions, gross
 * multiplier) come from the payroll_rules table at runtime.
 *
 * Statutory rates (PAYE bands, NAPSA rate and ceiling, NHIMA rate and basis,
 * SDL, and the tax treatment of gratuity and severance) come from the rate set
 * ZamPayroll keeps for the pay period — see App\Services\Statutory\StatutoryRates.
 * Clients can see them but not change them.
 *
 * Deductions for days not worked (rule category "absence", e.g. D014) reduce
 * pay before PAYE, NAPSA and NHIMA are worked out, as unearned pay is not
 * taxable.
 *
 * Penny-adjustment strategy
 * ─────────────────────────
 * The old approach mutated $basic after allowances were already computed as
 * percentages of it. Reducing basic by K 0.01 also shrank housing/lunch/
 * transport proportionally, so the net correction overshot and produced a
 * K 0.01 residual in the opposite direction.
 *
 * Fix: basic and all allowances are frozen after rounding. Any sub-K-0.05
 * residual between computedNet and targetNet is absorbed by a standalone
 * "Rounding" item (SYS_PENNY) that carries no tax or allowance side-effects.
 * It is written on the payslip so the lines always add up to the net pay.
 */
class PayrollEngine
{
    // ── Internal state ────────────────────────────────────────────────────────
    private float $targetNet = 0;
    private float $grossPay  = 0;
    private float $basicPay  = 0;
    private float $grossMult = 0;
    private float $napsaCap  = 0;

    private ?StatutoryCalculator $rates = null;

    /** Running totals of the lines written for the payslip being built. */
    private array $written = ['earning' => 0.0, 'deduction' => 0.0];

    /** Payroll rules behind this run's adjustments, by id (adjustment rules need an assignment, so loadRules skips them). */
    private Collection $adjustmentRules;

    private Collection $allRules;
    private Collection $earningRules;
    private Collection $deductionRules;
    private Collection $systemRules;


    private int $workingDaysPerMonth;

    private function loadWorkingDaysPerMonth(Employee $employee): void
    {
        $this->workingDaysPerMonth = $employee->working_days_per_month;
    }

    // =========================================================================
    // PUBLIC ENTRY POINT
    // =========================================================================
    public function build(Payroll $payroll): Payroll
    {
        $employee        = $payroll->employee;
        $this->targetNet = (float) ($employee->net_salary ?? 0);

        if ($this->targetNet <= 0) {
            Log::warning("PayrollEngine: Employee {$employee->id} has zero target net — skipped.");
            return $payroll;
        }

        // 1. Load rules and the statutory rates for this pay period
        $this->loadRules();
        $this->applyEmployeePayStructure($employee);
        $this->loadWorkingDaysPerMonth($employee);
        $period      = $payroll->pay_period ?: $payroll->run?->period;
        $this->rates = StatutoryRates::forPeriod($period);
        $rateSetId   = StatutoryRates::setFor($period)?->id;

        // 2. Load per-employee data
        $assignments    = $this->loadAssignments($employee->id);
        $runAdjustments = $this->loadAdjustments($payroll->payroll_run_id, $employee->id);
        $this->adjustmentRules = $this->loadAdjustmentRules($runAdjustments);

        // 3. Gross multiplier + NAPSA cap
        $this->grossMult = $this->computeGrossMultiplier();
        $this->napsaCap  = $this->loadNapsaCap();

        // 4. Solve built-in gross via bisection
        $this->grossPay = $this->solveGross($assignments);
        $this->basicPay = $this->grossMult > 0
            ? $this->grossPay / $this->grossMult
            : $this->grossPay;

        // 5. Partition earnings by tax profile
        [$rulesTaxable, $rulesNapsaOnly, $rulesNonTaxable] = $this->partitionRuleEarnings();
        $assignmentEarnings = $this->sumAssignmentEarnings($assignments);
        [$adjTaxable, $adjNapsaOnly, $adjNonTaxable]       = $this->partitionAdjustmentEarnings($runAdjustments);

        // 6. Build tax bases. Days not worked come off before tax.
        $pretax    = $this->sumPreTaxDeductions($runAdjustments);
        $payeBase  = max(0.0, $this->grossPay + $rulesTaxable + $assignmentEarnings + $adjTaxable - $pretax);
        $napsaBase = $payeBase + $rulesNapsaOnly + $adjNapsaOnly;
        $nhimaBasic = $this->grossPay > 0
            ? max(0.0, $this->basicPay - $pretax * ($this->basicPay / $this->grossPay))
            : $this->basicPay;

        // 7. Statutory deductions (rates from ZamPayroll's rate set for the period)
        $paye  = $this->calculatePaye($payeBase);
        $napsa = $this->rates->napsaEmployee($napsaBase);
        $nhima = $this->rates->nhimaEmployee($nhimaBasic, $payeBase);

        // Employer costs (not deducted from the employee)
        $employerNapsa = round($this->rates->napsaEmployer($napsaBase), 2);
        $employerNhima = round($this->rates->nhimaEmployer($nhimaBasic, $payeBase), 2);
        $sdl           = round($this->rates->sdl($payeBase), 2);

        // 8. Non-statutory deductions
        $extraDeductions = $this->sumNonStatutoryDeductions($assignments, $runAdjustments);

        // 9. Round all values — basic and allowances are NOW FROZEN
        $r = $this->roundAll([
            'basic'  => $this->basicPay,
            'paye'   => $paye,
            'napsa'  => $napsa,
            'nhima'  => $nhima,
            'extraD' => $extraDeductions,
            'ruleE'  => $rulesTaxable + $rulesNapsaOnly + $rulesNonTaxable,
            'adjE'   => $adjTaxable   + $adjNapsaOnly   + $adjNonTaxable,
            'assignE'=> $assignmentEarnings,
        ]);

        // Allowances are computed ONCE from the frozen rounded basic
        $allowanceTotals = $this->resolveAllowanceTotals($r['basic']);
        $grossBuiltIn    = $r['basic'] + array_sum($allowanceTotals);

        // 10. Write the payslip lines (each rounded to the ngwee)
        $payroll->items()->delete();
        $this->written = ['earning' => 0.0, 'deduction' => 0.0];

        $this->writeBuiltInEarnings($payroll, $r['basic'], $allowanceTotals);
        $this->writeRuleEarnings($payroll);
        $this->writeAssignmentEarnings($payroll, $assignments);
        $this->writeAdjustmentEarnings($payroll, $runAdjustments);
        $this->writeStatutoryDeductions($payroll, $r['paye'], $r['napsa'], $r['nhima']);
        $this->writeNonStatutoryDeductions($payroll, $assignments, $runAdjustments);

        // 11. Totals come from the lines themselves, so the payslip always adds up.
        //     A difference of up to K 0.05 from the agreed take-home is shown as a
        //     "Rounding" line (no tax effect) instead of changing basic pay.
        $computedNet     = round($this->written['earning'] - $this->written['deduction'], 2);
        $variance        = round($this->targetNet - $computedNet, 2);
        $pennyAdjustment = 0.0;

        if ($variance !== 0.0 && abs($variance) <= 0.05) {
            $pennyAdjustment = $variance;
            $this->addItem($payroll, 'SYS_PENNY', 'Rounding', 'earning', $pennyAdjustment);
        }

        $totalEarnings   = round($this->written['earning'], 2);
        $totalDeductions = round($this->written['deduction'], 2);
        $finalNet        = round($totalEarnings - $totalDeductions, 2);

        Log::debug('PayrollEngine: penny-correction', [
            'employee_id'      => $employee->id,
            'target_net'       => $this->targetNet,
            'computed_net_pre' => $computedNet,
            'penny_adjustment' => $pennyAdjustment,
            'final_net'        => $finalNet,
            'variance'         => abs($finalNet - $this->targetNet),
        ]);

        // 14. Persist totals
        Log::info('PayrollEngine: build complete', [
            'employee_id'      => $employee->id,
            'target_net'       => $this->targetNet,
            'gross_pay'        => round($this->grossPay, 2),
            'basic_pay'        => $r['basic'],
            'paye_base'        => round($payeBase, 2),
            'napsa_base'       => round($napsaBase, 2),
            'total_earnings'   => $totalEarnings,
            'total_deductions' => $totalDeductions,
            'net_pay'          => $finalNet,
            'variance'         => abs($finalNet - $this->targetNet),
        ]);

        $payroll->update([
            'total_income'          => $totalEarnings,
            'total_deductions'      => $totalDeductions,
            'net_pay'               => $finalNet,
            'employer_napsa'        => $employerNapsa,
            'employer_nhima'        => $employerNhima,
            'sdl'                   => $sdl,
            'statutory_rate_set_id' => $rateSetId,
        ]);

        return $payroll;
    }

    // =========================================================================
    // EMPLOYEE INITIAL / DERIVED VALUES
    // (natural_gross_salary, daily_rate_salary, leave_days_value/balance seeds
    // — used by Leave, Overtime, and other modules ahead of any payroll run)
    // =========================================================================

    /**
     * Compute and persist an employee's derived salary fields from their
     * net_salary target and *standing* payroll rules/assignments — no
     * payroll run required. Safe to call when an employee is created or
     * their salary/assignments change, so leave/overtime calculations
     * always have a value to work with even before a first payroll run.
     *
     * natural_gross_salary = Basic Pay + all recurring earnings
     *                        (built-in allowances, recurring rule earnings,
     *                        recurring assignment earnings). Run-specific
     *                        one-off adjustments are intentionally excluded
     *                        — those aren't part of a "natural"/standing gross.
     *
     * daily_rate_salary    = natural_gross_salary / company.working_days_per_month
    *                        (falls back to 26 if the employee has no company
    *                        or the company hasn't set a value).
     * leave_days_value      seeded to the same daily rate, but only if HR
     *                        hasn't already set a manual override.
     * leave_days_balance     seeded to leave_days_entitled, but only if null
     *                        (i.e. never overwrites an existing balance).
     */
    public function primeEmployeeInitialValues(Employee $employee): Employee
    {
        $this->targetNet = (float) ($employee->net_salary ?? 0);

        if ($this->targetNet <= 0) {
            Log::warning("PayrollEngine::primeEmployeeInitialValues: Employee {$employee->id} has zero target net — skipped.");
            return $employee;
        }

        $this->loadRules();
        $this->applyEmployeePayStructure($employee);
        $this->loadWorkingDaysPerMonth($employee);
        $this->rates = StatutoryRates::forPeriod(now());

        $assignments = $this->loadAssignments($employee->id);

        $this->grossMult = $this->computeGrossMultiplier();
        $this->napsaCap  = $this->loadNapsaCap();

        $this->grossPay = $this->solveGross($assignments);
        $this->basicPay = $this->grossMult > 0
            ? $this->grossPay / $this->grossMult
            : $this->grossPay;

        $basic           = round($this->basicPay, 2);
        $allowanceTotals = $this->resolveAllowanceTotals($basic);
        $grossBuiltIn    = $basic + array_sum($allowanceTotals);

        [$rulesTaxable, $rulesNapsaOnly, $rulesNonTaxable] = $this->partitionRuleEarnings();
        $assignmentEarnings = $this->sumAssignmentEarnings($assignments);

        $naturalGross = round(
            $grossBuiltIn + $rulesTaxable + $rulesNapsaOnly + $rulesNonTaxable + $assignmentEarnings,
            2
        );

        $dailyRate = round($naturalGross / $this->workingDaysPerMonth, 2);

        $updates = [
            'natural_gross_salary' => $naturalGross,
            'daily_rate_salary'    => $dailyRate,
            'salary' => $basic
        ];

        // Only seed these if they haven't already been set (manually or by
        // a previous prime) — never clobber a value HR has deliberately set.
        if ($employee->leave_days_value === null) {
            $updates['leave_days_value'] = $dailyRate;
        }
        if ($employee->leave_days_balance === null) {
            $updates['leave_days_balance'] = $employee->leave_days_entitled ?? 24;
        }

        $employee->update($updates);

        Log::info('PayrollEngine: primed employee derived values', [
            'employee_id'          => $employee->id,
            'natural_gross_salary' => $naturalGross,
            'daily_rate_salary'    => $dailyRate,
            
        ]);

        return $employee->fresh();
    }

    /**
     * Bulk-prime every employee with a positive net_salary. Handy to run
     * once after installing this feature, or periodically (e.g. nightly
     * scheduled command) to keep derived values in sync with rule/
     * assignment changes.
     */
    public function primeAllEmployees(): int
    {
        $primed = 0;

        Employee::where('employment_status', 'Active')
            ->whereNotNull('net_salary')
            ->where('net_salary', '>', 0)
            ->each(function (Employee $employee) use (&$primed) {
                $this->primeEmployeeInitialValues($employee);
                $primed++;
            });

        return $primed;
    }

    // =========================================================================
    // RULE LOADING
    // =========================================================================

    private function loadRules(): void
    {
        $this->allRules = PayrollRule::where('requires_assignment', '!=', true)->get();

        $this->earningRules   = $this->allRules->where('type', 'earning')->where('active', true);
        $this->deductionRules = $this->allRules->where('type', 'deduction')->where('active', true);
        $this->systemRules    = $this->allRules->where('type', 'system');
    }

    /**
     * An employee who kept an earlier pay structure (the company changed it for
     * new hires only) has their own allowance percentages. Applied in memory for
     * this payslip only; company rules are not changed.
     */
    private function applyEmployeePayStructure(Employee $employee): void
    {
        $own = $employee->pay_structure;
        if (! is_array($own) || $own === []) {
            return;
        }

        $this->earningRules = $this->earningRules->map(function ($rule) use ($own) {
            if (array_key_exists($rule->code, $own) && $rule->formula_type === 'percentage' && $rule->applies_to === 'BASICPAY') {
                $rule = clone $rule;
                $rule->value = (float) $own[$rule->code];
            }

            return $rule;
        });
    }

    private function loadAssignments(int $employeeId): Collection
    {
        return PayrollAssignment::where('employee_id', $employeeId)->where('active', 1)->get();
    }

    private function loadAdjustmentRules(Collection $adjustments): Collection
    {
        $ids = $adjustments->pluck('payroll_rule_id')->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : PayrollRule::whereIn('id', $ids)->get()->keyBy('id');
    }

    private function adjustmentRule($adj): ?PayrollRule
    {
        return $adj->payroll_rule_id ? ($this->adjustmentRules ?? collect())->get($adj->payroll_rule_id) : null;
    }

    /** Deductions for pay not earned (days not worked): taken off before PAYE, NAPSA and NHIMA. */
    private function isPreTaxDeduction($adj): bool
    {
        $rule = $this->adjustmentRule($adj);

        return $rule && ($rule->category === 'absence' || strtoupper((string) $rule->code) === 'D014');
    }

    private function sumPreTaxDeductions(Collection $adjustments): float
    {
        $total = 0.0;
        foreach ($adjustments->where('type', 'deduction') as $adj) {
            if ($this->isPreTaxDeduction($adj)) {
                $total += (float) ($adj->value ?? 0);
            }
        }

        return $total;
    }

    private function loadAdjustments(int $runId, int $employeeId): Collection
    {
        return PayrollRunAdjustment::where('payroll_run_id', $runId)
            ->where('employee_id', $employeeId)
            ->where('active', 1)
            ->get();
    }

    // =========================================================================
    // GROSS MULTIPLIER
    // =========================================================================

    private function computeGrossMultiplier(): float
    {
        $pctSum = $this->earningRules
            ->where('affects_gross', true)
            ->where('formula_type', 'percentage')
            ->where('applies_to', 'BASICPAY')
            ->where('category', 'allowance')
            ->sum('value');

        return 1 + ($pctSum / 100);
    }

    /** NAPSA employee cap from ZamPayroll's rate set (company SYS01 values are no longer used). */
    private function loadNapsaCap(): float
    {
        return $this->rates()->napsaCap();
    }

    private function rates(): StatutoryCalculator
    {
        return $this->rates ??= StatutoryRates::forPeriod(now());
    }

    /**
     * Compute allowance line amounts from a given basic.
     * Called ONCE after rounding — never called again to avoid cascade drift.
     *
     * @return array<string, float>  [ ruleCode => roundedAmount ]
     */
    private function resolveAllowanceTotals(float $basic): array
    {
        $totals = [];
        foreach (
            $this->earningRules
                ->where('affects_gross', true)
                ->where('category', 'allowance')
            as $rule
        ) {
            if ($rule->formula_type === 'percentage' && $rule->applies_to === 'BASICPAY') {
                $totals[$rule->code] = round($basic * ($rule->value / 100), 2);
            }
        }
        return $totals;
    }

    // =========================================================================
    // BISECTION — solve Gross from target net
    // =========================================================================

    private function solveGross(Collection $assignments): float
    {
        $fixedDeductions = $assignments
            ->where('type', 'deduction')
            ->where('formula_type', 'fixed')
            ->sum('value');

        $adjustedTarget = $this->targetNet + $fixedDeductions;

        $low = $adjustedTarget;
        $high = $adjustedTarget * 3;
        $mid  = $adjustedTarget;

        for ($i = 0; $i < 60; $i++) {
            $mid    = ($low + $high) / 2;
            $netMid = $this->netOfGross($mid);

            if (abs($netMid - $adjustedTarget) < 0.0001) {
                break;
            }

            $netMid < $adjustedTarget ? $low = $mid : $high = $mid;
        }

        return $mid;
    }

    /**
     * Net produced by a gross value using statutory rules only.
     * Used exclusively during bisection — no side-effects.
     */
    private function netOfGross(float $gross): float
    {
        $basic = $this->grossMult > 0 ? $gross / $this->grossMult : $gross;
        $napsa = $this->rates()->napsaEmployee($gross);
        $nhima = $this->rates()->nhimaEmployee($basic, $gross);
        $paye  = $this->calculatePaye($gross);

        return $gross - $napsa - $nhima - $paye;
    }

    // =========================================================================
    // EARNINGS PARTITIONING
    // =========================================================================

    private function partitionRuleEarnings(): array
    {
        $taxable = $napsaOnly = $nonTax = 0;

        $additionalEarnings = $this->earningRules
            ->where('affects_gross', false)
            ->where('category', '!=', 'basic');

        foreach ($additionalEarnings as $rule) {
            $amount = $this->resolveRuleAmount($rule);
            match ($rule->tax_profile) {
                'taxable'    => $taxable   += $amount,
                'napsa_only' => $napsaOnly += $amount,
                default      => $nonTax    += $amount,
            };
        }

        return [$taxable, $napsaOnly, $nonTax];
    }

    private function sumAssignmentEarnings(Collection $assignments): float
    {
        $total = 0;
        foreach ($assignments->where('type', 'earning') as $item) {
            $total += $this->resolveAssignmentAmount($item);
        }
        return $total;
    }

    private function partitionAdjustmentEarnings(Collection $adjustments): array
    {
        $taxable = $napsaOnly = $nonTax = 0;

        foreach ($adjustments->where('type', 'earning') as $adj) {
            $amount = (float) ($adj->value ?? 0);
            // Gratuity and severance are taxed as ZamPayroll's rate set says, whatever the adjustment carries.
            $kind = StatutoryRates::TERMINATION_CODES[strtoupper((string) $this->adjustmentRule($adj)?->code)] ?? null;
            $profile = $kind ? $this->rates()->terminationProfile($kind) : null;
            if ($profile !== null) {
                match ($profile) {
                    'taxable'    => $taxable   += $amount,
                    'napsa_only' => $napsaOnly += $amount,
                    default      => $nonTax    += $amount,
                };
            } elseif ($adj->isPAYEable()) {
                $taxable   += $amount;
            } elseif ($adj->isNAPSAable()) {
                $napsaOnly += $amount;
            } else {
                $nonTax    += $amount;
            }
        }

        return [$taxable, $napsaOnly, $nonTax];
    }

    // =========================================================================
    // DEDUCTION HELPERS
    // =========================================================================

    private function sumNonStatutoryDeductions(
        Collection $assignments,
        Collection $adjustments
    ): float {
        $total = 0;

        foreach ($this->companyDeductionRules() as $rule) {
            $total += $this->resolveRuleAmount($rule);
        }
        foreach ($assignments->where('type', 'deduction') as $item) {
            $total += $this->resolveAssignmentAmount($item);
        }
        foreach ($adjustments->where('type', 'deduction') as $adj) {
            $total += (float) ($adj->value ?? 0);
        }

        return $total;
    }

    // =========================================================================
    // WRITE HELPERS
    // =========================================================================

    private function writeBuiltInEarnings(Payroll $payroll, float $basic, array $allowanceTotals): void
    {
        $basicRule = $this->earningRules->where('category', 'basic')->first();
        $this->addItem($payroll, $basicRule?->code ?? 'P00', $basicRule?->name ?? 'Basic Pay', 'earning', $basic);

        foreach ($this->earningRules->where('affects_gross', true)->where('category', 'allowance') as $rule) {
            $this->addItem($payroll, $rule->code, $rule->name, 'earning', $allowanceTotals[$rule->code] ?? 0);
        }
    }

    private function writeRuleEarnings(Payroll $payroll): void
    {
        foreach (
            $this->earningRules->where('affects_gross', false)->where('category', '!=', 'basic')
            as $rule
        ) {
            $this->addItem($payroll, $rule->code, $rule->name, 'earning', round($this->resolveRuleAmount($rule), 2));
        }
    }

    private function writeAssignmentEarnings(Payroll $payroll, Collection $assignments): void
    {
        foreach ($assignments->where('type', 'earning') as $item) {
            $this->addItem($payroll, strtoupper($item->name), $item->name, 'earning',
                round($this->resolveAssignmentAmount($item), 2));
        }
    }

    private function writeAdjustmentEarnings(Payroll $payroll, Collection $adjustments): void
    {
        foreach ($adjustments->where('type', 'earning') as $adj) {

            // log all fields for $adj
            try {
                \Log::info('adj: ' . json_encode($adj));
            } catch (\Throwable $e) {
                // fallback to print_r if json_encode fails
                \Log::info('adj: ' . print_r($adj, true));
            }

            $rule = PayrollRule::where('id', $adj->payroll_rule_id)->first();


            // One-off adjustments may have no rule (e.g. overtime pulled in automatically).
            $this->addItem($payroll, $rule?->code ?? ($adj->overtime_request_id ? 'OVERTIME' : 'ADJ'), $adj->name, 'earning',
                round((float) ($adj->value ?? 0), 2));
        }
    }

    /**
     * PAYE, NAPSA and NHIMA always go on the payslip, even if a company rule was
     * switched off or deleted — they are the law, not a company choice. The
     * company's rule only supplies the code and name shown.
     */
    private function writeStatutoryDeductions(Payroll $payroll, float $paye, float $napsa, float $nhima): void
    {
        $lines = [
            'tax'     => ['D00', 'PAYE',  $paye],
            'pension' => ['D01', 'NAPSA', $napsa],
            'health'  => ['D02', 'NHIMA', $nhima],
        ];
        $companyRules = $this->allRules->where('type', 'deduction');

        foreach ($lines as $category => [$code, $name, $amount]) {
            $rule = $companyRules->firstWhere('code', $code)
                ?? $companyRules->where('is_statutory', true)->firstWhere('category', $category);
            $this->addItem($payroll, $rule?->code ?? $code, $rule?->name ?? $name, 'deduction', $amount);
        }
    }

    /** Company deduction rules that are not PAYE, NAPSA or NHIMA. */
    private function companyDeductionRules(): Collection
    {
        return $this->deductionRules
            ->where('is_statutory', false)
            ->reject(fn ($rule) => StatutoryRates::isLockedCode($rule->code));
    }

    private function writeNonStatutoryDeductions(
        Payroll    $payroll,
        Collection $assignments,
        Collection $adjustments
    ): void {
        foreach ($this->companyDeductionRules() as $rule) {
            $this->addItem($payroll, $rule->code, $rule->name, 'deduction',
                round($this->resolveRuleAmount($rule), 2));
        }
        foreach ($assignments->where('type', 'deduction') as $item) {
            $this->addItem($payroll, strtoupper($item->name), $item->name, 'deduction',
                round($this->resolveAssignmentAmount($item), 2));
        }
        foreach ($adjustments->where('type', 'deduction') as $adj) {
            $rule = PayrollRule::where('id', $adj->payroll_rule_id)->first();

            $this->addItem($payroll, $rule?->code ?? 'ADJ', $adj->name, 'deduction',
                round((float) ($adj->value ?? 0), 2));
        }
    }

    // =========================================================================
    // AMOUNT RESOLVERS
    // =========================================================================

    private function resolveRuleAmount(PayrollRule $rule): float
    {
        if ($rule->formula_type === 'fixed') {
            return (float) $rule->value;
        }

        if ($rule->formula_type === 'percentage') {
            $base = match ($rule->applies_to) {
                'BASICPAY' => $this->basicPay,
                'GROSSPAY' => $this->grossPay,
                default    => $this->grossPay,
            };
            return $base * ($rule->value / 100);
        }

        return 0;
    }

    private function resolveAssignmentAmount(PayrollAssignment $item): float
    {
        if ($item->formula_type === 'fixed') {
            return (float) $item->value;
        }

        if ($item->formula_type === 'percentage') {
            $base = match ($item->applies_to ?? 'GROSSPAY') {
                'BASICPAY' => $this->basicPay,
                default    => $this->grossPay,
            };
            return $base * ($item->value / 100);
        }

        return 0;
    }

    // =========================================================================
    // ZRA PAYE — progressive bands from ZamPayroll's rate set for the period
    // =========================================================================

    /** @param string|\Carbon\CarbonInterface|null $period  defaults to the payroll being built, else this month */
    public function calculatePaye(float $gross, $period = null): float
    {
        $rates = $period !== null ? StatutoryRates::forPeriod($period) : $this->rates();

        return $rates->paye($gross);
    }

    // =========================================================================
    // UTILITY
    // =========================================================================

    private function roundAll(array $values): array
    {
        return array_map(fn(float $v) => round($v, 2), $values);
    }

    private function addItem(
        Payroll $payroll,
        string  $code,
        string  $description,
        string  $type,
        float   $amount
    ): PayrollItem {
        $amount = round($amount, 2);
        $this->written[$type] = ($this->written[$type] ?? 0.0) + $amount;

        return PayrollItem::create([
            'payroll_id'  => $payroll->id,
            'code'        => $code,
            'description' => $description,
            'type'        => $type,
            'amount'      => $amount,
        ]);
    }
}
