<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\ExitCase;
use App\Models\GratuityAccrual;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\PayAdvance;
use App\Models\Payroll;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\User;
use App\Services\Exits\ExitService;
use App\Services\Exits\GratuityService;
use App\Services\HrActions;
use App\Services\PayOnDemand\PayOnDemandService;
use App\Services\PayrollApprovals;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Gratuity accrual on fixed-term contracts, exits & final pay, and pay on demand —
 * including undoing everything when an approved payroll is unlocked.
 *
 * Uses the same seeded company as the other feature tests (admin@pikozm.com, EMP-001)
 * plus EMP-002 (fixed-term contract) and EMP-003 (permanent, long service).
 */
class ExitsGratuityPayOnDemandTest extends TestCase
{
    private const PERIODS = ['2026-08', '2026-09', '2026-10', '2026-11'];

    private User $admin;
    private User $hr;
    private User $payroll;
    private Employee $mary;   // permanent
    private Employee $john;   // fixed-term contract
    private Employee $grace;  // permanent since 2019
    private User $maryUser;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // Other tests leave the shared test company's subscription in various states; this one isn't about billing.
        $this->partialMock(\App\Services\Billing\Subscriptions::class, fn ($m) => $m->shouldReceive('isLimited')->andReturn(false));
        Tenancy::reset();
        DB::setDefaultConnection('mysql');
        $this->admin = User::where('email', 'admin@pikozm.com')->first();
        $cid = $this->admin->company_id;
        Tenancy::setCompanyId($cid);

        $find = fn ($ein) => Employee::where('employee_id', $ein)->first();
        $this->mary = $find('EMP-001');
        $this->john = $find('EMP-002');
        $this->grace = $find('EMP-003');
        foreach ([[$this->mary, 'PERMANENT', '2022-03-01', null, 6500], [$this->john, 'CONTRACT', '2025-01-01', '2026-12-31', 8000], [$this->grace, 'PERMANENT', '2019-06-01', null, 5000]] as [$e, $nature, $start, $end, $net]) {
            $e->forceFill(['employment_status' => 'Active', 'employment_nature' => $nature, 'contract_start' => $start, 'contract_end' => $end,
                'net_salary' => $net, 'exit_date' => null, 'exit_reason' => null, 'leave_days_balance' => 10, 'probation_end' => null,
                'natural_gross_salary' => null, 'daily_rate_salary' => null, 'leave_days_value' => null, 'salary' => null])->save();
            (new \App\Services\PayrollEngine())->primeEmployeeInitialValues($e);
        }
        foreach (['mary', 'john', 'grace'] as $p) {
            $this->{$p} = $this->{$p}->fresh();
        }

        $mk = fn ($email, $role, $extra = []) => User::firstOrCreate(['email' => $email], ['company_id' => $cid, 'name' => ucfirst(strtok($email, '@')) . ' User',
            'password' => bcrypt('x12345678'), 'role' => $role, 'email_verified_at' => now()] + $extra);
        $this->hr = $mk('hr.exits@pikozm.com', 'hr');
        $this->payroll = $mk('pay.exits@pikozm.com', 'payroll');
        $this->maryUser = $mk('mary.pod@pikozm.com', 'employee', ['employee_id' => $this->mary->id]);
        DB::table('companies')->where('id', $cid)->update(['gratuity_settings' => null, 'pay_on_demand_settings' => null, 'pay_day' => 28]);
        $this->clean();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clean(): void
    {
        $ids = [$this->mary->id, $this->john->id, $this->grace->id];
        foreach (PayrollRun::withTrashed()->whereIn('period', self::PERIODS)->get() as $run) {
            PayrollRunAdjustment::where('payroll_run_id', $run->id)->delete();
            foreach ($run->payrolls()->get() as $p) {
                LoanPayment::where('payroll_id', $p->id)->delete();
                $p->items()->delete();
                $p->delete();
            }
            DB::table('payroll_run_events')->where('payroll_run_id', $run->id)->delete();
            $run->forceDelete();
        }
        GratuityAccrual::whereIn('employee_id', $ids)->delete();
        ExitCase::whereIn('employee_id', $ids)->delete();
        PayAdvance::whereIn('employee_id', $ids)->delete();
        $loanIds = Loan::whereIn('employee_id', $ids)->pluck('id');
        LoanPayment::whereIn('loan_id', $loanIds)->delete();
        Loan::whereIn('id', $loanIds)->delete();
        foreach ($ids as $id) {
            Loan::syncEmployeeCache($id);
        }
    }

