<?php

use App\Services\DefaultPayrollRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exits & final pay, gratuity accrual, and pay on demand (earned wage access).
 *
 *  - gratuity_accruals: one row per approved payslip for staff on fixed-term contracts
 *    (25% of basic by default, Employment Code Act s.54), so the liability is always known.
 *  - exit_cases: one leaver's final settlement (leave payout, notice, gratuity, redundancy,
 *    loan recovery), its approval, the exit checklist and the payroll run that pays it.
 *  - pay_advances: employees draw part of the pay they've already earned this month;
 *    the advance is recovered automatically in that month's payroll.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'gratuity_settings')) {
                $table->json('gratuity_settings')->nullable();
                $table->json('pay_on_demand_settings')->nullable();
            }
        });

        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'exit_date')) {
                $table->date('exit_date')->nullable();
                $table->string('exit_reason', 40)->nullable();
            }
        });

        if (! Schema::hasTable('gratuity_accruals')) {
            Schema::create('gratuity_accruals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->index();
                $table->foreignId('employee_id')->index();
                $table->foreignId('payroll_run_id')->nullable()->index();
                $table->foreignId('payroll_id')->nullable()->unique();
                $table->string('period', 7);                      // YYYY-MM
                $table->decimal('basic_pay', 14, 2)->default(0);
                $table->decimal('rate', 5, 2)->default(25);
                $table->decimal('amount', 14, 2)->default(0);
                $table->string('source', 20)->default('payroll'); // payroll | history | opening
                $table->string('status', 20)->default('accrued'); // accrued | paid
                $table->foreignId('exit_case_id')->nullable()->index();
                $table->timestamp('paid_at')->nullable();
                $table->string('note', 255)->nullable();
                $table->foreignId('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('exit_cases')) {
            Schema::create('exit_cases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->index();
                $table->foreignId('employee_id')->index();
                $table->string('reason', 30);
                $table->date('notice_given_on')->nullable();
                $table->date('last_working_day');
                $table->unsignedSmallInteger('notice_days_required')->nullable();
                $table->unsignedSmallInteger('notice_days_served')->nullable();
                $table->boolean('keeps_employment')->default(false);   // contract renewed: gratuity only
                $table->date('renewal_end')->nullable();
                $table->boolean('prorate_final_month')->default(true);
                $table->decimal('leave_days', 8, 2)->nullable();       // override of the leave balance to pay
                $table->boolean('recover_loans')->default(true);
                $table->string('status', 20)->default('draft');        // draft | approved | in_payroll | paid | cancelled
                $table->json('settlement')->nullable();
                $table->decimal('total_earnings', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->json('checklist')->nullable();
                $table->json('previous_state')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('payroll_run_id')->nullable()->index();
                $table->foreignId('created_by')->nullable();
                $table->foreignId('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pay_advances')) {
            Schema::create('pay_advances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->index();
                $table->foreignId('employee_id')->index();
                $table->string('period', 7);                       // month the pay was earned, YYYY-MM
                $table->decimal('amount', 14, 2);
                $table->decimal('fee', 14, 2)->default(0);
                $table->decimal('earned_at_request', 14, 2)->default(0);
                $table->decimal('available_at_request', 14, 2)->default(0);
                $table->string('reason', 500)->nullable();
                $table->string('status', 20)->default('pending');  // pending | approved | paid | recovered | rejected | cancelled
                $table->boolean('auto_approved')->default(false);
                $table->foreignId('requested_by')->nullable();
                $table->foreignId('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_comment', 500)->nullable();
                $table->date('disbursed_at')->nullable();
                $table->foreignId('disbursed_by')->nullable();
                $table->string('disbursement_method', 30)->nullable();
                $table->string('disbursement_reference', 120)->nullable();
                $table->string('payout_to', 120)->nullable();      // mobile number or account at request time
                $table->foreignId('payroll_run_id')->nullable()->index();
                $table->timestamp('recovered_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->timestamps();
                $table->index(['employee_id', 'period']);
            });
        }

        Schema::table('payroll_run_adjustments', function (Blueprint $table) {
            if (! Schema::hasColumn('payroll_run_adjustments', 'exit_case_id')) {
                $table->foreignId('exit_case_id')->nullable()->index();
                $table->foreignId('pay_advance_id')->nullable()->index();
            }
        });

        // New payroll rules (redundancy, notice recovery, unpaid final-month days, pay-on-demand recovery)
        // for every existing company — added only where missing, so nobody's edited rules are touched.
        if (Schema::hasTable('payroll_rules') && Schema::hasTable('companies')) {
            $codes = DefaultPayrollRules::EXIT_AND_ADVANCE_CODES;
            $defs = collect(DefaultPayrollRules::definitions())->keyBy('code');
            foreach (DB::table('companies')->pluck('id') as $companyId) {
                foreach ($codes as $code) {
                    $exists = DB::table('payroll_rules')->where('company_id', $companyId)->where('code', $code)->exists();
                    if (! $exists && $defs->has($code)) {
                        $row = array_intersect_key($defs[$code], array_flip(Schema::getColumnListing('payroll_rules')));
                        DB::table('payroll_rules')->insert($row + ['company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            }
        }

        // Built-in roles get the new permissions.
        if (Schema::hasTable('company_roles')) {
            $add = ['hr' => ['exits.manage'], 'payroll' => ['exits.manage', 'exits.approve']];
            foreach ($add as $key => $perms) {
                foreach (DB::table('company_roles')->where('key', $key)->get() as $role) {
                    $current = json_decode($role->permissions ?? '[]', true) ?: [];
                    $merged = array_values(array_unique(array_merge($current, $perms)));
                    if ($merged !== $current) {
                        DB::table('company_roles')->where('id', $role->id)->update(['permissions' => json_encode($merged)]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('payroll_run_adjustments', function (Blueprint $table) {
            $table->dropColumn(['exit_case_id', 'pay_advance_id']);
        });
        Schema::dropIfExists('pay_advances');
        Schema::dropIfExists('exit_cases');
        Schema::dropIfExists('gratuity_accruals');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['exit_date', 'exit_reason']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['gratuity_settings', 'pay_on_demand_settings']);
        });
    }
};
