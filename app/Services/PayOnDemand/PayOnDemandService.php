<?php

namespace App\Services\PayOnDemand;

use App\Models\Company;
use App\Models\Employee;
use App\Models\PayAdvance;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\User;
use App\Services\DefaultPayrollRules;
use App\Services\LeaveDayCalculator;
use App\Support\Audit;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pay on demand (earned wage access).
 *
 * During the month an employee can draw part of the take-home pay they have ALREADY earned
 * (working days so far ÷ working days in the month), up to a limit the company sets. It is not
 * a loan: there is no interest and nothing carries over — the amount simply comes off that
 * month's payslip. Approval and payout are separate, recorded steps (like loans), and payout
 * needs someone with the "record loan payouts" permission.
 */
class PayOnDemandService
{
    public const DEFAULTS = [
        'enabled'           => false,
        'max_percent'       => 50,   // of earned take-home pay
        'min_amount'        => 100,
        'max_requests'      => 2,    // per month
        'cutoff_days'       => 5,    // requests close this many days before payday
        'fee'               => 0,    // flat fee per request, recovered with the amount
        'auto_approve'      => false,
        'exclude_probation' => true,
    ];

    public const METHODS = [
        'mobile_money'  => 'Mobile money',
        'bank_transfer' => 'Bank transfer',
        'cash'          => 'Cash',
    ];

    public function settings(?int $companyId = null): array
    {
        $companyId ??= Tenancy::companyId();
        $saved = $companyId ? (Company::query()->whereKey($companyId)->value('pay_on_demand_settings') ?? []) : [];
        if (is_string($saved)) {
            $saved = json_decode($saved, true) ?: [];
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key((array) $saved, self::DEFAULTS));
        foreach (['enabled', 'auto_approve', 'exclude_probation'] as $b) {
            $s[$b] = (bool) $s[$b];
        }
        foreach (['max_percent', 'min_amount', 'fee'] as $n) {
            $s[$n] = (float) $s[$n];
        }
        $s['max_requests'] = (int) $s['max_requests'];
        $s['cutoff_days'] = (int) $s['cutoff_days'];

        return $s;
    }

    public function saveSettings(Company $company, array $data): void
    {
        $before = $this->settings($company->id);
        $new = [
            'enabled'           => (bool) ($data['enabled'] ?? false),
            'max_percent'       => max(1, min(100, (float) ($data['max_percent'] ?? 50))),
            'min_amount'        => max(0, (float) ($data['min_amount'] ?? 100)),
            'max_requests'      => max(1, min(10, (int) ($data['max_requests'] ?? 2))),
            'cutoff_days'       => max(0, min(20, (int) ($data['cutoff_days'] ?? 5))),
            'fee'               => max(0, (float) ($data['fee'] ?? 0)),
            'auto_approve'      => (bool) ($data['auto_approve'] ?? false),
            'exclude_probation' => (bool) ($data['exclude_probation'] ?? true),
        ];
        $company->forceFill(['pay_on_demand_settings' => $new])->save();
        Audit::record('pay_on_demand.settings_updated', $company, 'Pay on demand ' . ($new['enabled'] ? 'settings changed' : 'switched off'), ['from' => $before, 'to' => $new], $company->id);
    }

