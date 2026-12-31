<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRule;
use App\Models\PayrollRun;
use App\Models\PayrollRunAdjustment;
use App\Models\StatutoryRateSet;
use App\Models\User;
use App\Services\DefaultPayrollRules;
use App\Services\HrActions;
use App\Services\Statutory\StatutoryCalculator;
use App\Services\Statutory\StatutoryRates;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Statutory rates come from ZamPayroll's rate sets (by pay month), clients can't
 * change them, days not worked come off before tax, and payslips add up.
 */
class StatutoryRatesTest extends TestCase
{
    private User $admin;
    private Employee $mary;
    private array $maryWas = [];
    private const PERIODS = ['2030-05', '2031-01'];

    protected function setUp(): void
    {
        parent::setUp();
        Tenancy::reset();
        DB::setDefaultConnection('mysql');
        StatutoryRates::flush();
        $this->admin = User::where('email', 'admin@pikozm.com')->first();
        Tenancy::setCompanyId($this->admin->company_id);
        $this->mary = Employee::where('employee_id', 'EMP-001')->first();
        $this->maryWas = $this->mary->only(['net_salary']);
        $this->mary->forceFill(['net_salary' => 8000])->save();
        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        StatutoryRateSet::query()->whereIn('label', ['Test 2031 rates', 'Admin test set'])->delete();
        StatutoryRates::flush();
        $this->mary->forceFill($this->maryWas)->save();
        parent::tearDown();
    }

    private function wipe(): void
    {
        PayrollRun::withTrashed()->whereIn('period', self::PERIODS)->get()->each(function ($r) {
            $r->payrolls()->each(fn ($p) => $p->items()->delete());
            $r->payrolls()->delete();
            $r->adjustments()->delete();
            $r->events()->delete();
            $r->forceDelete();
        });
    }

    private function run(string $period): PayrollRun
    {
        $this->actingAs($this->admin)
            ->post('http://localhost/payroll/runs', ['period' => $period, 'include_overtime' => 1, 'coverage' => 'people', 'employees' => [$this->mary->id], 'run_type' => 'regular'])
            ->assertRedirect();

        return PayrollRun::where('period', $period)->latest('id')->firstOrFail();
    }

    private function line($payroll, string $code): float
    {
        return (float) $payroll->items()->where('code', $code)->sum('amount');
    }

    public function test_2026_rates_and_payslip_adds_up(): void
    {
        $run = $this->run('2030-05');                      // no 2030 set: the 2026 set applies
        $p = $run->payrolls()->where('employee_id', $this->mary->id)->firstOrFail();
        $rates = StatutoryRates::forPeriod('2030-05');

        $this->assertEquals(8000.00, (float) $p->net_pay, 'take-home as agreed');
        $earnings = (float) $p->items()->where('type', 'earning')->sum('amount');
        $deductions = (float) $p->items()->where('type', 'deduction')->sum('amount');
        $this->assertEqualsWithDelta((float) $p->net_pay, round($earnings - $deductions, 2), 0.001, 'payslip lines add up to net pay (rounding line included)');

        $basic = $this->line($p, 'P00');
        $this->assertEqualsWithDelta(round($basic * 0.01, 2), $this->line($p, 'D02'), 0.011, 'NHIMA 1% of basic in 2026');
        $this->assertLessThanOrEqual($rates->napsaCap(), $this->line($p, 'D01'));
        $this->assertNotNull($p->employer_napsa);
        $this->assertEqualsWithDelta($this->line($p, 'D01'), (float) $p->employer_napsa, 0.011, 'employer NAPSA matches at 5% / 5%');
        $this->assertGreaterThan(0, (float) $p->sdl, 'SDL worked out');
    }

    public function test_engine_uses_the_rate_set_for_the_pay_month(): void
    {
        $rates = StatutoryCalculator::defaults2026();
        $rates['nhima']['basis'] = 'gross';
        StatutoryRateSet::create(['effective_from' => '2031-01-01', 'label' => 'Test 2031 rates', 'status' => 'active', 'rates' => $rates]);
        StatutoryRates::flush();

        $p = $this->run('2031-01')->payrolls()->where('employee_id', $this->mary->id)->firstOrFail();
        $basic = $this->line($p, 'P00');
        $nhima = $this->line($p, 'D02');

        $this->assertGreaterThan(round($basic * 0.01, 2) + 1, $nhima, 'NHIMA now on gross, so more than 1% of basic');
        $this->assertEquals(8000.00, (float) $p->net_pay, 'still the agreed take-home');
    }