    private function lock(PayrollRun $run): PayrollRun
    {
        $approvals = app(PayrollApprovals::class);
        $admin = $this->admin;
        (fn () => $this->lock($run, $admin))->call($approvals);

        return $run->fresh();
    }

    private function unlock(PayrollRun $run): PayrollRun
    {
        app(PayrollApprovals::class)->unlock($run->fresh(), $this->admin, 'Correction');

        return $run->fresh();
    }

    private function items(PayrollRun $run, Employee $e)
    {
        return Payroll::where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first()->items()->get();
    }

    /* ------------------------------------------------------------------ */

    public function test_gratuity_accrues_on_approval_for_contract_staff_only_and_unlock_reverses_it(): void
    {
        $sep = app(HrActions::class)->preparePayroll('2026-09', null, $this->admin);
        $this->assertSame(0, GratuityAccrual::where('payroll_run_id', $sep->id)->count(), 'nothing before approval');

        $this->lock($sep);
        $accruals = GratuityAccrual::where('payroll_run_id', $sep->id)->get();
        $this->assertCount(1, $accruals, 'only the fixed-term contract earns gratuity');
        $a = $accruals->first();
        $this->assertSame($this->john->id, $a->employee_id);
        $basic = (float) $this->items($sep, $this->john)->where('code', 'P00')->sum('amount');
        $this->assertEqualsWithDelta($basic * 0.25, (float) $a->amount, 0.01);
        $this->assertSame('2026-09', $a->period);

        // Approving twice (or recording again) does not double up.
        app(GratuityService::class)->recordForRun($sep);
        $this->assertSame(1, GratuityAccrual::where('payroll_run_id', $sep->id)->count());

        $this->unlock($sep);
        $this->assertSame(0, GratuityAccrual::where('payroll_run_id', $sep->id)->count());
    }

