<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\PayAdvance;
use App\Services\PayOnDemand\PayOnDemandService;
use Illuminate\Http\Request;

/** Employee self-service: draw part of the pay already earned this month. */
class PortalPayOnDemandController extends Controller
{
    public function index(Request $request, PayOnDemandService $pod)
    {
        $employee = $request->user()->employee;

        return view('portal.pay-on-demand', [
            'employee' => $employee,
            'a'        => $pod->availability($employee),
            'settings' => $pod->settings($employee->company_id),
            'history'  => PayAdvance::where('employee_id', $employee->id)->latest()->limit(24)->get(),
        ]);
    }

    public function store(Request $request, PayOnDemandService $pod)
    {
        $employee = $request->user()->employee;
        $data = $request->validate([
            'amount'    => 'required|numeric|min:1',
            'reason'    => 'nullable|string|max:500',
            'payout_to' => 'nullable|string|max:120',
        ]);
        $adv = $pod->request($employee, (float) $data['amount'], $data['reason'] ?? null, $request->user(), $data['payout_to'] ?? null);

        return redirect()->route('portal.pay-on-demand')->with('success', 'Request for K' . number_format((float) $adv->amount, 2) . ' sent.'
            . ($adv->auto_approved ? ' It was approved straight away — you\'ll be paid shortly.' : ' You\'ll see here when it is approved and paid.'));
    }

    public function cancel(Request $request, PayAdvance $payAdvance, PayOnDemandService $pod)
    {
        abort_unless((int) $payAdvance->employee_id === (int) $request->user()->employee_id, 404);
        $pod->cancel($payAdvance, $request->user(), 'Cancelled by the employee');

        return back()->with('success', 'Request cancelled.');
    }
}
