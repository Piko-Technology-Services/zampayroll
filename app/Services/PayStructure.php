<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollRule;
use App\Services\Exits\GratuityService;
use App\Services\Statutory\StatutoryRates;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How each salary is split between basic pay and allowances.
 *
 * Today the split comes from the company's allowance rules, each a percentage
 * of basic pay (housing 30%, lunch 5.85%, transport 7% → basic is 70% of
 * gross). Changing the basic share rewrites those percentages:
 *   - housing stays at its % of basic (30% under the minimum wage orders),
 *   - the other allowances share the rest, in their current proportions.
 * Take-home pay is unchanged: the engine still works gross out from the
 * agreed net. Only the split, and so gratuity (25% of basic) and NHIMA where
 * it is on basic pay, change.
 */
class PayStructure
{
    public const HOUSING = 'P01';
    public const MIN_SHARE = 30.0;    // refused below this
    public const WARN_SHARE = 50.0;   // warned below this

    /** The allowance rules the split is made of. */
    public function allowanceRules(): Collection
    {
        return PayrollRule::query()
            ->where('type', 'earning')->where('category', 'allowance')->where('active', true)
            ->where('formula_type', 'percentage')->where('applies_to', 'BASICPAY')->where('affects_gross', true)
            ->where(fn ($q) => $q->whereNull('requires_assignment')->orWhere('requires_assignment', false))
            ->orderBy('sort_order')->get();
    }

    /** Basic pay as a % of gross for a set of allowance percentages. */
    public static function shareFor(array $percentages): float
    {
        return round(100 / (1 + array_sum($percentages) / 100), 2);
    }

