<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\ExitCase;
use App\Services\Exits\ExitService;
use App\Services\Exits\GratuityService;
use App\Support\TeamScope;
use Illuminate\Http\Request;

/**
 * Exits & final pay: prepare a leaver's settlement, approve it (a second person),
 * tick off the exit checklist, and print the final settlement statement.
 * The money itself is paid through the payroll run for the last working month.
 */
class ExitController extends Controller
{
    public function __construct(private ExitService $exits)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->query('status', 'open');
        $base = fn () => TeamScope::restrict(ExitCase::query()->with(['employee', 'run', 'approvedBy']), $user);

        $cases = $base()
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ExitCase::OPEN))
            ->when(in_array($status, ['paid', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->latest('last_working_day')->paginate(30)->withQueryString();

        $ending = TeamScope::restrictEmployees(Employee::query(), $user)
            ->where('employment_status', 'Active')->whereNotNull('contract_end')
            ->whereDate('contract_end', '<=', now()->addDays(90))
            ->whereDoesntHave('exitCases', fn ($q) => $q->whereIn('status', ExitCase::OPEN))
            ->orderBy('contract_end')->get();

        return view('dashboard.exits.index', [
            'cases'  => $cases,
            'status' => $status,
            'ending' => $ending,
            'counts' => [
                'open'      => $base()->whereIn('status', ExitCase::OPEN)->count(),
                'paid'      => $base()->where('status', 'paid')->count(),
                'cancelled' => $base()->where('status', 'cancelled')->count(),
            ],
            'awaiting' => $base()->where('status', 'draft')->count(),
            'service'  => $this->exits,
        ]);
    }

    public function create(Request $request)
    {
        $employees = TeamScope::restrictEmployees(Employee::query(), $request->user())
            ->where('employment_status', 'Active')->orderBy('first_name')->get(['id', 'first_name', 'middle_name', 'last_name', 'employee_id', 'employment_nature', 'contract_start', 'contract_end', 'probation_end', 'position', 'department']);
        $selected = $request->query('employee') ? $employees->firstWhere('id', (int) $request->query('employee')) : null;

        return view('dashboard.exits.create', [
            'employees' => $employees,
            'selected'  => $selected,
            'reason'    => $request->query('reason', $selected?->contract_end && $selected->contract_end->lte(now()->addDays(90)) ? 'contract_end' : 'resignation'),
            'gratuity'  => app(GratuityService::class),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateFacts($request) + $request->validate(['employee_id' => 'required|integer']);
        $employee = Employee::findOrFail($data['employee_id']);
        abort_unless(TeamScope::canSee($request->user(), $employee), 404);
        $case = $this->exits->start($employee, $data, $request->user());

        return redirect()->route('exits.show', $case)->with('success', 'Final pay worked out for ' . $employee->full_name . '. Check each line, then send it for approval.');
    }

    public function show(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $exitCase->load(['employee', 'run', 'createdBy', 'approvedBy']);

        return view('dashboard.exits.show', [
            'case'     => $exitCase,
            'service'  => $this->exits,
            'gratuity' => app(GratuityService::class)->summary($exitCase->employee),
        ]);
    }

    public function update(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $this->exits->updateFacts($exitCase, $this->validateFacts($request));

        return back()->with('success', 'Recalculated with the new details.');
    }

    public function lines(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $data = $request->validate([
            'lines'               => 'array',
            'lines.*.amount'      => 'nullable|numeric|min:0',
            'lines.*.include'     => 'nullable',
            'extra'               => 'array',
            'extra.*.label'       => 'nullable|string|max:120',
            'extra.*.type'        => 'nullable|in:earning,deduction',
            'extra.*.amount'      => 'nullable|numeric|min:0',
            'extra.*.tax_profile' => 'nullable|in:taxable,napsa_only,non_taxable',
        ]);
        // Unticked checkboxes aren't sent: every line on the form not ticked is excluded.
        $edits = collect($exitCase->lines())->mapWithKeys(fn ($l) => [$l['key'] => [
            'include' => isset($data['lines'][$l['key']]['include']),
            'amount'  => $data['lines'][$l['key']]['amount'] ?? null,
        ]])->all();
        $this->exits->updateLines($exitCase, $edits, $data['extra'] ?? []);

        return back()->with('success', 'Final pay updated.');
    }

    public function recalculate(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        abort_unless($exitCase->isEditable(), 422);
        $this->exits->calculate($exitCase);

        return back()->with('success', 'Recalculated with today\'s leave balance, loans and gratuity. Your own changes were kept.');
    }

    public function approve(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $request->validate(['comment' => 'nullable|string|max:500']);
        $case = $this->exits->approve($exitCase, $request->user(), $request->input('comment'));

        return back()->with('success', 'Final pay approved. It goes into the ' . $case->last_working_day->format('F Y') . ' payroll the next time it is calculated.');
    }

    public function reopen(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $this->exits->reopen($exitCase, $request->user());

        return back()->with('success', 'Reopened. Make your changes and send it for approval again.');
    }

    public function cancel(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $request->validate(['reason' => 'nullable|string|max:500']);
        $this->exits->cancel($exitCase, $request->user(), $request->input('reason'));

        return redirect()->route('exits.index')->with('success', 'Exit cancelled. Nothing was paid.');
    }

    public function checklist(Request $request, ExitCase $exitCase, string $key)
    {
        $this->authorizeCase($request, $exitCase);
        $this->exits->toggleChecklist($exitCase, $key, $request->boolean('done'));

        return $request->wantsJson() ? response()->json(['ok' => true, 'done' => $exitCase->fresh()->checklistDone()]) : back();
    }

    public function addChecklist(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $request->validate(['label' => 'required|string|max:150']);
        $this->exits->addChecklistItem($exitCase, $request->input('label'));

        return back();
    }

    public function statement(Request $request, ExitCase $exitCase)
    {
        $this->authorizeCase($request, $exitCase);
        $exitCase->load(['employee', 'run.payrolls.items', 'createdBy', 'approvedBy']);
        $payroll = $exitCase->run?->payrolls->firstWhere('employee_id', $exitCase->employee_id);

        return view('dashboard.exits.statement', ['case' => $exitCase, 'payroll' => $payroll, 'company' => \App\Support\Tenancy::company()]);
    }

    /* ------------------------------------------------------------------ */

    private function authorizeCase(Request $request, ExitCase $case): void
    {
        abort_unless(TeamScope::canSee($request->user(), $case->employee), 404);
    }

    private function validateFacts(Request $request): array
    {
        return $request->validate([
            'reason'               => 'required|in:' . implode(',', array_keys(ExitCase::REASONS)),
            'last_working_day'     => 'required|date',
            'notice_given_on'      => 'nullable|date',
            'notice_days_required' => 'nullable|integer|min:0|max:365',
            'notice_days_served'   => 'nullable|integer|min:0|max:365',
            'renewal_end'          => 'nullable|date',
            'prorate_final_month'  => 'nullable|boolean',
            'leave_days'           => 'nullable|numeric|min:-365|max:365',
            'recover_loans'        => 'nullable|boolean',
            'notes'                => 'nullable|string|max:2000',
        ]) + ['prorate_final_month' => $request->boolean('prorate_final_month'), 'recover_loans' => $request->boolean('recover_loans')];
    }
}