    public function test_redundancy_final_pay_flows_through_payroll_and_unlock_restores_the_employee(): void
    {
        $exits = app(ExitService::class);
        $loan = Loan::create(['employee_id' => $this->grace->id, 'principal_amount' => 1500, 'balance' => 1000, 'payment_plan' => 'monthly', 'installment_amount' => 250,
            'start_date' => '2026-06-01', 'next_deduction_date' => '2026-10-01', 'status' => 'active', 'disbursed_at' => '2026-05-20', 'approved_by' => $this->payroll->id]);

        $case = $exits->start($this->grace, ['reason' => 'redundancy', 'last_working_day' => '2026-10-15', 'notice_given_on' => '2026-10-01'], $this->hr);
        $lines = collect($case->lines())->keyBy('key');
        $basic = (float) $this->grace->salary;

        $this->assertEqualsWithDelta(2 * 7 * $basic, $lines['severance']['amount'], 0.01, '2 months basic × 7 completed years');
        $this->assertEqualsWithDelta(10 * (float) $this->grace->leave_days_value, $lines['leave']['amount'], 0.01);
        $this->assertSame(30, $case->notice_days_required);
        $this->assertSame(14, $case->notice_days_served);
        $this->assertEqualsWithDelta(16 * round((float) $this->grace->natural_gross_salary / 30, 2), $lines['notice_pay']['amount'], 0.02);
        $this->assertTrue(isset($lines['unworked']), 'days after 15 Oct come off');
        $this->assertTrue($lines['loan_' . $loan->id]['auto']);
        $this->assertArrayNotHasKey('gratuity', $lines->all(), 'permanent staff get no contract gratuity');

        // HR edits an amount and adds a line; recalculation keeps both.
        $exits->updateLines($case, ['leave' => ['include' => 1, 'amount' => 1234.50]], [['label' => 'Laptop not returned', 'type' => 'deduction', 'amount' => 800]]);
        $exits->calculate($case->fresh());
        $lines = collect($case->fresh()->lines())->keyBy('label');
        $this->assertEquals(1234.50, $lines['Leave days not taken']['amount']);
        $this->assertEquals(800, $lines['Laptop not returned']['amount']);

        // Whoever prepared it can't approve it.
        try {
            $exits->approve($case->fresh(), $this->hr);
            $this->fail('preparer approved own exit');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Someone other', collect($e->errors())->flatten()->first());
        }
        $case = $exits->approve($case->fresh(), $this->payroll);
        $this->assertSame('approved', $case->status);

        // The October payroll carries the final pay; the loan is recovered in full.
        $oct = app(HrActions::class)->preparePayroll('2026-10', null, $this->admin);
        $case = $case->fresh();
        $this->assertSame('in_payroll', $case->status);
        $this->assertSame($oct->id, $case->payroll_run_id);
        $codes = $this->items($oct, $this->grace)->pluck('amount', 'code');
        foreach (['E021', 'E020', 'E018', 'D014', 'D_LOAN'] as $code) {
            $this->assertTrue($codes->has($code), "final payslip has {$code}");
        }
        $this->assertEquals(1000, (float) $codes['D_LOAN']);
        $this->assertSame(1, PayrollRunAdjustment::where('payroll_run_id', $oct->id)->where('name', 'Laptop not returned')->count());

        // Approved: case closed, employee marked as left, leave cleared, loan repaid.
        $oct = $this->lock($oct);
        $case = $case->fresh();
        $grace = $this->grace->fresh();
        $this->assertSame('paid', $case->status);
        $this->assertSame('Terminated', $grace->employment_status);
        $this->assertSame('2026-10-15', $grace->exit_date->toDateString());
        $this->assertEquals(0, (float) $grace->leave_days_balance);
        $this->assertSame('completed', $loan->fresh()->status);

        // November's payroll leaves her out.
        $nov = app(HrActions::class)->preparePayroll('2026-11', null, $this->admin);
        $this->assertNull(Payroll::where('payroll_run_id', $nov->id)->where('employee_id', $this->grace->id)->first());
        $nov->payrolls()->get()->each(fn ($p) => [$p->items()->delete(), $p->delete()]);
        $nov->forceDelete();

        // Unlock October: she is active again with her old leave balance; the loan balance is back.
        $this->unlock($oct);
        $grace = $this->grace->fresh();
        $this->assertSame('Active', $grace->employment_status);
        $this->assertNull($grace->exit_date);
        $this->assertEquals(10, (float) $grace->leave_days_balance);
        $this->assertSame('in_payroll', $case->fresh()->status);
        $this->assertEquals(1000, (float) $loan->fresh()->balance);

        // Cancelling now takes the final pay out of the run and restores the loan's schedule.
        $exits->cancel($case->fresh(), $this->hr, 'Redundancy withdrawn');
        $this->assertSame('monthly', $loan->fresh()->payment_plan);
        $this->assertSame(0, PayrollRunAdjustment::where('payroll_run_id', $oct->id)->whereNotNull('exit_case_id')->count());
        $codes = $this->items($oct, $this->grace)->pluck('amount', 'code');
        $this->assertFalse($codes->has('E021'));
        $this->assertEquals(250, (float) $codes['D_LOAN'], 'back to the normal instalment');
    }