    public function current(): array
    {
        $rules = $this->allowanceRules();
        $pcts = $rules->mapWithKeys(fn ($r) => [$r->code => (float) $r->value])->all();

        return [
            'share' => static::shareFor($pcts),
            'allowances' => $rules->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'value' => (float) $r->value])->values()->all(),
        ];
    }

    /**
     * New allowance percentages for a basic share. Returns ['percentages' => [code => %], 'errors' => [...], 'warnings' => [...]].
     */
    public function plan(float $share): array
    {
        $rules = $this->allowanceRules();
        $errors = [];
        $warnings = [];

        if ($share < self::MIN_SHARE || $share >= 100) {
            $errors[] = 'Basic pay must be between ' . (int) self::MIN_SHARE . '% and 99% of gross pay.';
        }
        $housing = (float) ($rules->firstWhere('code', self::HOUSING)?->value ?? 0);
        $others = $rules->reject(fn ($r) => $r->code === self::HOUSING);
        $othersNow = (float) $others->sum('value');

        $totalNeeded = (100 / max($share, 1) - 1) * 100;    // all allowances, as % of basic
        $othersNeeded = round($totalNeeded - $housing, 4);
        $maxShare = static::shareFor([$housing]);

        if (! $errors && $othersNeeded < -0.001) {
            $errors[] = "With housing at {$housing}% of basic, basic pay can be at most {$maxShare}% of gross.";
        }
        if (! $errors && $othersNeeded > 0 && $othersNow <= 0) {
            $errors[] = 'Add a percentage allowance (such as transport or lunch) before lowering basic pay, so the rest of the package has somewhere to go.';
        }
        if (! $errors && $share < self::WARN_SHARE) {
            $warnings[] = 'Basic pay is less than half of gross. A very low basic can be challenged; check with a labour adviser first.';
        }

        $pcts = [];
        if (! $errors) {
            foreach ($rules as $r) {
                $pcts[$r->code] = $r->code === self::HOUSING
                    ? $housing
                    : ($othersNow > 0 ? round($othersNeeded * ((float) $r->value / $othersNow), 4) : 0.0);
            }
        }

        return ['percentages' => $pcts, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Monthly cost now vs with the new share, from each active employee's latest
     * payslip gross (gross stays about the same, as take-home is fixed).
     */
    public function preview(float $share): array
    {
        $currentShare = $this->current()['share'];
        $gratuityRate = (float) (app(GratuityService::class)->settings()['rate'] ?? 25);
        $rates = StatutoryRates::forPeriod(now());

        $latest = Payroll::query()
            ->whereIn('id', Payroll::query()->selectRaw('MAX(id)')->groupBy('employee_id'))
            ->with('items')->get()->keyBy('employee_id');
        $employees = Employee::where('employment_status', 'Active')->get(['id', 'pay_structure']);

        $now = ['basic' => 0.0, 'gratuity' => 0.0, 'nhima' => 0.0];
        $new = ['basic' => 0.0, 'gratuity' => 0.0, 'nhima' => 0.0];
        $people = 0;
        foreach ($employees as $e) {
            $p = $latest->get($e->id);
            if (! $p) {
                continue;
            }
            $people++;
            $gross = (float) $p->total_income;
            $basicNow = (float) $p->items->where('code', 'P00')->sum('amount') ?: $gross * $currentShare / 100;
            $basicNew = $gross * $share / 100;
            $now['basic'] += $basicNow;
            $now['gratuity'] += $basicNow * $gratuityRate / 100;
            $now['nhima'] += $rates->nhimaEmployer($basicNow, $gross);
            $new['basic'] += $basicNew;
            $new['gratuity'] += $basicNew * $gratuityRate / 100;
            $new['nhima'] += $rates->nhimaEmployer($basicNew, $gross);
        }

        return [
            'people' => $people,
            'gratuity_rate' => $gratuityRate,
            'nhima_basis' => $rates->nhimaBasis(),
            'now' => array_map(fn ($v) => round($v, 2), $now),
            'new' => array_map(fn ($v) => round($v, 2), $new),
            'difference' => round(($now['gratuity'] + $now['nhima']) - ($new['gratuity'] + $new['nhima']), 2),
        ];
    }

    /**
     * Apply a new basic share.
     *  $scope 'new'      — existing active staff keep today's percentages (saved on each employee)
     *  $scope 'everyone' — everyone moves to the new split; lowering it needs $agreed = true
     *
     * @return array{changed:int, kept:int}
     */
    public function apply(float $share, string $scope, bool $agreed, int $userId): array
    {
        $current = $this->current();
        if (abs($share - $current['share']) < 0.01) {
            throw new \DomainException("Basic pay is already {$current['share']}% of gross. Nothing to change.");
        }
        $plan = $this->plan($share);
        if ($plan['errors']) {
            throw new \DomainException($plan['errors'][0]);
        }
        if ($scope === 'everyone' && $share < $current['share'] - 0.001 && ! $agreed) {
            throw new \DomainException('Lowering basic pay for people already employed needs their written agreement. Tick the box to confirm you have it, or apply the change to new hires only.');
        }

        $old = collect($current['allowances'])->mapWithKeys(fn ($a) => [$a['code'] => $a['value']])->all();

        return DB::transaction(function () use ($plan, $scope, $old, $share, $current, $agreed) {
            $kept = 0;
            if ($scope === 'new') {
                // Everyone active today keeps the split they are on.
                Employee::where('employment_status', 'Active')->whereNull('pay_structure')->get()
                    ->each(function (Employee $e) use ($old, &$kept) {
                        $e->forceFill(['pay_structure' => $old])->save();
                        $kept++;
                    });
            } else {
                Employee::whereNotNull('pay_structure')->get()->each(fn (Employee $e) => $e->forceFill(['pay_structure' => null])->save());
            }

            foreach ($plan['percentages'] as $code => $pct) {
                PayrollRule::where('code', $code)->update(['value' => $pct]);
            }

            Audit::record('payroll.pay_structure_changed', null,
                "Basic pay changed from {$current['share']}% to {$share}% of gross (" . ($scope === 'new' ? 'new hires only' : 'everyone' . ($agreed ? ', written agreement confirmed' : '')) . ')',
                ['before' => $old, 'after' => $plan['percentages'], 'scope' => $scope, 'agreed' => $agreed]);

            return ['changed' => count($plan['percentages']), 'kept' => $kept];
        });
    }
}