    /**
     * What this employee can draw today, and why not if they can't.
     *
     * @return array{open: bool, reason: ?string, period: string, fraction: float, earned: float, limit: float, outstanding: float, available: float, requests_left: int, fee: float, min: float, closes_on: ?Carbon}
     */
    public function availability(Employee $employee, ?Carbon $on = null): array
    {
        $on = ($on ?? now())->copy()->startOfDay();
        $s = $this->settings($employee->company_id);
        $period = $on->format('Y-m');
        $out = ['open' => false, 'reason' => null, 'period' => $period, 'fraction' => 0.0, 'earned' => 0.0, 'limit' => 0.0,
            'outstanding' => 0.0, 'available' => 0.0, 'requests_left' => 0, 'fee' => $s['fee'], 'min' => $s['min_amount'], 'closes_on' => null];

        $payday = $this->payday($employee, $on);
        $closes = $payday->copy()->subDays($s['cutoff_days']);
        $out['closes_on'] = $closes;

        $fraction = $this->earnedFraction($employee, $on);
        $net = (float) ($employee->net_salary ?? 0);
        $out['fraction'] = $fraction;
        $out['earned'] = round($net * $fraction, 2);
        $out['limit'] = round($out['earned'] * $s['max_percent'] / 100, 2);

        $mine = PayAdvance::where('employee_id', $employee->id)->where('period', $period)->whereIn('status', PayAdvance::OUTSTANDING)->get();
        $out['outstanding'] = round((float) $mine->sum(fn ($a) => $a->recoveryAmount()), 2);
        $used = PayAdvance::where('employee_id', $employee->id)->where('period', $period)->whereNotIn('status', ['rejected', 'cancelled'])->count();
        $out['requests_left'] = max(0, $s['max_requests'] - $used);
        $out['available'] = max(0, round($out['limit'] - $out['outstanding'] - $s['fee'], 2));

        $reason = match (true) {
            ! $s['enabled'] => 'Pay on demand is not switched on for your company.',
            strtolower((string) $employee->employment_status) !== 'active' => 'Only active employees can use pay on demand.',
            $net <= 0 => 'Your take-home pay is not set up yet.',
            $s['exclude_probation'] && $employee->probation_end && $employee->probation_end->gte($on) => 'Pay on demand opens after your probation (' . $employee->probation_end->format('j M Y') . ').',
            (bool) $employee->openExitCase() => 'Pay on demand is closed while your final pay is being prepared.',
            $this->monthLocked($period) => 'This month\'s payroll is already approved.',
            $on->gt($closes) => 'Requests for ' . $on->format('F') . ' closed on ' . $closes->format('j M') . ' (payday ' . $payday->format('j M') . ').',
            $out['requests_left'] <= 0 => 'You have used your ' . $s['max_requests'] . ' request(s) for this month.',
            $out['available'] < max(1, $s['min_amount']) => 'You can draw from K ' . number_format(max(1, $s['min_amount']), 2) . '. Available so far: K ' . number_format($out['available'], 2) . '.',
            default => null,
        };
        $out['reason'] = $reason;
        $out['open'] = $reason === null;

        return $out;
    }

    public function request(Employee $employee, float $amount, ?string $reason, ?User $by = null, ?string $payoutTo = null): PayAdvance
    {
        $amount = round($amount, 2);

        $adv = DB::transaction(function () use ($employee, $amount, $reason, $by, $payoutTo) {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();
            $a = $this->availability($employee);
            if (! $a['open']) {
                throw ValidationException::withMessages(['amount' => $a['reason']]);
            }
            if ($amount < max(1, $a['min'])) {
                throw ValidationException::withMessages(['amount' => 'The smallest amount is K ' . number_format(max(1, $a['min']), 2) . '.']);
            }
            if ($amount > $a['available']) {
                throw ValidationException::withMessages(['amount' => 'You can draw up to K ' . number_format($a['available'], 2) . ' today.']);
            }
            $s = $this->settings($employee->company_id);

            return PayAdvance::create([
                'employee_id' => $employee->id, 'period' => $a['period'], 'amount' => $amount, 'fee' => $s['fee'],
                'earned_at_request' => $a['earned'], 'available_at_request' => $a['available'], 'reason' => $reason ? mb_substr($reason, 0, 500) : null,
                'status' => $s['auto_approve'] ? 'approved' : 'pending', 'auto_approved' => $s['auto_approve'],
                'reviewed_at' => $s['auto_approve'] ? now() : null, 'requested_by' => $by?->id,
                'payout_to' => $payoutTo ?: ($employee->primary_phone ?: trim(($employee->bank_name ?? '') . ' ' . ($employee->bank_account_no ?? ''))),
            ]);
        });

        Audit::record('pay_on_demand.requested', $adv, $employee->full_name . ' asked for K ' . number_format($amount, 2) . ' of earned pay' . ($adv->auto_approved ? ' (approved automatically, within the company limit)' : ''), [], $employee->company_id);

        return $adv;
    }

    public function approve(PayAdvance $adv, User $by, ?string $comment = null): PayAdvance
    {
        return $this->decide($adv, $by, 'approved', $comment);
    }

    public function reject(PayAdvance $adv, User $by, ?string $comment = null): PayAdvance
    {
        return $this->decide($adv, $by, 'rejected', $comment);
    }