    public function test_contract_end_pays_recorded_gratuity_plus_final_month_and_marks_it_paid(): void
    {
        $hr = app(HrActions::class);
        $sep = $this->lock($hr->preparePayroll('2026-09', null, $this->admin));
        $sepAccrual = (float) GratuityAccrual::where('employee_id', $this->john->id)->sum('amount');
        $this->assertGreaterThan(0, $sepAccrual);

        $exits = app(ExitService::class);
        $case = $exits->start($this->john->fresh(), ['reason' => 'contract_end', 'last_working_day' => '2026-10-31'], $this->admin);
        $lines = collect($case->lines())->keyBy('key');
        $monthly = round((float) $this->john->salary * 0.25, 2);
        $this->assertEqualsWithDelta($sepAccrual + $monthly, $lines['gratuity']['amount'], 0.01, 'September recorded + October');
        $this->assertSame(0, $case->notice_days_required, 'a contract that simply ends needs no notice');
        $this->assertTrue(isset($lines['gratuity_missing']), 'months before ZamPayroll are flagged');
        $this->assertEqualsWithDelta(20 * $monthly, $lines['gratuity_missing']['amount'], 0.05, 'Jan 2025 – Aug 2026 without payslips');

        // HR has the old records: add an opening balance instead of the estimate.
        app(GratuityService::class)->addOpeningBalance($this->john, 30000, '2026-08', 'From the old payroll', $this->admin);
        $exits->updateLines($case->fresh(), ['gratuity_missing' => ['include' => 0]]);
        $case = $exits->calculate($case->fresh());
        $lines = collect($case->lines())->keyBy('key');
        $this->assertEqualsWithDelta($sepAccrual + 30000 + $monthly, $lines['gratuity']['amount'], 0.01);
        $this->assertArrayNotHasKey('gratuity_missing', $lines->all(), 'no months missing once the opening balance covers them');

        $exits->approve($case, $this->admin);
        $oct = $this->lock($hr->preparePayroll('2026-10', null, $this->admin));
        $this->assertEquals(round($sepAccrual + 30000 + $monthly, 2), (float) $this->items($oct, $this->john)->where('code', 'E017')->sum('amount'));
        $this->assertSame(0, GratuityAccrual::where('employee_id', $this->john->id)->where('status', 'accrued')->count(), 'everything is paid');
        $this->assertEqualsWithDelta($sepAccrual + 30000 + $monthly, (float) GratuityAccrual::where('employee_id', $this->john->id)->where('status', 'paid')->sum('amount'), 0.01);
        $this->assertSame('Terminated', $this->john->fresh()->employment_status);
    }

    public function test_contract_renewal_pays_gratuity_and_keeps_the_person(): void
    {
        $hr = app(HrActions::class);
        $this->lock($hr->preparePayroll('2026-09', null, $this->admin));
        $exits = app(ExitService::class);
        $case = $exits->start($this->john->fresh(), ['reason' => 'contract_renewal', 'last_working_day' => '2026-10-31', 'renewal_end' => '2028-10-31'], $this->admin);
        $keys = collect($case->lines())->pluck('key')->all();
        $this->assertContains('gratuity', $keys);
        $this->assertNotContains('leave', $keys, 'leave stays with the person');
        $this->assertNotContains('unworked', $keys);
        $exits->approve($case, $this->admin);
        $this->lock($hr->preparePayroll('2026-10', null, $this->admin));
        $john = $this->john->fresh();
        $this->assertSame('Active', $john->employment_status);
        $this->assertSame('2026-11-01', $john->contract_start->toDateString());
        $this->assertSame('2028-10-31', $john->contract_end->toDateString());
        $this->assertSame(0, GratuityAccrual::where('employee_id', $john->id)->where('status', 'accrued')->count());
    }

    public function test_screens_open_for_the_right_people(): void
    {
        $this->lock(app(HrActions::class)->preparePayroll('2026-09', null, $this->admin));
        $this->actingAs($this->hr)->post('http://localhost/exits', ['employee_id' => $this->grace->id, 'reason' => 'resignation', 'last_working_day' => '2026-10-20',
            'notice_given_on' => '2026-10-01', 'prorate_final_month' => 1, 'recover_loans' => 1])->assertRedirect();
        $case = ExitCase::where('employee_id', $this->grace->id)->latest('id')->first();
        $this->assertNotNull($case);

        foreach (['/exits', '/exits/new', '/exits/new?employee=' . $this->john->id, "/exits/{$case->id}", "/exits/{$case->id}/statement",
            '/gratuity', '/gratuity/export', "/gratuity/employees/{$this->john->id}", '/pay-on-demand', "/employees/{$this->grace->id}"] as $url) {
            $this->actingAs($this->admin)->get('http://localhost' . $url)->assertOk();
        }
        $this->actingAs($this->hr)->get("http://localhost/exits/{$case->id}")->assertOk()->assertSee('someone else');

        // Lines edit + approve over HTTP; HR (preparer) may not approve.
        $this->actingAs($this->hr)->post("http://localhost/exits/{$case->id}/lines", ['lines' => ['leave' => ['include' => 1, 'amount' => 999]]])->assertSessionHas('success');
        $this->assertEquals(999, collect($case->fresh()->lines())->firstWhere('key', 'leave')['amount']);
        $this->assertFalse(collect($case->fresh()->lines())->firstWhere('key', 'unworked')['include'], 'unticked lines are excluded');
        $this->actingAs($this->hr)->post("http://localhost/exits/{$case->id}/approve")->assertForbidden();
        $this->actingAs($this->payroll)->post("http://localhost/exits/{$case->id}/approve")->assertSessionHas('success');
        $this->actingAs($this->hr)->postJson("http://localhost/exits/{$case->id}/checklist/property", ['done' => 1])->assertJson(['ok' => true, 'done' => 1]);

        // Employees can't reach staff screens; the portal page shows only when switched on.
        $this->actingAs($this->maryUser)->get('http://localhost/exits')->assertRedirect();
        $this->actingAs($this->maryUser)->get('http://localhost/portal/pay-on-demand')->assertOk()->assertSee('not switched on');
    }

