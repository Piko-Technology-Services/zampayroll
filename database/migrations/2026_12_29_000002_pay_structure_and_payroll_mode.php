<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * employees.pay_structure — an employee's own allowance percentages (of basic
 *   pay), kept when the company changes its pay structure for new hires only.
 *   Null = follow the company's payroll rules (as today).
 * users.payroll_mode — the last payroll view a person chose: simple | advanced.
 *   Null = simple.
 * Additive only; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees') && ! Schema::hasColumn('employees', 'pay_structure')) {
            Schema::table('employees', fn (Blueprint $t) => $t->json('pay_structure')->nullable());
        }
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'payroll_mode')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('payroll_mode', 20)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'pay_structure')) {
            Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('pay_structure'));
        }
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'payroll_mode')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('payroll_mode'));
        }
    }
};
