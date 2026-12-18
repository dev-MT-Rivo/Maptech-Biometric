<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Position;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PositionController extends Controller
{
    private const CSV_HEADERS = ['name', 'department', 'description', 'base_salary', 'is_active'];

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $positions = Position::with('department')->latest()->paginate(10);
        $positionCsvHeaders = self::CSV_HEADERS;

        return view('admin.positions.index', compact('positions', 'positionCsvHeaders'));
    }

    public function exportCsv()
    {
        $positions = Position::with('department')->orderBy('name')->lazy(500);

        return response()->streamDownload(function () use ($positions) {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the position CSV export stream.');
            }

            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, self::CSV_HEADERS, ',', '"', '\\');

                foreach ($positions as $position) {
                    fputcsv($output, [
                        $position->name,
                        $position->department?->name,
                        $position->description,
                        $position->base_salary,
                        $position->is_active ? '1' : '0',
                    ], ',', '"', '\\');
                }
            } finally {
                fclose($output);
            }
        }, 'positions-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function importCsv(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|extensions:csv|max:10240',
        ]);
        $path = $validated['file']->getRealPath();
        $input = $path ? fopen($path, 'rb') : false;

        if ($input === false) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be read.',
            ]);
        }

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $errorCount = 0;

        try {
            $headers = fgetcsv($input, 0, ',', '"', '\\');
            if ($headers === false) {
                throw ValidationException::withMessages([
                    'file' => 'The uploaded CSV file is empty.',
                ]);
            }

            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
            $headers = array_map(fn ($header) => strtolower(trim((string) $header)), $headers);
            $unknownHeaders = array_values(array_diff($headers, self::CSV_HEADERS));
            $missingHeaders = array_values(array_diff(self::CSV_HEADERS, $headers));
            if (count($headers) !== count(array_unique($headers)) || $unknownHeaders !== [] || $missingHeaders !== []) {
                $messages = [];
                if (count($headers) !== count(array_unique($headers))) {
                    $messages[] = 'CSV headers must not contain duplicates.';
                }
                if ($unknownHeaders !== []) {
                    $messages[] = 'Unsupported CSV headers: '.implode(', ', $unknownHeaders).'.';
                }
                if ($missingHeaders !== []) {
                    $messages[] = 'Required CSV headers are missing: '.implode(', ', $missingHeaders).'.';
                }

                throw ValidationException::withMessages(['file' => $messages]);
            }

            $rowNumber = 1;
            while (($columns = fgetcsv($input, 0, ',', '"', '\\')) !== false) {
                $rowNumber++;
                $columns = array_map(fn ($column) => trim((string) $column), $columns);
                if (count(array_filter($columns, fn ($column) => $column !== '')) === 0) {
                    continue;
                }

                if (count($columns) > count($headers)
                    && array_filter(array_slice($columns, count($headers)), fn ($column) => $column !== '') !== []) {
                    $skipped++;
                    $this->recordImportError($errors, $errorCount, $rowNumber, 'The row contains more values than the CSV header.');

                    continue;
                }

                $columns = array_slice(array_pad($columns, count($headers), ''), 0, count($headers));
                $row = array_combine($headers, $columns);
                $department = Department::query()->where('name', $row['department'])->first();
                if (! $department) {
                    $skipped++;
                    $this->recordImportError($errors, $errorCount, $rowNumber, 'The department name does not match an existing department.');

                    continue;
                }

                $row['description'] = $row['description'] === '' ? null : $row['description'];
                $row['base_salary'] = $row['base_salary'] === '' ? null : $row['base_salary'];
                $activeValue = strtolower($row['is_active']);
                if ($activeValue === '') {
                    $row['is_active'] = true;
                } elseif (in_array($activeValue, ['1', 'true', 'yes'], true)) {
                    $row['is_active'] = true;
                } elseif (in_array($activeValue, ['0', 'false', 'no'], true)) {
                    $row['is_active'] = false;
                } else {
                    $skipped++;
                    $this->recordImportError($errors, $errorCount, $rowNumber, 'The is_active value must be 1, 0, true, false, yes, or no.');

                    continue;
                }

                $validator = Validator::make($row, [
                    'name' => ['required', 'string', 'max:255', 'unique:positions,name'],
                    'description' => ['nullable', 'string'],
                    'base_salary' => ['nullable', 'numeric', 'min:0'],
                ]);
                if ($validator->fails()) {
                    $skipped++;
                    $this->recordImportError($errors, $errorCount, $rowNumber, $validator->errors()->first());

                    continue;
                }

                $position = Position::create([
                    'name' => $row['name'],
                    'department_id' => $department->id,
                    'description' => $row['description'],
                    'base_salary' => $row['base_salary'],
                    'is_active' => $row['is_active'],
                ]);
                ActivityLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'import_position',
                    'model' => 'Position',
                    'model_id' => $position->id,
                    'description' => "Imported position: {$position->name}",
                    'new_values' => $position->toArray(),
                ]);
                $imported++;
            }
        } finally {
            fclose($input);
        }

        return redirect()->route('admin.positions.index')->with('position_import_result', [
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
            'omitted_errors' => max(0, $errorCount - count($errors)),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $departments = Department::orderBy('name')->get();

        return view('admin.positions.create', compact('departments'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:positions,name',
            'department_id' => 'required|exists:departments,id',
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $position = Position::create([
            'name' => $request->name,
            'department_id' => $request->department_id,
            'description' => $request->description,
            'is_active' => $request->boolean('is_active'),
        ]);

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'create_position',
            'model' => 'Position',
            'model_id' => $position->id,
            'description' => "Created position: {$position->name}",
            'new_values' => $position->toArray(),
        ]);

        return redirect()->route('admin.positions.index')
            ->with('success', 'Position created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Position $position)
    {
        return view('admin.positions.show', compact('position'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Position $position)
    {
        $departments = Department::orderBy('name')->get();

        return view('admin.positions.edit', compact('position', 'departments'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Position $position)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:positions,name,'.$position->id,
            'department_id' => 'required|exists:departments,id',
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $oldValues = $position->toArray();
        $position->update([
            'name' => $request->name,
            'department_id' => $request->department_id,
            'description' => $request->description,
            'is_active' => $request->boolean('is_active'),
        ]);

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'update_position',
            'model' => 'Position',
            'model_id' => $position->id,
            'description' => "Updated position: {$position->name}",
            'old_values' => $oldValues,
            'new_values' => $position->toArray(),
        ]);

        return redirect()->route('admin.positions.show', $position)
            ->with('success', 'Position updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Position $position)
    {
        if ($position->employees()->exists()) {
            return redirect()->route('admin.positions.index')
                ->with('error', 'Position cannot be deleted while it has assigned employees.');
        }

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'delete_position',
            'model' => 'Position',
            'model_id' => $position->id,
            'description' => "Deleted position: {$position->name}",
            'old_values' => $position->toArray(),
        ]);

        $position->delete();

        return redirect()->route('admin.positions.index')
            ->with('success', 'Position deleted successfully.');
    }

    private function recordImportError(array &$errors, int &$errorCount, int $rowNumber, string $message): void
    {
        $errorCount++;
        if (count($errors) < 20) {
            $errors[] = "Row {$rowNumber}: {$message}";
        }
    }
}