    public function disburse(PayAdvance $adv, User $by, array $data): PayAdvance
    {
        DB::transaction(function () use (&$adv, $by, $data) {
            $adv = PayAdvance::query()->whereKey($adv->id)->lockForUpdate()->firstOrFail();
            if (! $this->canDisburse($by, $adv)) {
                throw ValidationException::withMessages(['advance' => $adv->status !== 'approved'
                    ? 'Only approved requests can be paid out.'
                    : 'Someone other than the approver needs to record the payout.']);
            }
            if (! isset(self::METHODS[$data['method'] ?? ''])) {
                throw ValidationException::withMessages(['method' => 'Choose how the money was paid.']);
            }
            $date = Carbon::parse($data['date'] ?? today());
            if ($date->isAfter(today())) {
                throw ValidationException::withMessages(['date' => 'Record the payout once it has happened.']);
            }
            if ($this->monthLocked($adv->period)) {
                throw ValidationException::withMessages(['advance' => 'The ' . Carbon::createFromFormat('Y-m', $adv->period)->format('F Y') . ' payroll is already approved, so this can\'t be recovered from it. Reject it, or record it as a loan.']);
            }
            $adv->forceFill(['status' => 'paid', 'disbursed_at' => $date->toDateString(), 'disbursed_by' => $by->id,
                'disbursement_method' => $data['method'], 'disbursement_reference' => $data['reference'] ?? null])->save();
            Audit::record('pay_on_demand.paid', $adv, $adv->employee->full_name . ': K ' . number_format((float) $adv->amount, 2) . ' paid by '
                . self::METHODS[$data['method']] . ($adv->disbursement_reference ? ' (ref ' . $adv->disbursement_reference . ')' : '') . '. Recovered from the ' . Carbon::createFromFormat('Y-m', $adv->period)->format('F Y') . ' payroll.', [], $adv->company_id);
        });

        return $adv;
    }

