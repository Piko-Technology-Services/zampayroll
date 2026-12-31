<?php

namespace App\Services\Statutory;

/**
 * The statutory rates for one period (PAYE bands, NAPSA, NHIMA, SDL and how
 * termination payments are taxed), and the arithmetic that uses them.
 *
 * Plain PHP on purpose: no database or framework calls, so the numbers can be
 * tested on their own. The rates themselves are kept by ZamPayroll in
 * statutory_rate_sets (see StatutoryRates) and are read-only for clients.
 */
class StatutoryCalculator
{
    public const NHIMA_BASES = ['basic', 'gross'];
    public const TAX_PROFILES = ['taxable', 'napsa_only', 'non_taxable'];

    private array $rates;

    public function __construct(array $rates)
    {
        $this->rates = static::normalise($rates);
    }

    /** The rates in force for 2026 (also the fallback if no rate set has been saved yet). */
    public static function defaults2026(): array
    {
        return [
            'paye' => ['bands' => [
                ['upto' => 5100, 'rate' => 0],
                ['upto' => 7100, 'rate' => 20],
                ['upto' => 9200, 'rate' => 30],
                ['upto' => null, 'rate' => 37],
            ]],
            'napsa' => ['employee_rate' => 5, 'employer_rate' => 5, 'monthly_ceiling' => 37236],
            'nhima' => ['employee_rate' => 1, 'employer_rate' => 1, 'basis' => 'basic'],
            'sdl' => ['rate' => 0.5],
            'termination' => ['gratuity' => 'napsa_only', 'severance' => 'napsa_only'],
        ];
    }

    /** Fill gaps from the 2026 defaults and cast every value to its type. */
    public static function normalise(array $r): array
    {
        $d = static::defaults2026();
        $bands = [];
        foreach ((array) ($r['paye']['bands'] ?? $d['paye']['bands']) as $b) {
            $upto = $b['upto'] ?? null;
            $bands[] = ['upto' => ($upto === null || $upto === '') ? null : (float) $upto, 'rate' => (float) ($b['rate'] ?? 0)];
        }

        return [
            'paye' => ['bands' => $bands],
            'napsa' => [
                'employee_rate'   => (float) ($r['napsa']['employee_rate'] ?? $d['napsa']['employee_rate']),
                'employer_rate'   => (float) ($r['napsa']['employer_rate'] ?? $d['napsa']['employer_rate']),
                'monthly_ceiling' => (float) ($r['napsa']['monthly_ceiling'] ?? $d['napsa']['monthly_ceiling']),
            ],
            'nhima' => [
                'employee_rate' => (float) ($r['nhima']['employee_rate'] ?? $d['nhima']['employee_rate']),
                'employer_rate' => (float) ($r['nhima']['employer_rate'] ?? $d['nhima']['employer_rate']),
                'basis'         => in_array($r['nhima']['basis'] ?? null, static::NHIMA_BASES, true) ? $r['nhima']['basis'] : $d['nhima']['basis'],
            ],
            'sdl' => ['rate' => (float) ($r['sdl']['rate'] ?? $d['sdl']['rate'])],
            'termination' => [
                'gratuity'  => in_array($r['termination']['gratuity'] ?? null, static::TAX_PROFILES, true) ? $r['termination']['gratuity'] : $d['termination']['gratuity'],
                'severance' => in_array($r['termination']['severance'] ?? null, static::TAX_PROFILES, true) ? $r['termination']['severance'] : $d['termination']['severance'],
            ],
        ];
    }

    /**
     * Problems with a rate set, as [field => message]. Empty when it is usable.
     */
    public static function validate(array $r): array
    {
        $errors = [];
        $bands = array_values((array) ($r['paye']['bands'] ?? []));
        if (count($bands) < 1) {
            $errors['paye'] = 'Add at least one PAYE band.';
        }
        $last = 0.0;
        foreach ($bands as $i => $b) {
            $rate = $b['rate'] ?? null;
            if (! is_numeric($rate) || $rate < 0 || $rate > 100) {
                $errors["paye.$i.rate"] = 'Each PAYE rate must be between 0 and 100%.';
            }
            $upto = $b['upto'] ?? null;
            $isLast = $i === count($bands) - 1;
            if ($isLast && $upto !== null && $upto !== '') {
                $errors["paye.$i.upto"] = 'The last PAYE band has no upper limit.';
            }
            if (! $isLast) {
                if (! is_numeric($upto) || (float) $upto <= $last) {
                    $errors["paye.$i.upto"] = 'PAYE band limits must go up from one band to the next.';
                } else {
                    $last = (float) $upto;
                }
            }
        }
        foreach (['napsa.employee_rate', 'napsa.employer_rate', 'nhima.employee_rate', 'nhima.employer_rate', 'sdl.rate'] as $key) {
            [$a, $b] = explode('.', $key);
            $v = $r[$a][$b] ?? null;
            if (! is_numeric($v) || $v < 0 || $v > 100) {
                $errors[$key] = 'Rates must be between 0 and 100%.';
            }
        }
        $ceiling = $r['napsa']['monthly_ceiling'] ?? null;
        if (! is_numeric($ceiling) || $ceiling <= 0) {
            $errors['napsa.monthly_ceiling'] = 'Enter the NAPSA monthly earnings ceiling.';
        }
        if (! in_array($r['nhima']['basis'] ?? null, static::NHIMA_BASES, true)) {
            $errors['nhima.basis'] = 'NHIMA is worked out on basic or gross pay.';
        }
        foreach (['gratuity', 'severance'] as $k) {
            if (! in_array($r['termination'][$k] ?? null, static::TAX_PROFILES, true)) {
                $errors["termination.$k"] = 'Choose how this payment is taxed.';
            }
        }

        return $errors;
    }

