<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * For tests written against the Advanced payroll screens: Simple mode is now
 * the default, so switch everyone to Advanced for the test and put back each
 * person's own choice afterwards.
 */
trait UsesAdvancedPayroll
{
    private bool $advancedPayrollSet = false;

    protected function useAdvancedPayroll(): void
    {
        if ($this->advancedPayrollSet || ! Schema::hasColumn('users', 'payroll_mode')) {
            return;
        }
        $was = User::query()->pluck('payroll_mode', 'id')->all();
        User::query()->update(['payroll_mode' => 'advanced']);
        $this->advancedPayrollSet = true;

        $this->beforeApplicationDestroyed(function () use ($was) {
            foreach ($was as $id => $mode) {
                User::whereKey($id)->update(['payroll_mode' => $mode]);
            }
        });
    }
}