    public function test_days_not_worked_come_off_before_tax(): void
    {
        $run = $this->run('2030-05');
        $p = $run->payrolls()->where('employee_id', $this->mary->id)->firstOrFail();
        $payeBefore = $this->line($p, 'D00');

        $rule = DefaultPayrollRules::ensure('D014');
        PayrollRunAdjustment::create(['payroll_run_id' => $run->id, 'employee_id' => $this->mary->id, 'payroll_rule_id' => $rule->id,
            'name' => 'Days not worked', 'type' => 'deduction', 'formula_type' => 'fixed', 'value' => 1000, 'active' => true]);
        app(HrActions::class)->generatePayroll($run->fresh(), $this->admin);

        $p->refresh();
        $payeAfter = $this->line($p, 'D00');
        $this->assertLessThan($payeBefore, $payeAfter, 'PAYE falls when pay not earned is taken off first');
        $this->assertGreaterThan(8000 - 1000, (float) $p->net_pay, 'net drops by less than K 1,000 because the tax falls too');
    }

    public function test_clients_cannot_change_statutory_rules(): void
    {
        $napsa = PayrollRule::where('code', 'D01')->firstOrFail();
        $before = (float) $napsa->value;

        $this->actingAs($this->admin)->patchJson('http://localhost/payroll/rules/' . $napsa->id, ['value' => 9])->assertStatus(403);
        $this->actingAs($this->admin)->deleteJson('http://localhost/payroll/rules/' . $napsa->id)->assertStatus(403);
        $this->assertEquals($before, (float) $napsa->fresh()->value);

        $gratuity = DefaultPayrollRules::ensure('E017');
        $this->actingAs($this->admin)->patchJson('http://localhost/payroll/rules/' . $gratuity->id, ['tax_profile' => 'non_taxable'])->assertStatus(403);

        $list = $this->actingAs($this->admin)->getJson('http://localhost/payroll/rules')->assertOk()->json();
        $this->assertTrue(collect($list['rules'])->firstWhere('code', 'D01')['locked']);
        $this->assertArrayHasKey('paye', $list['statutory']['summary']);
    }

    public function test_only_platform_admins_edit_rate_sets(): void
    {
        $this->actingAs($this->admin)->get(route('platform.statutory.index'))->assertNotFound();

        $platform = User::on(Tenancy::landlordConnection())->firstOrCreate(['email' => 'rates.ops@zampayroll.com'], [
            'name' => 'Rates Ops', 'password' => bcrypt('opsPass123'), 'role' => 'platform_admin', 'company_id' => null, 'email_verified_at' => now(),
        ]);
        $this->actingAs($platform)->get(route('platform.statutory.index'))->assertOk()->assertSee('2026 rates');

        $this->actingAs($platform)->post(route('platform.statutory.store'), [
            'effective_from' => '2035-01', 'label' => 'Admin test set', 'status' => 'draft',
            'bands' => [['upto' => 6000, 'rate' => 0], ['upto' => '', 'rate' => 30], ['upto' => '', 'rate' => '']],
            'napsa_employee_rate' => 5, 'napsa_employer_rate' => 5, 'napsa_monthly_ceiling' => 40000,
            'nhima_employee_rate' => 1, 'nhima_employer_rate' => 1, 'nhima_basis' => 'gross', 'sdl_rate' => 0.5,
            'gratuity_profile' => 'napsa_only', 'severance_profile' => 'napsa_only',
        ])->assertRedirect(route('platform.statutory.index'));

        $set = StatutoryRateSet::where('label', 'Admin test set')->firstOrFail();
        $this->assertCount(2, $set->rates['paye']['bands']);
        $this->assertSame('draft', $set->status);
        $this->assertNotSame($set->id, StatutoryRates::setFor('2035-06')?->id, 'a draft is not used');
    }
}
