<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollRunAdjustment extends Model
{
    use \App\Models\Concerns\BelongsToCompany;

    protected $fillable = [
        'payroll_run_id',
        'employee_id',
        'payroll_rule_id',
        'loan_id',              // set by LoanRepaymentService
        'overtime_request_id',  // set when approved overtime is pulled into the run
        'exit_case_id',         // set by ExitService (final pay lines)
        'pay_advance_id',       // set by PayOnDemandService (recovery of earned pay drawn early)
        'name',
        'type',           // 'earning' | 'deduction'
        'formula_type',   // 'fixed' | 'percentage'
        'value',
        'tax_profile',    // 'taxable' | 'napsa_only' | 'non_taxable'  (earnings only)
        'active',
    ];

    /*
    |--------------------------------------------------------------------------
    | TAX PROFILE CONSTANTS
    |--------------------------------------------------------------------------
    */
    const TAX_TAXABLE     = 'taxable';      // PAYE + NAPSA
    const TAX_NAPSA_ONLY  = 'napsa_only';   // NAPSA only — Gratuity, PILON, Ex gratia
    const TAX_NON_TAXABLE = 'non_taxable';  // Neither

    /*
    |--------------------------------------------------------------------------
    | RELATIONS
    |--------------------------------------------------------------------------
    */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS — used by the engine to route into the correct tax base
    |--------------------------------------------------------------------------
    */
    public function isPAYEable(): bool
    {
        // Only earning adjustments with 'taxable' profile enter the PAYE base
        return $this->type === 'earning'
            && $this->tax_profile === self::TAX_TAXABLE;
    }

    public function isNAPSAable(): bool
    {
        // Both 'taxable' and 'napsa_only' earnings enter the NAPSA base
        return $this->type === 'earning'
            && in_array($this->tax_profile, [self::TAX_TAXABLE, self::TAX_NAPSA_ONLY]);
    }

    public function isFullyExempt(): bool
    {
        return $this->type === 'earning'
            && $this->tax_profile === self::TAX_NON_TAXABLE;
    }
}