    public function toArray(): array
    {
        return $this->rates;
    }

    public function bands(): array
    {
        return $this->rates['paye']['bands'];
    }

    /** PAYE on one month's chargeable pay, using the progressive bands. */
    public function paye(float $chargeable): float
    {
        $tax = 0.0;
        $lower = 0.0;
        foreach ($this->bands() as $band) {
            if ($chargeable <= $lower) {
                break;
            }
            $upper = $band['upto'] ?? $chargeable;
            $slice = min($chargeable, $upper) - $lower;
            if ($slice > 0) {
                $tax += $slice * $band['rate'] / 100;
            }
            if ($band['upto'] === null) {
                break;
            }
            $lower = (float) $band['upto'];
        }

        return $tax;
    }

    public function napsaEmployeeRate(): float
    {
        return $this->rates['napsa']['employee_rate'];
    }

    public function napsaEmployerRate(): float
    {
        return $this->rates['napsa']['employer_rate'];
    }

    public function napsaCeiling(): float
    {
        return $this->rates['napsa']['monthly_ceiling'];
    }

    /** The most an employee pays to NAPSA in a month (ceiling × rate). */
    public function napsaCap(): float
    {
        return round($this->napsaCeiling() * $this->napsaEmployeeRate() / 100, 2);
    }

    public function napsaEmployerCap(): float
    {
        return round($this->napsaCeiling() * $this->napsaEmployerRate() / 100, 2);
    }

    public function napsaEmployee(float $pensionable): float
    {
        return min(max(0.0, $pensionable) * $this->napsaEmployeeRate() / 100, $this->napsaCap());
    }

    public function napsaEmployer(float $pensionable): float
    {
        return min(max(0.0, $pensionable) * $this->napsaEmployerRate() / 100, $this->napsaEmployerCap());
    }

    public function nhimaBasis(): string
    {
        return $this->rates['nhima']['basis'];
    }

    public function nhimaEmployeeRate(): float
    {
        return $this->rates['nhima']['employee_rate'];
    }

    public function nhimaEmployerRate(): float
    {
        return $this->rates['nhima']['employer_rate'];
    }

    /** The pay NHIMA is worked out on: basic or gross, as the rate set says. */
    public function nhimaBase(float $basic, float $gross): float
    {
        return max(0.0, $this->nhimaBasis() === 'gross' ? $gross : $basic);
    }

    public function nhimaEmployee(float $basic, float $gross): float
    {
        return $this->nhimaBase($basic, $gross) * $this->nhimaEmployeeRate() / 100;
    }

    public function nhimaEmployer(float $basic, float $gross): float
    {
        return $this->nhimaBase($basic, $gross) * $this->nhimaEmployerRate() / 100;
    }

    public function sdlRate(): float
    {
        return $this->rates['sdl']['rate'];
    }

    /** Skills Development Levy, paid by the employer on gross emoluments. */
    public function sdl(float $emoluments): float
    {
        return max(0.0, $emoluments) * $this->sdlRate() / 100;
    }

    /** How gratuity or severance is taxed: taxable, napsa_only or non_taxable. */
    public function terminationProfile(string $kind): ?string
    {
        return $this->rates['termination'][$kind] ?? null;
    }

    /** One line per rule, in words, for read-only screens. */
    public function summary(): array
    {
        $bands = [];
        $lower = 0.0;
        foreach ($this->bands() as $b) {
            $bands[] = static::num($b['rate']) . '% ' . ($b['upto'] === null ? 'above K ' . number_format($lower, 2) : 'to K ' . number_format($b['upto'], 2));
            $lower = (float) ($b['upto'] ?? $lower);
        }
        $profile = ['taxable' => 'PAYE and NAPSA', 'napsa_only' => 'NAPSA only, no PAYE', 'non_taxable' => 'no PAYE or NAPSA'];

        return [
            'paye'  => implode(' · ', $bands),
            'napsa' => static::num($this->napsaEmployeeRate()) . '% employee + ' . static::num($this->napsaEmployerRate()) . '% employer of gross pay, up to K '
                . number_format($this->napsaCap(), 2) . ' each (ceiling K ' . number_format($this->napsaCeiling(), 2) . ')',
            'nhima' => static::num($this->nhimaEmployeeRate()) . '% employee + ' . static::num($this->nhimaEmployerRate()) . '% employer of ' . $this->nhimaBasis() . ' pay',
            'sdl'   => static::num($this->sdlRate()) . '% of gross emoluments, paid by the employer',
            'gratuity'  => 'Gratuity: ' . $profile[$this->terminationProfile('gratuity')],
            'severance' => 'Severance and redundancy pay: ' . $profile[$this->terminationProfile('severance')],
        ];
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
