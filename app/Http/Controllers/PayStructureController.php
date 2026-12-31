<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\PayStructure;
use Illuminate\Http\Request;

/** Pay structure: how much of gross pay is basic pay, and what that costs. */
class PayStructureController extends Controller
{
    public function __construct(private PayStructure $structure)
    {
    }

    public function index(Request $request)
    {
        $current = $this->structure->current();
        $share = (float) $request->query('share', $current['share']);
        $share = max(PayStructure::MIN_SHARE, min(99, $share));
        $plan = $this->structure->plan($share);

        return view('dashboard.payroll.pay-structure', [
            'current' => $current,
            'share' => $share,
            'plan' => $plan,
            'preview' => $this->structure->preview($share),
            'options' => collect([50, 55, 60, 65, 70, 75])->push(round($current['share']))->unique()->sort()->values(),
            'keepingOwn' => Employee::where('employment_status', 'Active')->whereNotNull('pay_structure')->count(),
            'active' => Employee::where('employment_status', 'Active')->count(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'share' => 'required|numeric|min:' . PayStructure::MIN_SHARE . '|max:99',
            'scope' => 'required|in:new,everyone',
            'agreed' => 'nullable|boolean',
        ]);

        try {
            $result = $this->structure->apply((float) $data['share'], $data['scope'], $request->boolean('agreed'), $request->user()->id);
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $who = $data['scope'] === 'new'
            ? "New hires get the new split. {$result['kept']} current " . str('person')->plural($result['kept']) . ' keep their existing split.'
            : 'Everyone moves to the new split from the next payroll calculation.';

        return redirect()->route('payroll.rules.structure')->with('success', "Pay structure saved: basic pay is now {$data['share']}% of gross. {$who}");
    }
}
