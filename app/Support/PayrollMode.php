<?php

namespace App\Support;

use App\Models\User;

/**
 * Simple or Advanced payroll screens. Simple is the default; each person's
 * last choice is remembered (users.payroll_mode).
 */
class PayrollMode
{
    public const SIMPLE = 'simple';
    public const ADVANCED = 'advanced';

    public static function for(?User $user): string
    {
        return $user?->payroll_mode === self::ADVANCED ? self::ADVANCED : self::SIMPLE;
    }

    public static function isSimple(?User $user): bool
    {
        return static::for($user) === self::SIMPLE;
    }
}
