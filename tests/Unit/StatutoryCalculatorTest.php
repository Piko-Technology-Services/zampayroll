<?php

namespace Tests\Unit;

use App\Services\Statutory\StatutoryCalculator;
use PHPUnit\Framework\TestCase;

/** The statutory arithmetic on its own: same results as the old hard-coded engine for 2026. */
class StatutoryCalculatorTest extends TestCase
{
    /** The PAYE function the engine used before rates moved to the rate sets. */
    private function oldPaye(float $gross): float
    {
        $tax = 0;
        foreach ([[0, 5100, 0.00], [5100, 7100, 0.20], [7100, 9200, 0.30], [9200, null, 0.37]] as [$min, $max, $rate]) {
            if ($gross <= $min) {
                continue;
            }
            $tax += (min($gross, $max ?? $gross) - $min) * $rate;
        }

        return $tax;
    }

    public function test_2026_rates_match_the_old_engine(): void
    {
        $c = new StatutoryCalculator(StatutoryCalculator::defaults2026());

        for ($gross = 0; $gross <= 60000; $gross += 13.37) {
            $this->assertEqualsWithDelta($this->oldPaye($gross), $c->paye($gross), 0.000001, "PAYE at K {$gross}");
            $this->assertEqualsWithDelta(min($gross * 0.05, 1861.80), $c->napsaEmployee($gross), 0.000001, "NAPSA at K {$gross}");
            $this->assertEqualsWithDelta($gross * 0.7 * 0.01, $c->nhimaEmployee($gross * 0.7, $gross), 0.000001, "NHIMA at K {$gross}");
        }
        $this->assertSame(1861.80, $c->napsaCap());
        $this->assertSame(0.0, $c->paye(5100));
        $this->assertEqualsWithDelta(400.0, $c->paye(7100), 0.0001);
    }

    public function test_nhima_basis_and_employer_shares(): void
    {
        $rates = StatutoryCalculator::defaults2026();
        $rates['nhima']['basis'] = 'gross';
        $c = new StatutoryCalculator($rates);

        $this->assertEqualsWithDelta(100.0, $c->nhimaEmployee(7000, 10000), 0.0001, 'NHIMA on gross');
        $this->assertEqualsWithDelta(100.0, $c->nhimaEmployer(7000, 10000), 0.0001);
        $this->assertEqualsWithDelta(1861.80, $c->napsaEmployer(100000), 0.0001, 'employer NAPSA capped too');
        $this->assertEqualsWithDelta(50.0, $c->sdl(10000), 0.0001, 'SDL 0.5%');
    }

    public function test_a_new_top_band(): void
    {
        $rates = StatutoryCalculator::defaults2026();
        $rates['paye']['bands'] = [
            ['upto' => 5100, 'rate' => 0], ['upto' => 7100, 'rate' => 20], ['upto' => 9200, 'rate' => 30],
            ['upto' => 37000, 'rate' => 37], ['upto' => null, 'rate' => 39.5],
        ];
        $c = new StatutoryCalculator($rates);

        $expected = 2000 * 0.20 + 2100 * 0.30 + (37000 - 9200) * 0.37 + 3000 * 0.395;
        $this->assertEqualsWithDelta($expected, $c->paye(40000), 0.0001);
        $this->assertEqualsWithDelta($this->oldPaye(30000), $c->paye(30000), 0.0001, 'below the new band nothing changes');
    }

    public function test_validation_catches_bad_sets(): void
    {
        $this->assertSame([], StatutoryCalculator::validate(StatutoryCalculator::defaults2026()));

        $bad = StatutoryCalculator::defaults2026();
        $bad['paye']['bands'][1]['upto'] = 4000;          // goes down
        $bad['napsa']['employee_rate'] = 150;              // over 100%
        $bad['nhima']['basis'] = 'net';
        $errors = StatutoryCalculator::validate($bad);

        $this->assertArrayHasKey('paye.1.upto', $errors);
        $this->assertArrayHasKey('napsa.employee_rate', $errors);
        $this->assertArrayHasKey('nhima.basis', $errors);
    }
}