    /** Employee (own, not yet paid) or an approver can cancel. */
    public function cancel(PayAdvance $adv, User $by, ?string $reason = null): PayAdvance
    {
        DB::transaction(function () use (&$adv, $by, $reason) {
            $adv = PayAdvance::query()->whereKey($adv->id)->lockForUpdate()->firstOrFail();
            $own = $by->employee_id && (int) $by->employee_id === (int) $adv->employee_id;
            if (! in_array($adv->status, ['pending', 'approved'], true) || ! ($own || $by->hasPermission('loans.manage'))) {
                throw ValidationException::withMessages(['advance' => $adv->status === 'paid' ? 'This has already been paid out — it will come off this month\'s pay.' : 'You can\'t cancel this request.']);
            }
            $adv->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => $reason])->save();
            Audit::record('pay_on_demand.cancelled', $adv, $adv->employee->full_name . ': pay on demand request cancelled' . ($own ? ' by the employee' : '') . ($reason ? " — {$reason}" : ''), [], $adv->company_id);
        });

        return $adv;
    }

    public function canDecide(User $user, PayAdvance $adv): bool
    {
        return $adv->status === 'pending' && $user->hasPermission('loans.manage')
            && ! ($user->employee_id && (int) $user->employee_id === (int) $adv->employee_id && ! $user->isCompanyAdmin());
    }

    public function canDisburse(User $user, PayAdvance $adv): bool
    {
        return $adv->status === 'approved' && $user->hasPermission('loans.disburse')
            && ($adv->auto_approved || (int) $adv->reviewed_by !== (int) $user->id || $user->isCompanyAdmin());
    }

    /* ================================================================== */
    /*  Payroll integration                                                  */
    /* ================================================================== */

    /**
     * Called for every employee before the engine builds their payslip. Paid-out advances for this
     * month (or earlier months not yet recovered) come off as a deduction. Idempotent.
     */
    public function syncIntoPayroll(PayrollRun $run, int $employeeId): void
    {
        $previous = PayrollRunAdjustment::where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->whereNotNull('pay_advance_id')->pluck('pay_advance_id')->all();
        PayrollRunAdjustment::where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->whereNotNull('pay_advance_id')->delete();

        $included = [];
        if ($run->period_date) {
            $period = $run->period_date->format('Y-m');
            $claimedElsewhere = PayrollRunAdjustment::whereNotNull('pay_advance_id')->where('payroll_run_id', '!=', $run->id)
                ->whereIn('payroll_run_id', PayrollRun::query()->select('id'))->pluck('pay_advance_id')->all();
            $advances = PayAdvance::where('employee_id', $employeeId)->where('status', 'paid')->where('period', '<=', $period)
                ->whereNotIn('id', $claimedElsewhere ?: [0])->orderBy('disbursed_at')->get();

            $rule = $advances->isNotEmpty() ? DefaultPayrollRules::ensure('D012') : null;
            foreach ($advances as $adv) {
                PayrollRunAdjustment::create([
                    'payroll_run_id'  => $run->id,
                    'employee_id'     => $employeeId,
                    'payroll_rule_id' => $rule?->id,
                    'pay_advance_id'  => $adv->id,
                    'name'            => 'Pay on demand · ' . $adv->disbursed_at?->format('j M') . ((float) $adv->fee > 0 ? ' (incl. K ' . number_format((float) $adv->fee, 2) . ' fee)' : ''),
                    'type'            => 'deduction',
                    'formula_type'    => 'fixed',
                    'value'           => $adv->recoveryAmount(),
                    'tax_profile'     => null,
                    'active'          => true,
                ]);
                $included[] = $adv->id;
            }
        }

        if ($included) {
            PayAdvance::whereIn('id', $included)->update(['payroll_run_id' => $run->id]);
        }
        $released = array_diff($previous, $included);
        if ($released) {
            PayAdvance::whereIn('id', $released)->where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
        }
    }

    public function onRunLocked(PayrollRun $run): int
    {
        return PayAdvance::where('payroll_run_id', $run->id)->where('status', 'paid')->update(['status' => 'recovered', 'recovered_at' => now()]);
    }

    public function onRunUnlocked(PayrollRun $run): int
    {
        return PayAdvance::where('payroll_run_id', $run->id)->where('status', 'recovered')->update(['status' => 'paid', 'recovered_at' => null]);
    }

    /* ================================================================== */

    /** Share of the month already worked: working days up to today ÷ working days in the month. */
    public function earnedFraction(Employee $employee, Carbon $on): float
    {
        $calc = new LeaveDayCalculator($employee);
        $start = $on->copy()->startOfMonth();
        if ($employee->contract_start && $employee->contract_start->gt($start)) {
            $start = $employee->contract_start->copy();
        }
        $all = max(1, (int) $calc->businessDays($on->copy()->startOfMonth(), $on->copy()->endOfMonth()));
        $done = $start->gt($on) ? 0 : (int) $calc->businessDays($start, $on);

        return round(min(1, $done / $all), 4);
    }

    private function payday(Employee $employee, Carbon $on): Carbon
    {
        $day = (int) ($employee->company?->pay_day ?? 0);
        $end = $on->copy()->endOfMonth()->startOfDay();

        return $day >= 1 && $day <= 31 ? $on->copy()->startOfMonth()->addDays(min($day, $end->day) - 1) : $end;
    }

    private function monthLocked(string $period): bool
    {
        return PayrollRun::query()->whereIn('status', [PayrollRun::IN_REVIEW, PayrollRun::APPROVED, PayrollRun::PAID])->get()
            ->contains(fn ($r) => $r->period_date && $r->period_date->format('Y-m') === $period && $r->coverageMode() === 'all');
    }

    private function decide(PayAdvance $adv, User $by, string $status, ?string $comment): PayAdvance
    {
        DB::transaction(function () use (&$adv, $by, $status, $comment) {
            $adv = PayAdvance::query()->whereKey($adv->id)->lockForUpdate()->firstOrFail();
            if (! $this->canDecide($by, $adv)) {
                throw ValidationException::withMessages(['advance' => $adv->status === 'pending' ? 'You can\'t decide on this request.' : 'This request was already ' . strtolower($adv->statusLabel()) . '.']);
            }
            $adv->forceFill(['status' => $status, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_comment' => $comment])->save();
            Audit::record('pay_on_demand.' . $status, $adv, $adv->employee->full_name . ': pay on demand K ' . number_format((float) $adv->amount, 2) . ' ' . $status . ($comment ? " — {$comment}" : ''), [], $adv->company_id);
        });

        return $adv;
    }
}
