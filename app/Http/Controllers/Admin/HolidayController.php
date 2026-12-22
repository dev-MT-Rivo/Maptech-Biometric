<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HolidayController extends Controller
{
    public function index()
    {
        $holidays = Holiday::query()
            ->orderBy('date')
            ->orderBy('name')
            ->paginate(15);

        return view('admin.holidays.index', compact('holidays'));
    }

    public function create()
    {
        return view('admin.holidays.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'date' => ['required', 'date', Rule::unique('holidays', 'date')],
            'type' => ['required', Rule::in(Holiday::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        Holiday::create($validated);

        return redirect()->route('admin.holidays.index')->with('success', 'Holiday created.');
    }

    public function edit(Holiday $holiday)
    {
        return view('admin.holidays.edit', compact('holiday'));
    }

    public function update(Request $request, Holiday $holiday)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'date' => ['required', 'date', Rule::unique('holidays', 'date')->ignore($holiday->getKey())],
            'type' => ['required', Rule::in(Holiday::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $holiday->update($validated);

        return redirect()->route('admin.holidays.index')->with('success', 'Holiday updated.');
    }

    public function destroy(Holiday $holiday)
    {
        $holiday->delete();

        return redirect()->route('admin.holidays.index')->with('success', 'Holiday deleted.');
    }
}
