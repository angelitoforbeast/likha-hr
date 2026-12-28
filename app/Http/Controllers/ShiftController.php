<?php

namespace App\Http\Controllers;

use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ShiftController extends Controller
{
    /**
     * Only CEO can edit or delete existing shifts. Admin/HR can only add new ones.
     */
    protected function assertCeoOnly(): void
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'ceo') {
            abort(403, 'Only the CEO can edit or delete existing shifts. You may still add new ones.');
        }
    }

    public function index()
    {
        $shifts = Shift::withCount('employees')->orderBy('name')->get();
        return view('shifts.index', compact('shifts'));
    }

    public function create()
    {
        return view('shifts.form', ['shift' => null]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'                                  => 'required|string|max:255|unique:shifts,name',
            'start_time'                            => 'required|date_format:H:i',
            'end_time'                              => 'required|date_format:H:i',
            'lunch_start'                           => 'required|date_format:H:i',
            'lunch_end'                             => 'required|date_format:H:i',
            'required_work_minutes'                 => 'required|integer|min:1|max:1440',
            'grace_in_minutes'                      => 'required|integer|min:0|max:120',
            'grace_out_minutes'                     => 'required|integer|min:0|max:120',
            'lunch_inference_window_before_minutes' => 'required|integer|min:0|max:120',
            'lunch_inference_window_after_minutes'  => 'required|integer|min:0|max:120',
        ], [
            // The pages send 24-hour times; this is what a person reads if other text gets here.
            '*.date_format' => 'Type a time like 7:00 PM.',
        ]);

        Shift::create($validated);

        return redirect()->route('shifts.index')
            ->with('success', "Shift \"{$validated['name']}\" created successfully.");
    }

    public function edit(Shift $shift)
    {
        $this->assertCeoOnly();
        return view('shifts.form', compact('shift'));
    }

    public function update(Request $request, Shift $shift)
    {
        $this->assertCeoOnly();
        $validated = $request->validate([
            'name'                                  => 'required|string|max:255|unique:shifts,name,' . $shift->id,
            'start_time'                            => 'required|date_format:H:i',
            'end_time'                              => 'required|date_format:H:i',
            'lunch_start'                           => 'required|date_format:H:i',
            'lunch_end'                             => 'required|date_format:H:i',
            'required_work_minutes'                 => 'required|integer|min:1|max:1440',
            'grace_in_minutes'                      => 'required|integer|min:0|max:120',
            'grace_out_minutes'                     => 'required|integer|min:0|max:120',
            'lunch_inference_window_before_minutes' => 'required|integer|min:0|max:120',
            'lunch_inference_window_after_minutes'  => 'required|integer|min:0|max:120',
        ], [
            // The pages send 24-hour times; this is what a person reads if other text gets here.
            '*.date_format' => 'Type a time like 7:00 PM.',
        ]);

        $shift->update($validated);

        return redirect()->route('shifts.index')
            ->with('success', "Shift \"{$shift->name}\" updated successfully.");
    }

    public function destroy(Shift $shift)
    {
        $this->assertCeoOnly();
        $employeeCount = $shift->employees()->count();

        if ($employeeCount > 0) {
            return redirect()->route('shifts.index')
                ->with('error', "Cannot delete \"{$shift->name}\" — {$employeeCount} employee(s) are still assigned to this shift.");
        }

        $name = $shift->name;
        $shift->delete();

        return redirect()->route('shifts.index')
            ->with('success', "Shift \"{$name}\" deleted successfully.");
    }
}
