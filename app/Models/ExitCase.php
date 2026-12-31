<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person leaving (or finishing a fixed-term contract): what they are owed and owe,
 * who approved it, the exit checklist, and the payroll run that pays it.
 *
 *   draft → approved → in_payroll (lines added to the run) → paid (run approved)
 *   draft / approved / in_payroll → cancelled
 */
class ExitCase extends Model
{
    use \App\Models\Concerns\BelongsToCompany;

    public const OPEN = ['draft', 'approved', 'in_payroll'];

    public const STATUSES = [
        'draft'      => 'Being prepared',
        'approved'   => 'Approved — goes into the next payroll',
        'in_payroll' => 'In a payroll run',
        'paid'       => 'Paid and closed',
        'cancelled'  => 'Cancelled',
    ];

    /** Why someone is leaving. 'contract_renewal' pays gratuity but keeps the person employed. */
    public const REASONS = [
        'resignation'      => 'Resignation',
        'contract_end'     => 'Fixed-term contract ended',
        'contract_renewal' => 'Contract completed and renewed (gratuity only)',
        'redundancy'       => 'Redundancy',
        'dismissal'        => 'Dismissal',
        'retirement'       => 'Retirement',
        'death'            => 'Death in service',
        'medical'          => 'Medical discharge',
        'mutual'           => 'Mutual agreement',
        'other'            => 'Other',
    ];

    /** Months of basic pay per completed year of service (Employment Code Act s.54). */
    public const SEVERANCE_MONTHS = ['redundancy' => 2, 'death' => 2, 'medical' => 3];

    /** Reasons where the employer ends the employment, so unserved notice is paid out. */
    public const EMPLOYER_ENDS = ['redundancy', 'retirement', 'medical', 'mutual', 'other'];

    public const DEFAULT_CHECKLIST = [
        'letter'      => 'Resignation, termination or end-of-contract letter on file',
        'notice'      => 'Notice period agreed and dates confirmed',
        'property'    => 'Company property returned (laptop, phone, keys, ID card, uniform)',
        'access'      => 'System access removed (email, shared drives, ZamPayroll)',
        'handover'    => 'Work handed over',
        'interview'   => 'Exit interview held',
        'settlement'  => 'Final pay approved and paid',
        'certificate' => 'Certificate of service issued',
        'statutory'   => 'NAPSA and NHIMA records updated',
    ];

    protected $fillable = [
        'employee_id', 'reason', 'notice_given_on', 'last_working_day', 'notice_days_required', 'notice_days_served',
        'keeps_employment', 'renewal_end', 'prorate_final_month', 'leave_days', 'recover_loans', 'status', 'settlement',
        'total_earnings', 'total_deductions', 'checklist', 'previous_state', 'notes', 'payroll_run_id',
        'created_by', 'approved_by', 'approved_at', 'closed_at', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = [
        'notice_given_on'     => 'date',
        'last_working_day'    => 'date',
        'renewal_end'         => 'date',
        'keeps_employment'    => 'boolean',
        'prorate_final_month' => 'boolean',
        'recover_loans'       => 'boolean',
        'leave_days'          => 'decimal:2',
        'settlement'          => 'array',
        'checklist'           => 'array',
        'previous_state'      => 'array',
        'total_earnings'      => 'decimal:2',
        'total_deductions'    => 'decimal:2',
        'approved_at'         => 'datetime',
        'closed_at'           => 'datetime',
        'cancelled_at'        => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function accruals()
    {
        return $this->hasMany(GratuityAccrual::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? ucfirst((string) $this->reason);
    }

    /** @return array<int, array<string, mixed>> */
    public function lines(): array
    {
        return $this->settlement['lines'] ?? [];
    }

    public function checklistDone(): int
    {
        return collect($this->checklist ?? [])->where('done', true)->count();
    }

    public function netBeforeTax(): float
    {
        return round((float) $this->total_earnings - (float) $this->total_deductions, 2);
    }
}