    public function test_pay_on_demand_limits_approval_payout_and_recovery(): void
    {
        $pod = app(PayOnDemandService::class);
        Carbon::setTestNow('2026-10-15 09:00:00');

        $this->assertFalse($pod->availability($this->mary)['open'], 'off by default');
        $company = \App\Models\Company::find($this->admin->company_id);
        $pod->saveSettings($company, ['enabled' => 1, 'max_percent' => 50, 'min_amount' => 100, 'max_requests' => 2, 'cutoff_days' => 5, 'fee' => 0]);

        $a = $pod->availability($this->mary->fresh());
        $this->assertTrue($a['open'], (string) $a['reason']);
        // 11 working days of 22 in October 2026 (Mon–Fri, no holidays seeded) → half the month earned.
        $this->assertEqualsWithDelta(0.5, $a['fraction'], 0.06);
        $this->assertEqualsWithDelta(6500 * $a['fraction'] * 0.5, $a['available'], 0.05);

        try {
            $pod->request($this->mary, $a['available'] + 50, null, $this->maryUser);
            $this->fail('allowed more than available');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('up to', collect($e->errors())->flatten()->first());
        }

        // Employee asks through the portal.
        $this->actingAs($this->maryUser)->post('http://localhost/portal/pay-on-demand', ['amount' => 1000, 'reason' => 'Transport'])->assertSessionHas('success');
        $adv = PayAdvance::where('employee_id', $this->mary->id)->latest('id')->first();
        $this->assertSame('pending', $adv->status);
        $this->assertEqualsWithDelta($a['available'] - 1000, $pod->availability($this->mary->fresh())['available'], 0.05, 'pending requests count against the limit');

        // Approve (loans.manage) and pay out (loans.disburse, someone else).
        $pod->approve($adv, $this->payroll);
        try {
            $pod->disburse($adv->fresh(), $this->payroll, ['method' => 'mobile_money', 'date' => '2026-10-15']);
            $this->fail('approver recorded own payout');
        } catch (ValidationException $e) {
            $this->assertTrue(true);
        }
        $pod->disburse($adv->fresh(), $this->admin, ['method' => 'mobile_money', 'date' => '2026-10-15', 'reference' => 'MP123']);
        $this->assertSame('paid', $adv->fresh()->status);

        // October payroll recovers it; approval marks it recovered; unlock puts it back.
        $oct = app(HrActions::class)->preparePayroll('2026-10', null, $this->admin);
        $this->assertEquals(1000, (float) $this->items($oct, $this->mary)->where('code', 'D012')->sum('amount'));
        $netBefore = (float) Payroll::where('payroll_run_id', $oct->id)->where('employee_id', $this->mary->id)->value('net_pay');
        $this->assertEqualsWithDelta(5500, $netBefore, 0.05, 'take-home 6,500 less the 1,000 already paid');
        $oct = $this->lock($oct);
        $this->assertSame('recovered', $adv->fresh()->status);
        $this->unlock($oct);
        $this->assertSame('paid', $adv->fresh()->status);

        // After payday's cut-off, requests are closed.
        Carbon::setTestNow('2026-10-25 09:00:00');
        $this->assertStringContainsString('closed', (string) $pod->availability($this->mary->fresh())['reason']);
    }
}
