<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRule;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\PayrollApprovals;
use App\Services\PayStructure;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Simple mode (remembered per person, one-step approval) and pay structure. */
class SimpleModeAndPayStructureTest extends TestCase
{
    private User $admin;
    private ?string $modeWas;
    private array $rulesWas = [];
    private const PERIOD = '2030-07';

    protected function setUp(): void
    {
        parent::setUp();
        Tenancy::reset();
        DB::setDefaultConnection('mysql');
        $this->admin = User::where('email', 'admin@pikozm.com')->first();
        Tenancy::setCompanyId($this->admin->company_id);
        $this->modeWas = $this->admin->payroll_mode;
        $this->rulesWas = PayrollRule::whereIn('code', ['P01', 'P02', 'P03'])->pluck('value', 'code')->all();
        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        foreach ($this->rulesWas as $code => $v) {
            PayrollRule::where('code', $code)->update(['value' => $v]);
        }
        Employee::query()->update(['pay_structure' => null]);
        $this->admin->forceFill(['payroll_mode' => $this->modeWas])->save();
        parent::tearDown();
    }

    private function wipe(): void
    {
        PayrollRun::withTrashed()->where('period', self::PERIOD)->get()->each(function ($r) {
            $r->payrolls()->each(fn ($p) => $p->items()->delete());
            $r->payrolls()->delete();
            $r->adjustments()->delete();
            $r->events()->delete();
            $r->forceDelete();
        });
    }

    public function test_simple_is_the_default_and_the_switch_is_remembered(): void
    {
        $this->admin->forceFill(['payroll_mode' => null])->save();
        $this->actingAs($this->admin)->get('http://localhost/payroll/runs/all?home=1')->assertOk()->assertSee('Calculate payroll');

        $this->actingAs($this->admin)->post('http://localhost/payroll/mode', ['mode' => 'advanced', 'back' => 'http://localhost/payroll/runs/all'])
            ->assertRedirect('http://localhost/payroll/runs/all');
        $this->assertSame('advanced', $this->admin->fresh()->payroll_mode);
        $this->actingAs($this->admin->fresh())->get('http://localhost/payroll/runs/all')->assertOk()->assertSee('New pay run');
    }

    public function test_simple_check_screen_and_approve_in_one_step(): void
    {
        $this->admin->forceFill(['payroll_mode' => 'simple'])->save();
        $this->actingAs($this->admin)->post('http://localhost/payroll/runs', ['period' => self::PERIOD, 'coverage' => 'all', 'run_type' => 'regular', 'include_overtime' => 1])->assertRedirect();
        $run = PayrollRun::where('period', self::PERIOD)->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->get(route('payroll.runs.show', $run))->assertOk()
            ->assertSee('Check')->assertSee('Housing')->assertSee('Tax &amp; contributions', false)->assertSee('Cost to company');

        if (! app(PayrollApprovals::class)->canApproveInOneStep($this->admin)) {
            $this->markTestSkipped('This company has a multi-step approval chain, so Approve & pay is not offered.');
        }

        $this->actingAs($this->admin)->post(route('payroll.runs.approveAndLock', $run), ['acknowledged' => 1])->assertRedirect(route('payroll.runs.show', $run));
        $run->refresh();
        $this->assertTrue($run->isLocked(), 'approved and locked in one step');
        $this->assertSame(['submitted', 'approved'], $run->events()->whereIn('action', ['submitted', 'approved'])->orderBy('id')->pluck('action')->all(), 'audit trail still has both steps');
        $this->actingAs($this->admin)->get(route('payroll.runs.show', $run))->assertOk()->assertSee('Send payslips')->assertSee('Download bank file');
    }

    public function test_pay_structure_split_and_new_hires_only(): void
    {
        $ps = app(PayStructure::class);
        $before = $ps->current()['share'];
        $this->assertEqualsWithDelta(70.0, PayStructure::shareFor(['P01' => 30, 'P02' => 5.85, 'P03' => 7]), 0.01);

        $plan = $ps->plan(60);
        $this->assertSame([], $plan['errors']);
        $this->assertEqualsWithDelta(60.0, PayStructure::shareFor($plan['percentages']), 0.01, 'plan hits the share');
        $this->assertEquals((float) $this->rulesWas['P01'], $plan['percentages']['P01'], 'housing stays at its % of basic');
        $this->assertNotEmpty($ps->plan(45)['warnings']);
        $this->assertNotEmpty($ps->plan(20)['errors']);

        $this->actingAs($this->admin)->get(route('payroll.rules.structure', ['share' => 60]))->assertOk()->assertSee('Gratuity build-up');

        $this->actingAs($this->admin)->post(route('payroll.rules.structure.update'), ['share' => 60, 'scope' => 'new'])->assertRedirect(route('payroll.rules.structure'));
        $this->assertEqualsWithDelta(60.0, $ps->current()['share'], 0.01);
        $mary = Employee::where('employee_id', 'EMP-001')->first();
        $this->assertEqualsWithDelta($before, PayStructure::shareFor($mary->pay_structure), 0.01, 'current staff keep their split');

        // Lowering for everyone needs written agreement
        $this->actingAs($this->admin)->post(route('payroll.rules.structure.update'), ['share' => 55, 'scope' => 'everyone'])->assertSessionHas('error');
    }
}
