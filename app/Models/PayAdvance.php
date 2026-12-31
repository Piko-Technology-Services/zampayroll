<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pay on demand: part of the pay an employee has already earned this month, paid
 * before payday and recovered automatically in that month's payroll.
 *
 *   pending → approved → paid (money sent) → recovered (payroll approved)
 *   pending / approved → rejected or cancelled
 */
class PayAdvance extends Model
{
    use \App\Models\Concerns\BelongsToCompany;

    public const STATUSES = [
        'pending'   => 'Waiting for approval',
        'approved'  => 'Approved — not paid out yet',
        'paid'      => 'Paid — comes off this month\'s pay',
        'recovered' => 'Recovered from pay',
        'rejected'  => 'Rejected',
        'cancelled' => 'Cancelled',
    ];

    /** Count against the month's limit. */
    public const OUTSTANDING = ['pending', 'approved', 'paid'];

    protected $fillable = [
        'employee_id', 'period', 'amount', 'fee', 'earned_at_request', 'available_at_request', 'reason', 'status',
        'auto_approved', 'requested_by', 'reviewed_by', 'reviewed_at', 'review_comment', 'disbursed_at', 'disbursed_by',
        'disbursement_method', 'disbursement_reference', 'payout_to', 'payroll_run_id', 'recovered_at',
        'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = [
        'amount'               => 'decimal:2',
        'fee'                  => 'decimal:2',
        'earned_at_request'    => 'decimal:2',
        'available_at_request' => 'decimal:2',
        'auto_approved'        => 'boolean',
        'reviewed_at'          => 'datetime',
        'disbursed_at'         => 'date',
        'recovered_at'         => 'datetime',
        'cancelled_at'         => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function disbursedBy()
    {
        return $this->belongsTo(User::class, 'disbursed_by');
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    /** What comes off pay: the amount plus any fee. */
    public function recoveryAmount(): float
    {
        return round((float) $this->amount + (float) $this->fee, 2);
    }
}
