<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\StatutoryRateSet;
use App\Services\Statutory\StatutoryCalculator;
use App\Services\Statutory\StatutoryRates;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ZamPayroll admin: the statutory rates every company's payroll uses
 * (PAYE bands, NAPSA, NHIMA, SDL, tax treatment of gratuity and severance).
 * Each set starts from a month; the latest active set on or before a pay
 * period is the one used. Clients see these rates read-only.
 */
class StatutoryRatesController extends Controller
{
    public function index()
    {
        $sets = StatutoryRateSet::query()->orderByDesc('effective_from')->get();
        $current = StatutoryRates::setFor(now());

        return view('platform.statutory.index', [
            'sets' => $sets,
            'current' => $current,
            'summaries' => $sets->mapWithKeys(fn ($s) => [$s->id => (new StatutoryCalculator($s->rates ?? []))->summary()]),
        ]);
    }

    public function create(Request $request)
    {
        $from = StatutoryRateSet::query()->find($request->query('copy')) ?? StatutoryRateSet::query()->orderByDesc('effective_from')->first();
        $set = new StatutoryRateSet([
            'effective_from' => now()->addMonthNoOverflow()->startOfMonth(),
            'label' => '',
            'status' => StatutoryRateSet::DRAFT,
            'rates' => $from?->rates ?? StatutoryCalculator::defaults2026(),
        ]);

        return view('platform.statutory.form', ['set' => $set, 'rates' => StatutoryCalculator::normalise($set->rates), 'copiedFrom' => $from]);
    }

    public function store(Request $request)
    {
        [$meta, $rates] = $this->validated($request);

        $set = StatutoryRateSet::create($meta + ['rates' => $rates, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        StatutoryRates::flush();
        Audit::record('platform.statutory_rates_created', $set, "Statutory rates \"{$set->label}\" from {$set->effective_from->format('j M Y')} ({$set->status})", ['after' => $rates]);

        return redirect()->route('platform.statutory.index')->with('success', "Saved \"{$set->label}\".");
    }

    public function edit(StatutoryRateSet $set)
    {
        return view('platform.statutory.form', ['set' => $set, 'rates' => StatutoryCalculator::normalise($set->rates ?? []), 'copiedFrom' => null]);
    }

    public function update(Request $request, StatutoryRateSet $set)
    {
        [$meta, $rates] = $this->validated($request, $set);
        $before = ['meta' => $set->only(['effective_from', 'label', 'status']), 'rates' => $set->rates];

        $set->update($meta + ['rates' => $rates, 'updated_by' => $request->user()->id]);
        StatutoryRates::flush();
        Audit::record('platform.statutory_rates_updated', $set, "Statutory rates \"{$set->label}\" changed", ['before' => $before, 'after' => ['meta' => $meta, 'rates' => $rates]]);

        return redirect()->route('platform.statutory.index')
            ->with('success', "Saved \"{$set->label}\". Payroll runs not yet approved use the new rates when they are recalculated; approved runs keep their payslips.");
    }

    /** @return array{0: array, 1: array} [meta fields, rates] */
    private function validated(Request $request, ?StatutoryRateSet $set = null): array
    {
        $data = $request->validate([
            'effective_from' => 'required|date_format:Y-m',
            'label' => 'required|string|max:120',
            'status' => 'required|in:active,draft',
            'notes' => 'nullable|string|max:3000',
            'bands' => 'required|array|min:1|max:10',
            'bands.*.upto' => 'nullable|numeric|min:0',
            'bands.*.rate' => 'nullable|numeric|min:0|max:100',
            'napsa_employee_rate' => 'required|numeric|min:0|max:100',
            'napsa_employer_rate' => 'required|numeric|min:0|max:100',
            'napsa_monthly_ceiling' => 'required|numeric|min:1',
            'nhima_employee_rate' => 'required|numeric|min:0|max:100',
            'nhima_employer_rate' => 'required|numeric|min:0|max:100',
            'nhima_basis' => 'required|in:basic,gross',
            'sdl_rate' => 'required|numeric|min:0|max:100',
            'gratuity_profile' => 'required|in:taxable,napsa_only,non_taxable',
            'severance_profile' => 'required|in:taxable,napsa_only,non_taxable',
        ]);

        // Drop empty band rows the form adds for convenience; the last band has no upper limit.
        foreach ($data['bands'] as $b) {
            if (($b['upto'] ?? '') !== '' && ($b['rate'] ?? '') === '') {
                throw ValidationException::withMessages(['bands' => 'Every PAYE band with a limit needs a rate.']);
            }
        }
        $bands = collect($data['bands'])
            ->filter(fn ($b) => ($b['rate'] ?? '') !== '' && ($b['rate'] ?? null) !== null)
            ->map(fn ($b) => ['upto' => ($b['upto'] ?? '') === '' ? null : (float) $b['upto'], 'rate' => (float) $b['rate']])
            ->values()->all();

        $rates = [
            'paye' => ['bands' => $bands],
            'napsa' => [
                'employee_rate' => (float) $data['napsa_employee_rate'],
                'employer_rate' => (float) $data['napsa_employer_rate'],
                'monthly_ceiling' => (float) $data['napsa_monthly_ceiling'],
            ],
            'nhima' => [
                'employee_rate' => (float) $data['nhima_employee_rate'],
                'employer_rate' => (float) $data['nhima_employer_rate'],
                'basis' => $data['nhima_basis'],
            ],
            'sdl' => ['rate' => (float) $data['sdl_rate']],
            'termination' => ['gratuity' => $data['gratuity_profile'], 'severance' => $data['severance_profile']],
        ];

        $errors = StatutoryCalculator::validate($rates);
        if ($errors) {
            throw ValidationException::withMessages(['bands' => array_values($errors)[0]]);
        }

        $from = Carbon::createFromFormat('Y-m-d', $data['effective_from'] . '-01')->startOfDay();
        $clash = StatutoryRateSet::query()->whereDate('effective_from', $from->toDateString())
            ->when($set, fn ($q) => $q->whereKeyNot($set->getKey()))->exists();
        if ($clash) {
            throw ValidationException::withMessages(['effective_from' => 'There is already a rate set starting ' . $from->format('F Y') . '. Edit that one instead.']);
        }

        return [[
            'effective_from' => $from->toDateString(),
            'label' => $data['label'],
            'status' => $data['status'],
            'notes' => $data['notes'] ?? null,
        ], $rates];
    }
}
