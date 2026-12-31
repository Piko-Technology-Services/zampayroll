<?php

namespace App\Services\Statutory;

use App\Models\StatutoryRateSet;
use App\Support\Tenancy;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Finds the statutory rates for a pay period: the latest active rate set whose
 * effective_from is on or before the first day of that month.
 *
 * The rates are ZamPayroll's, not the client's. Company payroll rules with
 * these codes still exist (for names on payslips and history), but their
 * values are no longer used and clients cannot edit them.
 */
class StatutoryRates
{
    /** Company rule codes whose values now come from the rate set. */
    public const LOCKED_CODES = ['D00', 'D01', 'D02', 'SYS01'];

    /** Earnings whose tax treatment comes from the rate set: code => termination kind. */
    public const TERMINATION_CODES = ['E017' => 'gratuity', 'E021' => 'severance'];

    private static array $memo = [];
    private static ?bool $tableExists = null;

    /** @param string|CarbonInterface|null $period  'Y-m', a date, or null for this month */
    public static function forPeriod($period = null): StatutoryCalculator
    {
        $month = static::monthStart($period);
        $key = $month->format('Y-m');

        return static::$memo[$key] ??= new StatutoryCalculator(static::setFor($month)?->rates ?? StatutoryCalculator::defaults2026());
    }

    /** The rate set used for this month, or null when none is saved (2026 defaults apply). */
    public static function setFor($period = null): ?StatutoryRateSet
    {
        if (! static::tableExists()) {
            return null;
        }
        $month = static::monthStart($period);

        $set = StatutoryRateSet::query()
            ->where('status', StatutoryRateSet::ACTIVE)
            ->whereDate('effective_from', '<=', $month->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        if (! $set) {
            Log::warning('StatutoryRates: no active rate set for ' . $month->format('Y-m') . ' — using the 2026 defaults.');
        }

        return $set;
    }

    /** Forget cached rates (after an admin saves a rate set, and between tests). */
    public static function flush(): void
    {
        static::$memo = [];
        static::$tableExists = null;
    }

    public static function monthStart($period = null): Carbon
    {
        if ($period instanceof CarbonInterface) {
            return Carbon::instance($period)->startOfMonth()->startOfDay();
        }
        if (is_string($period) && preg_match('/^\d{4}-\d{2}$/', $period)) {
            return Carbon::createFromFormat('Y-m-d', $period . '-01')->startOfDay();
        }
        if (is_string($period) && $period !== '') {
            return Carbon::parse($period)->startOfMonth()->startOfDay();
        }

        return now()->startOfMonth()->startOfDay();
    }

    public static function isLockedCode(?string $code): bool
    {
        return $code !== null && in_array(strtoupper($code), static::LOCKED_CODES, true);
    }

    private static function tableExists(): bool
    {
        if (static::$tableExists === null) {
            try {
                static::$tableExists = Schema::connection(Tenancy::landlordConnection())->hasTable('statutory_rate_sets');
            } catch (\Throwable $e) {
                report($e);
                static::$tableExists = false;
            }
        }

        return static::$tableExists;
    }
}
