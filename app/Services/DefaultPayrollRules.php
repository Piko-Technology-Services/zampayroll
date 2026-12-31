<?php

namespace App\Services;

use App\Models\PayrollRule;
use App\Support\Tenancy;

/**
 * The standard Zambian payroll rule set (PAYE, NAPSA, NHIMA, allowances,
 * deductions...). Every company gets its own copy so rule edits made by one
 * company never affect another.
 */
class DefaultPayrollRules
{
    public static function definitions(): array
    {
        $rules = [

        // =========================
        // BASIC PAY
        // =========================
        [
            'name' => 'Basic Pay',
            'code' => 'P00',
            'type' => 'earning',
            'category' => 'basic',
            'formula_type' => 'fixed',
            'value' => 0,
            'applies_to' => 'BASICPAY',
            'tax_profile' => 'non_taxable',
            'is_statutory' => 0,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 1,
            'sort_order' => 1,
            'description' => 'Base salary',
            'active' => 1,
        ],

        // =========================
        // BUILT-IN ALLOWANCES
        // =========================
        [
            'name' => 'Housing Allowance',
            'code' => 'P01',
            'type' => 'earning',
            'category' => 'allowance',
            'formula_type' => 'percentage',
            'value' => 30.00,
            'applies_to' => 'BASICPAY',
            'tax_profile' => 'taxable',
            'is_statutory' => 0,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 1,
            'sort_order' => 2,
            'description' => 'Housing allowance',
            'active' => 1,
        ],

        [
            'name' => 'Lunch Allowance',
            'code' => 'P02',
            'type' => 'earning',
            'category' => 'allowance',
            'formula_type' => 'percentage',
            'value' => 5.85,
            'applies_to' => 'BASICPAY',
            'tax_profile' => 'taxable',
            'is_statutory' => 0,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 1,
            'sort_order' => 3,
            'description' => 'Lunch allowance',
            'active' => 1,
        ],

        [
            'name' => 'Transport Allowance',
            'code' => 'P03',
            'type' => 'earning',
            'category' => 'allowance',
            'formula_type' => 'percentage',
            'value' => 7.00,
            'applies_to' => 'BASICPAY',
            'tax_profile' => 'taxable',
            'is_statutory' => 0,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 1,
            'sort_order' => 4,
            'description' => 'Transport allowance',
            'active' => 1,
        ],

        // =========================
        // VARIABLE EARNINGS
        // =========================
        [
            'name' => 'Overtime',
            'code' => 'P04',
            'type' => 'earning',
            'category' => 'overtime',
            'formula_type' => 'fixed',
            'value' => 0,
            'applies_to' => 'GROSSPAY',
            'tax_profile' => 'taxable',
            'is_statutory' => 0,
            'is_recurring' => 0,
            'requires_assignment' => 1,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 0,
            'sort_order' => 10,
            'description' => 'Overtime payment',
            'active' => 1,
        ],

        [
            'name' => 'Bonus',
            'code' => 'P05',
            'type' => 'earning',
            'category' => 'bonus',
            'formula_type' => 'fixed',
            'value' => 0,
            'applies_to' => 'GROSSPAY',
            'tax_profile' => 'taxable',
            'is_statutory' => 0,
            'is_recurring' => 0,
            'requires_assignment' => 1,
            'affects_gross' => 1,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 0,
            'sort_order' => 11,
            'description' => 'Bonus payment',
            'active' => 1,
        ],

        // =========================
        // DEDUCTIONS
        // =========================
        [
            'name' => 'PAYE',
            'code' => 'D00',
            'type' => 'deduction',
            'category' => 'tax',
            'formula_type' => 'fixed',
            'value' => 0,
            'applies_to' => 'GROSSPAY',
            'tax_profile' => 'non_taxable',
            'is_statutory' => 1,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 0,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 0,
            'sort_order' => 90,
            'description' => 'Income tax (PAYE)',
            'active' => 1,
        ],

        [
            'name' => 'NAPSA',
            'code' => 'D01',
            'type' => 'deduction',
            'category' => 'pension',
            'formula_type' => 'percentage',
            'value' => 5.00,
            'applies_to' => 'GROSSPAY',
            'tax_profile' => 'non_taxable',
            'is_statutory' => 1,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 0,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 1,
            'sort_order' => 91,
            'description' => 'NAPSA contribution',
            'active' => 1,
        ],

        [
            'name' => 'NHIMA',
            'code' => 'D02',
            'type' => 'deduction',
            'category' => 'health',
            'formula_type' => 'percentage',
            'value' => 1.00,
            'applies_to' => 'BASICPAY',
            'tax_profile' => 'non_taxable',
            'is_statutory' => 1,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 0,
            'affects_net' => 1,
            'show_on_payslip' => 1,
            'is_pensionable' => 0,
            'sort_order' => 92,
            'description' => 'NHIMA contribution',
            'active' => 1,
        ],

        // =========================
        // CAPS (ENGINE CRITICAL)
        // =========================
        [
            'name' => 'NAPSA Cap',
            'code' => 'SYS01',
            'type' => 'system',
            'category' => 'cap',
            'formula_type' => 'fixed',
            'value' => 1861.80,
            'applies_to' => 'GROSSPAY',
            'tax_profile' => 'non_taxable',
            'is_statutory' => 1,
            'is_recurring' => 1,
            'requires_assignment' => 0,
            'affects_gross' => 0,
            'affects_net' => 0,
            'show_on_payslip' => 0,
            'is_pensionable' => 0,
            'sort_order' => 999,
            'description' => 'NAPSA contribution cap',
            'active' => 1,
        ],


            [
                'name' => 'Fuel Allowance',
                'code' => 'E012',
                'type' => 'earning',
                'category' => 'allowance',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 100,
                'description' => 'Fuel allowance',
                'active' => 1,
            ],
            [
                'name' => 'Travel Allowance',
                'code' => 'E014',
                'type' => 'earning',
                'category' => 'allowance',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 101,
                'description' => 'Travel allowance',
                'active' => 1,
            ],
            [
                'name' => 'Ex-Gratia',
                'code' => 'E016',
                'type' => 'earning',
                'category' => 'termination',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'napsa_only',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 102,
                'description' => 'Ex-gratia payment',
                'active' => 1,
            ],
            [
                'name' => 'Gratuity',
                'code' => 'E017',
                'type' => 'earning',
                'category' => 'termination',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'napsa_only',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 103,
                'description' => 'Gratuity payment',
                'active' => 1,
            ],
            [
                'name' => 'Leave Pay',
                'code' => 'E018',
                'type' => 'earning',
                'category' => 'leave',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 104,
                'description' => 'Leave pay',
                'active' => 1,
            ],
            [
                'name' => 'Payment In Lieu Of Notice',
                'code' => 'E020',
                'type' => 'earning',
                'category' => 'termination',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 1,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 105,
                'description' => 'Payment in lieu of notice',
                'active' => 1,
            ],


            [
                'name' => 'Staff Loan',
                'code' => 'D001',
                'type' => 'deduction',
                'category' => 'loan',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 200,
                'description' => 'Staff loan deduction',
                'active' => 1,
            ],
            [
                'name' => 'Salary Advance',
                'code' => 'D002',
                'type' => 'deduction',
                'category' => 'advance',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 201,
                'description' => 'Salary advance deduction',
                'active' => 1,
            ],
            [
                'name' => 'Union Subscription',
                'code' => 'D003',
                'type' => 'deduction',
                'category' => 'statutory',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 202,
                'description' => 'Union subscription deduction',
                'active' => 1,
            ],
            [
                'name' => 'Medical Scheme',
                'code' => 'D004',
                'type' => 'deduction',
                'category' => 'benefit',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 203,
                'description' => 'Medical scheme deduction',
                'active' => 1,
            ],
            [
                'name' => 'Life Insurance',
                'code' => 'D005',
                'type' => 'deduction',
                'category' => 'insurance',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 204,
                'description' => 'Life insurance deduction',
                'active' => 1,
            ],
            [
                'name' => 'Funeral Scheme',
                'code' => 'D006',
                'type' => 'deduction',
                'category' => 'insurance',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 205,
                'description' => 'Funeral scheme deduction',
                'active' => 1,
            ],
            [
                'name' => 'Court Order Garnishment',
                'code' => 'D007',
                'type' => 'deduction',
                'category' => 'legal',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 206,
                'description' => 'Court order garnishment',
                'active' => 1,
            ],
            [
                'name' => 'Savings Scheme',
                'code' => 'D009',
                'type' => 'deduction',
                'category' => 'savings',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'BASICPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 207,
                'description' => 'Savings scheme deduction',
                'active' => 1,
            ],
            [
                'name' => 'Company Property Recovery',
                'code' => 'D010',
                'type' => 'deduction',
                'category' => 'recovery',
                'formula_type' => 'fixed',
                'value' => 0,
                'applies_to' => 'GROSSPAY',
                'tax_profile' => 'non_taxable',
                'is_statutory' => 0,
                'is_recurring' => 1,
                'requires_assignment' => 1,
                'affects_gross' => 0,
                'affects_net' => 1,
                'show_on_payslip' => 1,
                'is_pensionable' => 0,
                'sort_order' => 208,
                'description' => 'Company property recovery',
                'active' => 1,
            ],

    ];

        // Loan repayment rule used by LoanRepaymentService (was seeded globally by an old migration).
        $rules[] = [
            'name'                => 'Loan Repayment',
            'code'                => 'D_LOAN',
            'type'                => 'deduction',
            'category'            => 'loan',
            'formula_type'        => 'fixed',
            'value'               => 0,
            'is_statutory'        => 0,
            'requires_assignment' => 1,
            'affects_gross'       => 0,
            'active'              => 1,
        ];

        // Exits & final pay, and pay on demand (see App\Services\Exits and App\Services\PayOnDemand).
        // Tax profiles follow the existing termination rules (Gratuity, Ex-Gratia): NAPSA only.
        // Companies can change them under Payroll rules if their tax adviser says otherwise.
        $rules[] = [
            'name' => 'Redundancy / Severance Pay', 'code' => 'E021', 'type' => 'earning', 'category' => 'termination',
            'formula_type' => 'fixed', 'value' => 0, 'applies_to' => 'BASICPAY', 'tax_profile' => 'napsa_only',
            'is_statutory' => 0, 'is_recurring' => 0, 'requires_assignment' => 1, 'affects_gross' => 0, 'affects_net' => 1,
            'show_on_payslip' => 1, 'is_pensionable' => 0, 'sort_order' => 106,
            'description' => 'Severance on redundancy, death or medical discharge (Employment Code Act s.54)', 'active' => 1,
        ];
        $rules[] = [
            'name' => 'Notice Not Served', 'code' => 'D011', 'type' => 'deduction', 'category' => 'recovery',
            'formula_type' => 'fixed', 'value' => 0, 'applies_to' => 'GROSSPAY', 'tax_profile' => 'non_taxable',
            'is_statutory' => 0, 'is_recurring' => 0, 'requires_assignment' => 1, 'affects_gross' => 0, 'affects_net' => 1,
            'show_on_payslip' => 1, 'is_pensionable' => 0, 'sort_order' => 209,
            'description' => 'Pay in lieu of notice the employee did not serve', 'active' => 1,
        ];
        $rules[] = [
            'name' => 'Pay on Demand Recovery', 'code' => 'D012', 'type' => 'deduction', 'category' => 'advance',
            'formula_type' => 'fixed', 'value' => 0, 'applies_to' => 'GROSSPAY', 'tax_profile' => 'non_taxable',
            'is_statutory' => 0, 'is_recurring' => 0, 'requires_assignment' => 1, 'affects_gross' => 0, 'affects_net' => 1,
            'show_on_payslip' => 1, 'is_pensionable' => 0, 'sort_order' => 210,
            'description' => 'Earned pay already drawn during the month', 'active' => 1,
        ];
        $rules[] = [
            'name' => 'Days Not Worked', 'code' => 'D014', 'type' => 'deduction', 'category' => 'absence',
            'formula_type' => 'fixed', 'value' => 0, 'applies_to' => 'GROSSPAY', 'tax_profile' => 'non_taxable',
            'is_statutory' => 0, 'is_recurring' => 0, 'requires_assignment' => 1, 'affects_gross' => 0, 'affects_net' => 1,
            'show_on_payslip' => 1, 'is_pensionable' => 0, 'sort_order' => 211,
            'description' => 'Working days after the last working day in a leaver\'s final month', 'active' => 1,
        ];

        return $rules;
    }

