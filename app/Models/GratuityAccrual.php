<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Gratuity earned in one month by someone on a fixed-term contract
 * (a share of that month's basic pay). Created when a payroll run is approved,
 * or from past payslips / an opening balance. Marked "paid" when it is
 * settled through a leaver's (or renewing contract's) final pay.
 */
class GratuityAccrual extends Model
{
    use \App\Models\Concerns\BelongsToCompany;

    public const SOURCES = [
        'payroll' => 'Approved payslip',
        'history' => 'Rebuilt from a past payslip',
        'opening' => 'Opening balance (before ZamPayroll)',
    ];

    protected $fillable = [
        'employee_id', 'payroll_run_id', 'payroll_id', 'period', 'basic_pay', 'rate', 'amount',
        'source', 'status', 'exit_case_id', 'paid_at', 'note', 'created_by',
    ];

    protected $casts = [
        'basic_pay' => 'decimal:2',
        'rate'      => 'decimal:2',
        'amount'    => 'decimal:2',
        'paid_at'   => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function payroll()
    {
        return $this->belongsTo(Payroll::class);
    }

    public function exitCase()
    {
        return $this->belongsTo(ExitCase::class);
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? ucfirst((string) $this->source);
    }
}
