<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One set of statutory rates (PAYE, NAPSA, NHIMA, SDL, termination tax) and
 * the month it starts from. Kept by ZamPayroll in the central database and
 * used by every company; clients can see the rates but not change them.
 *
 * status: active — used for payroll from effective_from onwards
 *         draft  — saved but not used yet (e.g. a Budget proposal not enacted)
 */
class StatutoryRateSet extends Model
{
    use Concerns\UsesLandlordDatabase;

    public const ACTIVE = 'active';
    public const DRAFT = 'draft';

    protected $fillable = ['effective_from', 'label', 'status', 'rates', 'notes', 'created_by', 'updated_by'];

    protected $casts = [
        'effective_from' => 'date',
        'rates' => 'array',
    ];

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
