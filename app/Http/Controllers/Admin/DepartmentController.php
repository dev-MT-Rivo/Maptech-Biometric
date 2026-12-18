<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DepartmentController extends Controller
{
    private const CSV_HEADERS = ['name', 'code', 'description', 'is_active'];

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $departments = Department::latest()->paginate(10);
        $departmentCsvHeaders = self::CSV_HEADERS;

        return view('admin.departments.index', compact('departments', 'departmentCsvHeaders'));
    }

    public function exportCsv()
    {
        $departments = Department::query()->orderBy('name')->lazy(500);

        return response()->streamDownload(function () use ($departments) {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the department CSV export stream.');
            }

            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, self::CSV_HEADERS, ',', '"', '\\');

                foreach ($departments as $department) {
                    fputcsv($output, [
                        $department->name,
                        $department->code,
                        $department->description,
                        $department->is_active ? '1' : '0',
                    ], ',', '"', '\\');
                }
            } finally {
                fclose($output);
            }
        }, 'departments-'.now()->format('Ymd-His').'.csv', [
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
                $row['code'] = $row['code'] === '' ? null : $row['code'];
                $row['description'] = $row['description'] === '' ? null : $row['description'];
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
                    'name' => ['required', 'string', 'max:255', 'unique:departments,name'],
                    'code' => ['nullable', 'string', 'max:255', 'unique:departments,code'],
                    'description' => ['nullable', 'string'],
                ]);
                if ($validator->fails()) {
                    $skipped++;
                    $this->recordImportError($errors, $errorCount, $rowNumber, $validator->errors()->first());

                    continue;
                }

                $department = Department::create($row);
                ActivityLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'import_department',
                    'model' => 'Department',
                    'model_id' => $department->id,
                    'description' => "Imported department: {$department->name}",
                    'new_values' => $department->toArray(),
                ]);
                $imported++;
            }
        } finally {
            fclose($input);
        }

        return redirect()->route('admin.departments.index')->with('department_import_result', [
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
        return view('admin.departments.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:departments,name',
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $department = Department::create([
            'name' => $request->name,
            'description' => $request->description,
            'is_active' => $request->boolean('is_active'),
        ]);

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'create_department',
            'model' => 'Department',
            'model_id' => $department->id,
            'description' => "Created department: {$department->name}",
            'new_values' => $department->toArray(),
        ]);

        return redirect()->route('admin.departments.index')
            ->with('success', 'Department created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Department $department)
    {
        return view('admin.departments.show', compact('department'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Department $department)
    {
        return view('admin.departments.edit', compact('department'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Department $department)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:departments,name,'.$department->id,
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $oldValues = $department->toArray();
        $department->update([
            'name' => $request->name,
            'description' => $request->description,
            'is_active' => $request->boolean('is_active'),
        ]);

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'update_department',
            'model' => 'Department',
            'model_id' => $department->id,
            'description' => "Updated department: {$department->name}",
            'old_values' => $oldValues,
            'new_values' => $department->toArray(),
        ]);

        return redirect()->route('admin.departments.show', $department)
            ->with('success', 'Department updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Department $department)
    {
        if ($department->employees()->exists()) {
            return redirect()->route('admin.departments.index')
                ->with('error', 'Department cannot be deleted while it has assigned employees.');
        }

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'delete_department',
            'model' => 'Department',
            'model_id' => $department->id,
            'description' => "Deleted department: {$department->name}",
            'old_values' => $department->toArray(),
        ]);

        $department->delete();

        return redirect()->route('admin.departments.index')
            ->with('success', 'Department deleted successfully.');
    }

    private function recordImportError(array &$errors, int &$errorCount, int $rowNumber, string $message): void
    {
        $errorCount++;
        if (count($errors) < 20) {
            $errors[] = "Row {$rowNumber}: {$message}";
        }
    }
}
