<?php

namespace App\Http\Controllers;

use App\Models\PayAdvance;
use App\Services\PayOnDemand\PayOnDemandService;
use App\Support\Tenancy;
use App\Support\TeamScope;
use Illuminate\Http\Request;

/**
 * Pay on demand: requests to review, payouts to record, and the company's limits.
 */
class PayOnDemandController extends Controller
{
    public function __construct(private PayOnDemandService $pod)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->query('status', 'pending');
        $base = fn () => TeamScope::restrict(PayAdvance::query()->with(['employee', 'reviewedBy', 'disbursedBy', 'run']), $user);

        $list = $base()->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->query('q'), fn ($q, $term) => $q->whereHas('employee', fn ($e) => $e->where(fn ($w) => $w
                ->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%")->orWhere('employee_id', 'like', "%{$term}%"))))
            ->latest()->paginate(30)->withQueryString();

        $month = now()->format('Y-m');

        return view('dashboard.pay-on-demand.index', [
            'list'     => $list,
            'status'   => $status,
            'settings' => $this->pod->settings(),
            'service'  => $this->pod,
            'counts'   => collect(PayAdvance::STATUSES)->keys()->mapWithKeys(fn ($s) => [$s => $base()->where('status', $s)->count()])->all(),
            'totals'   => [
                'this_month'  => (float) $base()->where('period', $month)->whereIn('status', ['paid', 'recovered'])->sum('amount'),
                'to_recover'  => (float) $base()->where('status', 'paid')->sum('amount'),
                'awaiting'    => (float) $base()->where('status', 'approved')->sum('amount'),
                'people'      => $base()->where('period', $month)->whereIn('status', ['paid', 'recovered'])->distinct('employee_id')->count('employee_id'),
            ],
        ]);
    }

    public function approve(Request $request, PayAdvance $payAdvance)
    {
        $this->authorizeAdvance($request, $payAdvance);
        $request->validate(['comment' => 'nullable|string|max:500']);
        $this->pod->approve($payAdvance, $request->user(), $request->input('comment'));

        return back()->with('success', 'Approved. Next: record the payout once the money is sent.');
    }

    public function reject(Request $request, PayAdvance $payAdvance)
    {
        $this->authorizeAdvance($request, $payAdvance);
        $request->validate(['comment' => 'nullable|string|max:500']);
        $this->pod->reject($payAdvance, $request->user(), $request->input('comment'));

        return back()->with('success', 'Request rejected.');
    }

    public function cancel(Request $request, PayAdvance $payAdvance)
    {
        $this->authorizeAdvance($request, $payAdvance);
        $this->pod->cancel($payAdvance, $request->user(), $request->input('reason'));

        return back()->with('success', 'Request cancelled.');
    }

    public function disburse(Request $request, PayAdvance $payAdvance)
    {
        $this->authorizeAdvance($request, $payAdvance);
        $data = $request->validate(['date' => 'required|date', 'method' => 'required|string|max:30', 'reference' => 'nullable|string|max:120']);
        $adv = $this->pod->disburse($payAdvance, $request->user(), $data);

        return back()->with('success', 'Payout recorded for ' . $adv->employee->full_name . '. It comes off the ' . \Carbon\Carbon::createFromFormat('Y-m', $adv->period)->format('F Y') . ' payroll automatically.');
    }

    public function settings(Request $request)
    {
        $data = $request->validate([
            'enabled' => 'nullable|boolean', 'max_percent' => 'required|numeric|min:1|max:100', 'min_amount' => 'required|numeric|min:0',
            'max_requests' => 'required|integer|min:1|max:10', 'cutoff_days' => 'required|integer|min:0|max:20', 'fee' => 'nullable|numeric|min:0',
            'auto_approve' => 'nullable|boolean', 'exclude_probation' => 'nullable|boolean',
        ]);
        $this->pod->saveSettings(Tenancy::company(), [
            'enabled' => $request->boolean('enabled'), 'auto_approve' => $request->boolean('auto_approve'), 'exclude_probation' => $request->boolean('exclude_probation'),
        ] + $data);

        return back()->with('success', $request->boolean('enabled') ? 'Pay on demand settings saved. Employees see it in their portal.' : 'Pay on demand is switched off.');
    }

    private function authorizeAdvance(Request $request, PayAdvance $adv): void
    {
        abort_unless(TeamScope::canSee($request->user(), $adv->employee), 404);
    }
}
