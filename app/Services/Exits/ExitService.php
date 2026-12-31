<?php

namespace App\Services\Exits;

use App\Models\Employee;
use App\Models\ExitCase;
use App\Models\GratuityAccrual;
use App\Models\Loan;
use App\Models\PayAdvance;
use App\Models\Payroll;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\User;
use App\Services\DefaultPayrollRules;
use App\Services\LeaveDayCalculator;
use App\Services\LoanRepaymentService;
use App\Services\PayOnDemand\PayOnDemandService;
use App\Services\PayrollEngine;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exits and final pay.
 *
 *  start → calculate (leave payout, notice, gratuity, redundancy, unworked days, loans)
 *        → HR adjusts lines → approve (a second person)
 *        → the approved lines go into the payroll run for the last working month
 *        → run approved: the case closes, the employee is marked as left,
 *          gratuity is marked paid and the leave balance is cleared.
 *  Unlocking that run puts everything back.
 *
 * Amounts are before PAYE/NAPSA/NHIMA: tax is worked out by the payroll engine
 * using each line's payroll rule (and its tax profile).
 */
class ExitService
{
    public function __construct(private GratuityService $gratuity)
    {
    }

    /* ================================================================== */
    /*  Lifecycle                                                           */
    /* ================================================================== */

    public function start(Employee $employee, array $data, User $by): ExitCase
    {
        if (strtolower((string) $employee->employment_status) !== 'active') {
            throw ValidationException::withMessages(['employee' => $employee->full_name . ' is not active.']);
        }
        if ($employee->openExitCase()) {
            throw ValidationException::withMessages(['employee' => 'There is already an open exit for ' . $employee->full_name . '.']);
        }
        $data = $this->validateFacts($data, $employee);

        $case = DB::transaction(function () use ($employee, $data, $by) {
            $case = ExitCase::create($data + [
                'employee_id' => $employee->id,
                'status'      => 'draft',
                'created_by'  => $by->id,
                'checklist'   => collect(ExitCase::DEFAULT_CHECKLIST)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'done' => false])->values()->all(),
            ]);
            $this->calculate($case);
            Audit::record('exit.started', $case, $employee->full_name . ': ' . strtolower($case->reasonLabel()) . ', last working day ' . $case->last_working_day->format('j M Y'), [], $employee->company_id);

            return $case;
        });

        return $case->fresh();
    }

    /** Change the facts (dates, reason, notice, options) of a draft and recalculate. */
    public function updateFacts(ExitCase $case, array $data): ExitCase
    {
        $this->guardDraft($case);
        $case->fill($this->validateFacts($data, $case->employee))->save();

        return $this->calculate($case);
    }

    /**
     * HR edits to the calculated lines: amounts (kept on recalculation), include/exclude,
     * and extra lines (e.g. company property not returned, ex-gratia).
     *
     * @param array<string, array{amount?: mixed, include?: mixed}> $edits keyed by line key
     * @param array<int, array{label: string, type: string, amount: mixed, tax_profile?: string}> $extra
     */
    public function updateLines(ExitCase $case, array $edits, array $extra = []): ExitCase
    {
        $this->guardDraft($case);
        $lines = collect($case->lines())->map(function ($line) use ($edits) {
            if (! isset($edits[$line['key']]) || ! empty($line['auto'])) {
                return $line;
            }
            $e = $edits[$line['key']];
            $line['include'] = filter_var($e['include'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (isset($e['amount']) && $e['amount'] !== '' && abs(round((float) $e['amount'], 2) - (float) $line['amount']) > 0.004) {
                $line['amount'] = max(0, round((float) $e['amount'], 2));
                $line['override'] = true;
            }

            return $line;
        })->filter(fn ($l) => empty($l['custom']) || ($l['include'] ?? true) || isset($edits[$l['key']]['keep']))->values()->all();

        foreach ($extra as $x) {
            $label = trim((string) ($x['label'] ?? ''));
            $amount = round((float) ($x['amount'] ?? 0), 2);
            if ($label === '' || $amount <= 0) {
                continue;
            }
            $type = ($x['type'] ?? 'earning') === 'deduction' ? 'deduction' : 'earning';
            $lines[] = [
                'key' => 'custom_' . substr(md5($label . microtime()), 0, 8), 'label' => mb_substr($label, 0, 120), 'type' => $type,
                'amount' => $amount, 'code' => null,
                'tax_profile' => $type === 'earning' ? (in_array($x['tax_profile'] ?? '', ['taxable', 'napsa_only', 'non_taxable'], true) ? $x['tax_profile'] : 'taxable') : null,
                'basis' => 'Added by HR', 'include' => true, 'custom' => true, 'override' => true,
            ];
        }

        $case->settlement = array_merge($case->settlement ?? [], ['lines' => $lines]);
        $this->totals($case);
        $case->save();

        return $case;
    }

    public function approve(ExitCase $case, User $by, ?string $comment = null): ExitCase
    {
        DB::transaction(function () use (&$case, $by, $comment) {
            $case = ExitCase::query()->whereKey($case->id)->lockForUpdate()->firstOrFail();
            if ($case->status !== 'draft') {
                throw ValidationException::withMessages(['exit' => 'This exit is already ' . strtolower($case->statusLabel()) . '.']);
            }
            if (! $this->canApprove($by, $case)) {
                throw ValidationException::withMessages(['exit' => 'Someone other than the person who prepared this exit needs to approve it.']);
            }
            $this->calculate($case); // amounts are refreshed one last time (loan balances, leave)
            $case->forceFill(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(),
                'notes' => trim(($case->notes ? $case->notes . "\n" : '') . ($comment ? 'Approval note: ' . $comment : '')) ?: null])->save();
            Audit::record('exit.approved', $case, $case->employee->full_name . ': final pay approved (K ' . number_format($case->netBeforeTax(), 2) . ' before tax)', [], $case->company_id);
        });

        return $case;
    }

    /** Approved but not yet paid: back to draft for changes. */
    public function reopen(ExitCase $case, User $by): ExitCase
    {
        if (! in_array($case->status, ['approved', 'in_payroll'], true)) {
            throw ValidationException::withMessages(['exit' => 'Only an approved exit that hasn\'t been paid can be reopened.']);
        }
        if ($case->run && ! $case->run->isEditable()) {
            throw ValidationException::withMessages(['exit' => 'The payroll with this final pay is waiting for approval or locked. Recall or unlock it first.']);
        }
        DB::transaction(function () use ($case, $by) {
            $this->detachFromRun($case);
            $case->forceFill(['status' => 'draft', 'approved_by' => null, 'approved_at' => null, 'payroll_run_id' => null])->save();
            Audit::record('exit.reopened', $case, $case->employee->full_name . ': final pay reopened for changes by ' . $by->name, [], $case->company_id);
        });

        return $case->fresh();
    }

    public function cancel(ExitCase $case, User $by, ?string $reason = null): ExitCase
    {
        if (! $case->isOpen()) {
            throw ValidationException::withMessages(['exit' => 'This exit is already ' . strtolower($case->statusLabel()) . '.']);
        }
        if ($case->run && ! $case->run->isEditable()) {
            throw ValidationException::withMessages(['exit' => 'The payroll with this final pay is waiting for approval or locked. Recall or unlock it first.']);
        }
        DB::transaction(function () use ($case, $by, $reason) {
            $this->detachFromRun($case);
            $case->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => $reason, 'payroll_run_id' => null])->save();
            Audit::record('exit.cancelled', $case, $case->employee->full_name . ': exit cancelled' . ($reason ? " — {$reason}" : ''), [], $case->company_id);
        });

        return $case->fresh();
    }

    public function toggleChecklist(ExitCase $case, string $key, bool $done): ExitCase
    {
        $list = collect($case->checklist ?? [])->map(fn ($i) => $i['key'] === $key ? array_merge($i, ['done' => $done, 'at' => $done ? now()->toDateTimeString() : null, 'by' => $done ? auth()->user()?->name : null]) : $i)->all();
        $case->forceFill(['checklist' => $list])->save();

        return $case;
    }

    public function addChecklistItem(ExitCase $case, string $label): ExitCase
    {
        $list = $case->checklist ?? [];
        $list[] = ['key' => 'c' . substr(md5($label . microtime()), 0, 6), 'label' => mb_substr(trim($label), 0, 150), 'done' => false];
        $case->forceFill(['checklist' => $list])->save();

        return $case;
    }

    public function canApprove(User $user, ExitCase $case): bool
    {
        return $case->status === 'draft' && $user->hasPermission('exits.approve')
            && ((int) $case->created_by !== (int) $user->id || $user->isCompanyAdmin());
    }

    /* ================================================================== */
    /*  Calculation                                                          */
    /* ================================================================== */

    public function calculate(ExitCase $case): ExitCase
    {
        $e = $case->employee()->first();
        if ((float) ($e->salary ?? 0) <= 0 || (float) ($e->natural_gross_salary ?? 0) <= 0) {
            try {
                $e = (new PayrollEngine())->primeEmployeeInitialValues($e);
            } catch (\Throwable $ex) {
                report($ex);
            }
        }

        $lwd = $case->last_working_day->copy();
        $basic = round((float) ($e->salary ?? 0), 2);
        $gross = round((float) ($e->natural_gross_salary ?: $basic), 2);
        $daily = round((float) ($e->daily_rate_salary ?: ($gross / max(1, $e->working_days_per_month))), 2);
        $noticeDay = round($gross / 30, 2);
        $start = $e->contract_start?->copy();
        $years = $start && $start->lte($lwd) ? (int) floor($start->diffInYears($lwd)) : 0;
        $leaving = ! $case->keeps_employment;

        $lines = [];
        $facts = ['basic' => $basic, 'gross' => $gross, 'daily_rate' => $daily, 'notice_day' => $noticeDay, 'years' => $years,
            'service_from' => $start?->toDateString(), 'computed_at' => now()->toDateTimeString()];

        // 1. Days after the last working day in the final month.
        if ($leaving && $case->prorate_final_month && $lwd->lt($lwd->copy()->endOfMonth()->startOfDay())) {
            $calc = new LeaveDayCalculator($e);
            $after = (int) $calc->businessDays($lwd->copy()->addDay(), $lwd->copy()->endOfMonth());
            if ($after > 0) {
                $lines[] = $this->line('unworked', 'Days not worked after ' . $lwd->format('j M'), 'deduction', $after * $daily, 'D014', null,
                    "{$after} working day(s) × K " . number_format($daily, 2) . ' daily rate');
            }
            $facts['days_after'] = $after;
        }

        // 2. Leave not taken.
        if ($leaving) {
            $days = $case->leave_days !== null ? (float) $case->leave_days : (float) ($e->leave_days_balance ?? 0);
            $value = round((float) ($e->leave_days_value ?: $daily), 2);
            $facts['leave_days'] = $days;
            if ($days > 0) {
                $lines[] = $this->line('leave', 'Leave days not taken', 'earning', $days * $value, 'E018', null,
                    $this->num($days) . ' day(s) × K ' . number_format($value, 2) . ($case->leave_days !== null ? ' (days set by HR)' : ' (current leave balance)'));
            } elseif ($days < 0) {
                $lines[] = $this->line('leave_advance', 'Leave taken in advance', 'deduction', abs($days) * $value, null, null,
                    $this->num(abs($days)) . ' day(s) taken beyond the balance × K ' . number_format($value, 2), false);
            }
        }

        // 3. Notice.
        if ($leaving) {
            $required = (int) ($case->notice_days_required ?? 0);
            $served = (int) ($case->notice_days_served ?? 0);
            $short = max(0, $required - $served);
            $facts['notice_short'] = $short;
            if ($short > 0 && in_array($case->reason, ExitCase::EMPLOYER_ENDS, true)) {
                $lines[] = $this->line('notice_pay', 'Pay in lieu of notice', 'earning', $short * $noticeDay, 'E020', null,
                    "{$short} day(s) of notice not worked × K " . number_format($noticeDay, 2) . ' (monthly pay ÷ 30)');
            } elseif ($short > 0 && $case->reason === 'resignation') {
                $lines[] = $this->line('notice_recovery', 'Notice not served', 'deduction', $short * $noticeDay, 'D011', null,
                    "{$short} day(s) short × K " . number_format($noticeDay, 2) . ' — only if the contract allows the company to recover it', false);
            }
        }

        // 4. Gratuity (fixed-term contracts).
        $settings = $this->gratuity->settings($e->company_id);
        if ($this->gratuity->isEligible($e, $settings)) {
            $accrued = $this->gratuity->balance($e);
            $summary = $this->gratuity->summary($e, $settings);
            $finalPeriod = $lwd->format('Y-m');
            $monthRecorded = GratuityAccrual::where('employee_id', $e->id)->where('period', $finalPeriod)->exists();
            $currentMonth = 0.0;
            if (! $monthRecorded) {
                $fraction = 1.0;
                if ($leaving && $case->prorate_final_month) {
                    $calc ??= new LeaveDayCalculator($e);
                    $all = max(1, (int) $calc->businessDays($lwd->copy()->startOfMonth(), $lwd->copy()->endOfMonth()));
                    $worked = (int) $calc->businessDays($lwd->copy()->startOfMonth(), $lwd);
                    $fraction = min(1, $worked / $all);
                }
                $currentMonth = round($basic * $settings['rate'] / 100 * $fraction, 2);
            }
            $facts['gratuity_current_month'] = $currentMonth;
            $facts['gratuity_period'] = $finalPeriod;
            if ($accrued + $currentMonth > 0) {
                $lines[] = $this->line('gratuity', 'Gratuity', 'earning', $accrued + $currentMonth, 'E017', null,
                    'K ' . number_format($accrued, 2) . ' recorded over ' . $summary['months_recorded'] . ' month(s)'
                    . ($currentMonth > 0 ? ' + K ' . number_format($currentMonth, 2) . ' for ' . $lwd->format('F Y') : '')
                    . ' (' . $this->num($settings['rate']) . '% of basic pay)');
            }
            if ($summary['months_missing'] > 0) {
                $lines[] = $this->line('gratuity_missing', 'Gratuity for months not recorded', 'earning', $summary['estimate_missing'], 'E017', null,
                    $summary['months_missing'] . ' month(s) of the contract have no payslip in ZamPayroll — estimated at today\'s basic. Check against your old records, or add an opening balance under Gratuity.');
            }
        }

        // 5. Severance: redundancy, death in service, medical discharge.
        if (isset(ExitCase::SEVERANCE_MONTHS[$case->reason])) {
            $months = ExitCase::SEVERANCE_MONTHS[$case->reason];
            $lines[] = $this->line('severance', $case->reason === 'redundancy' ? 'Redundancy pay' : 'Severance pay', 'earning', $months * $years * $basic, 'E021', null,
                "{$months} months' basic × {$years} completed year(s) × K " . number_format($basic, 2)
                . ($years === 0 ? ' — less than one completed year, adjust if your policy pays part-years' : '') . ' (Employment Code Act s.54)');
        }

        // 6. Money owed to the company — recovered by their own modules in the same payroll.
        if ($leaving && $case->recover_loans) {
            foreach (Loan::where('employee_id', $e->id)->where('status', 'active')->whereNotNull('disbursed_at')->where('balance', '>', 0)->get() as $loan) {
                $lines[] = $this->line('loan_' . $loan->id, 'Loan balance', 'deduction', (float) $loan->balance, 'D_LOAN', null,
                    'Whole balance of the loan paid out ' . $loan->disbursed_at->format('j M Y') . ' is recovered from final pay', true, true);
            }
        }
        foreach (PayAdvance::where('employee_id', $e->id)->where('status', 'paid')->get() as $adv) {
            $lines[] = $this->line('advance_' . $adv->id, 'Pay on demand drawn', 'deduction', $adv->recoveryAmount(), 'D012', null,
                'Paid ' . $adv->disbursed_at?->format('j M Y') . ' — recovered automatically', true, true);
        }

        // Keep HR's edits: overridden amounts, include/exclude choices and extra lines.
        $previous = collect($case->lines())->keyBy('key');
        $lines = collect($lines)->map(function ($l) use ($previous) {
            $p = $previous->get($l['key']);
            if ($p && empty($l['auto'])) {
                $l['include'] = (bool) ($p['include'] ?? $l['include']);
                if (! empty($p['override'])) {
                    $l['calculated'] = $l['amount'];
                    $l['amount'] = (float) $p['amount'];
                    $l['override'] = true;
                }
            }

            return $l;
        })->concat($previous->filter(fn ($p) => ! empty($p['custom']))->values())->values()->all();

        $case->settlement = ['lines' => $lines, 'facts' => $facts];
        $this->totals($case);
        $case->save();

        return $case;
    }

    /* ================================================================== */
    /*  Payroll integration                                                  */
    /* ================================================================== */

    /**
     * Called for every employee BEFORE the engine builds their payslip (HrActions::generatePayroll).
     * Puts an approved final pay into the run for the month of the last working day (or the
     * first run after it). Loans being recovered are switched to "whole balance this month".
     */
    public function syncIntoPayroll(PayrollRun $run, int $employeeId): void
    {
        PayrollRunAdjustment::where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->whereNotNull('exit_case_id')->delete();

        $periodEnd = $run->period_date?->copy()->endOfMonth();
        $case = $periodEnd ? ExitCase::where('employee_id', $employeeId)->whereIn('status', ['approved', 'in_payroll'])
            ->whereDate('last_working_day', '<=', $periodEnd)
            ->where(fn ($q) => $q->whereNull('payroll_run_id')->orWhere('payroll_run_id', $run->id)
                ->orWhereNotIn('payroll_run_id', PayrollRun::query()->select('id')))
            ->latest('id')->first() : null;

        // A case that pointed at this run but no longer belongs here goes back to "approved".
        ExitCase::where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->where('status', 'in_payroll')
            ->when($case, fn ($q) => $q->where('id', '!=', $case->id))
            ->update(['status' => 'approved', 'payroll_run_id' => null]);

        if (! $case) {
            return;
        }

        foreach ($case->lines() as $l) {
            if (empty($l['include']) || ! empty($l['auto']) || (float) $l['amount'] <= 0) {
                continue;
            }
            $rule = $l['code'] ? DefaultPayrollRules::ensure($l['code']) : null;
            PayrollRunAdjustment::create([
                'payroll_run_id'  => $run->id,
                'employee_id'     => $employeeId,
                'payroll_rule_id' => $rule?->id,
                'exit_case_id'    => $case->id,
                'name'            => $l['label'],
                'type'            => $l['type'],
                'formula_type'    => 'fixed',
                'value'           => round((float) $l['amount'], 2),
                'tax_profile'     => $l['type'] === 'earning' ? ($l['tax_profile'] ?? $rule?->tax_profile ?? 'taxable') : null,
                'active'          => true,
            ]);
        }

        // Loans: recover the whole balance in this payroll (remember how they were, to undo).
        $state = $case->previous_state ?? [];
        if (! $case->keeps_employment && $case->recover_loans) {
            foreach (Loan::where('employee_id', $employeeId)->where('status', 'active')->whereNotNull('disbursed_at')->get() as $loan) {
                if ($loan->payment_plan !== 'once_off') {
                    $state['loans'][$loan->id] ??= ['payment_plan' => $loan->payment_plan, 'next_deduction_date' => $loan->next_deduction_date?->toDateString()];
                    $loan->forceFill(['payment_plan' => 'once_off', 'next_deduction_date' => $run->period_date->copy()->startOfMonth()->toDateString()])->save();
                }
            }
        }

        $case->forceFill(['status' => 'in_payroll', 'payroll_run_id' => $run->id, 'previous_state' => $state ?: null])->save();
    }

    /** Payroll approved: close the cases it paid. Runs after GratuityService::recordForRun(). */
    public function onRunLocked(PayrollRun $run): void
    {
        foreach (ExitCase::with('employee')->where('payroll_run_id', $run->id)->where('status', 'in_payroll')->get() as $case) {
            $e = $case->employee;
            $state = $case->previous_state ?? [];
            $state['employee'] = $e->only(['employment_status', 'exit_date', 'exit_reason', 'leave_days_balance', 'contract_start', 'contract_end']);
            $state['employee']['contract_start'] = $e->contract_start?->toDateString();
            $state['employee']['contract_end'] = $e->contract_end?->toDateString();
            $state['employee']['exit_date'] = $e->exit_date?->toDateString();

            // This month's gratuity accrual is the (possibly part-month) amount that was paid.
            $facts = $case->settlement['facts'] ?? [];
            $payroll = Payroll::where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();
            if ($payroll && isset($facts['gratuity_current_month'])) {
                GratuityAccrual::where('payroll_id', $payroll->id)->update(['amount' => $facts['gratuity_current_month']]);
            }
            $gratuityPaid = collect($case->lines())->whereIn('key', ['gratuity', 'gratuity_missing'])->where('include', true)->isNotEmpty();
            if ($gratuityPaid) {
                GratuityAccrual::where('employee_id', $e->id)->where('status', 'accrued')
                    ->update(['status' => 'paid', 'exit_case_id' => $case->id, 'paid_at' => now()]);
            }

            if ($case->keeps_employment) {
                $e->forceFill(['contract_start' => $case->last_working_day->copy()->addDay(), 'contract_end' => $case->renewal_end ?? $e->contract_end])->save();
            } else {
                $leavePaid = collect($case->lines())->whereIn('key', ['leave', 'leave_advance'])->where('include', true)->isNotEmpty();
                $e->forceFill(array_filter([
                    'employment_status'  => 'Terminated',
                    'exit_date'          => $case->last_working_day->toDateString(),
                    'exit_reason'        => $case->reason,
                    'leave_days_balance' => $leavePaid ? 0 : null,
                ], fn ($v) => $v !== null))->save();
            }

            $checklist = collect($case->checklist ?? [])->map(fn ($i) => $i['key'] === 'settlement' ? array_merge($i, ['done' => true, 'at' => now()->toDateTimeString(), 'by' => 'Payroll approval']) : $i)->all();
            $case->forceFill(['status' => 'paid', 'closed_at' => now(), 'previous_state' => $state, 'checklist' => $checklist])->save();
            Audit::record('exit.paid', $case, $e->full_name . ': final pay approved in ' . $run->displayName() . ($case->keeps_employment ? ' (contract renewed)' : ' — marked as left'), [], $case->company_id);
        }
    }

    /** Payroll unlocked: reopen the cases it paid and put the employee back as they were. */
    public function onRunUnlocked(PayrollRun $run): void
    {
        foreach (ExitCase::with('employee')->where('payroll_run_id', $run->id)->where('status', 'paid')->get() as $case) {
            $before = $case->previous_state['employee'] ?? null;
            if ($before && $case->employee) {
                $case->employee->forceFill($before)->save();
            }
            GratuityAccrual::where('exit_case_id', $case->id)->update(['status' => 'accrued', 'exit_case_id' => null, 'paid_at' => null]);
            $state = $case->previous_state ?? [];
            unset($state['employee']);
            $case->forceFill(['status' => 'in_payroll', 'closed_at' => null, 'previous_state' => $state ?: null])->save();
        }
    }

    /* ================================================================== */

    /** Default notice from the Employment Code Act when the contract doesn't say: 24h / 14 days / 30 days. */
    public function defaultNoticeDays(Employee $e, Carbon $lastDay): int
    {
        if ($e->probation_end && $e->probation_end->gte($lastDay)) {
            return 1;
        }
        $months = $e->contract_start ? $e->contract_start->diffInMonths($lastDay) : 12;

        return $months < 1 ? 1 : ($months < 3 ? 14 : 30);
    }

    private function validateFacts(array $data, Employee $employee): array
    {
        $reason = $data['reason'] ?? null;
        if (! isset(ExitCase::REASONS[$reason])) {
            throw ValidationException::withMessages(['reason' => 'Choose why the employment is ending.']);
        }
        try {
            $lwd = Carbon::parse($data['last_working_day'] ?? '');
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['last_working_day' => 'Enter the last working day.']);
        }
        $notice = ! empty($data['notice_given_on']) ? Carbon::parse($data['notice_given_on']) : null;
        if ($notice && $notice->gt($lwd)) {
            throw ValidationException::withMessages(['notice_given_on' => 'Notice is given on or before the last working day.']);
        }
        if ($employee->contract_start && $lwd->lt($employee->contract_start)) {
            throw ValidationException::withMessages(['last_working_day' => 'The last working day is before the start date.']);
        }
        $renewal = $reason === 'contract_renewal';
        $required = isset($data['notice_days_required']) && $data['notice_days_required'] !== '' ? (int) $data['notice_days_required'] : $this->defaultNoticeDays($employee, $lwd);
        $served = isset($data['notice_days_served']) && $data['notice_days_served'] !== '' ? (int) $data['notice_days_served'] : ($notice ? (int) $notice->diffInDays($lwd) : 0);

        return [
            'reason'               => $reason,
            'last_working_day'     => $lwd->toDateString(),
            'notice_given_on'      => $notice?->toDateString(),
            'notice_days_required' => in_array($reason, ['contract_end', 'contract_renewal', 'death'], true) ? 0 : max(0, $required),
            'notice_days_served'   => max(0, $served),
            'keeps_employment'     => $renewal,
            'renewal_end'          => $renewal && ! empty($data['renewal_end']) ? Carbon::parse($data['renewal_end'])->toDateString() : null,
            'prorate_final_month'  => $renewal ? false : filter_var($data['prorate_final_month'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'leave_days'           => isset($data['leave_days']) && $data['leave_days'] !== '' ? round((float) $data['leave_days'], 2) : null,
            'recover_loans'        => filter_var($data['recover_loans'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'notes'                => isset($data['notes']) ? (trim((string) $data['notes']) ?: null) : null,
        ];
    }

    private function guardDraft(ExitCase $case): void
    {
        if (! $case->isEditable()) {
            throw ValidationException::withMessages(['exit' => 'This exit is ' . strtolower($case->statusLabel()) . '. Reopen it to make changes.']);
        }
    }

    /** Take the final pay out of an unapproved run and give loans their old schedule back. */
    private function detachFromRun(ExitCase $case): void
    {
        foreach (($case->previous_state['loans'] ?? []) as $loanId => $old) {
            $loan = Loan::find($loanId);
            if ($loan && $loan->status === 'active') {
                $loan->forceFill(['payment_plan' => $old['payment_plan'], 'next_deduction_date' => $old['next_deduction_date']])->save();
            }
        }
        $state = $case->previous_state ?? [];
        unset($state['loans']);
        $case->previous_state = $state ?: null;

        if ($case->payroll_run_id) {
            PayrollRunAdjustment::where('exit_case_id', $case->id)->delete();
            $run = PayrollRun::find($case->payroll_run_id);
            $payroll = $run ? Payroll::where('payroll_run_id', $run->id)->where('employee_id', $case->employee_id)->first() : null;
            if ($run && $run->isEditable() && $payroll) {
                app(LoanRepaymentService::class)->syncForEmployee($run, $case->employee_id);
                app(PayOnDemandService::class)->syncIntoPayroll($run, $case->employee_id);
                app(PayrollEngine::class)->build($payroll);
            }
        }
        $case->save();
    }

    private function totals(ExitCase $case): void
    {
        $in = collect($case->lines())->where('include', true);
        $case->total_earnings = round((float) $in->where('type', 'earning')->sum('amount'), 2);
        $case->total_deductions = round((float) $in->where('type', 'deduction')->sum('amount'), 2);
    }

    private function line(string $key, string $label, string $type, float $amount, ?string $code, ?string $taxProfile, string $basis, bool $include = true, bool $auto = false): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'amount' => round(max(0, $amount), 2), 'code' => $code,
            'tax_profile' => $taxProfile, 'basis' => $basis, 'include' => $include, 'auto' => $auto];
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.');
    }
}