    /** Rules added for exits/final pay and pay on demand (seeded into existing companies by migration). */
    public const EXIT_AND_ADVANCE_CODES = ['E017', 'E018', 'E020', 'E021', 'D011', 'D012', 'D014'];

    /**
     * The rule with this code for the current company, created from the defaults if it
     * is missing (never overwrites a rule the company already has).
     */
    public static function ensure(string $code): ?PayrollRule
    {
        $rule = PayrollRule::where('code', $code)->first();
        if ($rule) {
            return $rule;
        }
        $def = collect(static::definitions())->firstWhere('code', $code);
        if (! $def || ! Tenancy::companyId()) {
            return null;
        }

        return PayrollRule::create($def + ['company_id' => Tenancy::companyId()]);
    }

    /**
     * Create (or refresh) the default rules for one company.
     */
    public static function seedFor(int $companyId): int
    {
        $count = 0;

        Tenancy::runAs($companyId, function () use ($companyId, &$count) {
            foreach (static::definitions() as $rule) {
                PayrollRule::updateOrCreate(
                    ['company_id' => $companyId, 'code' => $rule['code']],
                    $rule
                );
                $count++;
            }
        });

        return $count;
    }

    /**
     * Seed only when the company has no rules yet (safe to call repeatedly).
     */
    public static function ensureFor(int $companyId): void
    {
        $has = PayrollRule::withoutGlobalScope('company')->where('company_id', $companyId)->exists();

        if (! $has) {
            static::seedFor($companyId);
        }
    }
}
