<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Models\EmploymentType;
use App\Models\EmployeeStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private const EMPLOYEE_EMAIL_DOMAIN = 'maptechisi.com';
    private const EMPLOYEE_CSV_HEADERS = [
        'employee_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'gender',
        'address',
        'department',
        'position',
        'joining_date',
        'employment_type',
        'employee_status',
        'employment_status',
        'biometric_id',
        'device_name',
        'monthly_salary',
        'is_active',
    ];
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $employees = Employee::with(['user', 'department', 'position', 'devices'])
            ->where('is_active', true)
            ->latest()
            ->paginate(10);
        $pendingDeviceUserCount = EmployeeDevice::whereNull('employee_id')->count();
        $inactiveEmployeeCount = Employee::withTrashed()
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhereNotNull('deleted_at');
            })
            ->count();
        $employeeCsvHeaders = self::EMPLOYEE_CSV_HEADERS;

        return view('admin.employees.index', compact(
            'employees',
            'pendingDeviceUserCount',
            'inactiveEmployeeCount',
            'employeeCsvHeaders'
        ));
    }

    public function inactive()
    {
        $employees = Employee::withTrashed()
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhereNotNull('deleted_at');
            })
            ->with(['department', 'position'])
            ->orderByDesc('updated_at')
            ->paginate(10);

        return view('admin.employees.inactive', compact('employees'));
    }

    public function deactivate(string $employeeId)
    {
        return $this->setEmployeeActiveStatus($employeeId, false);
    }

    public function activate(string $employeeId)
    {
        return $this->setEmployeeActiveStatus($employeeId, true);
    }

    public function exportCsv()
    {
        $employees = Employee::query()
            ->where('is_active', true)
            ->with(['department', 'position', 'employmentType', 'status', 'devices'])
            ->orderBy('employee_id')
            ->lazy(500);

        return response()->streamDownload(function () use ($employees) {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the employee CSV export stream.');
            }

            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, self::EMPLOYEE_CSV_HEADERS, ',', '"', '\\');

                foreach ($employees as $employee) {
                    $primaryDevice = $employee->devices->firstWhere('is_primary', true);

                    fputcsv($output, [
                        $employee->employee_id,
                        $employee->first_name,
                        $employee->last_name,
                        $employee->email,
                        $employee->phone,
                        $employee->date_of_birth?->toDateString(),
                        $employee->gender,
                        $employee->address,
                        $employee->department?->name,
                        $employee->position?->name,
                        $employee->joining_date?->toDateString(),
                        $employee->employmentType?->name,
                        $employee->status?->name,
                        $employee->employment_status,
                        $employee->biometric_id,
                        $primaryDevice?->device_name,
                        $employee->monthly_salary,
                        $employee->is_active ? '1' : '0',
                    ], ',', '"', '\\');
                }
            } finally {
                fclose($output);
            }
        }, 'employees-'.now()->format('Ymd-His').'.csv', [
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
        $rowsWithData = 0;
        $rowErrors = [];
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
            $unknownHeaders = array_values(array_diff($headers, self::EMPLOYEE_CSV_HEADERS));
            $missingHeaders = array_values(array_diff(self::EMPLOYEE_CSV_HEADERS, $headers));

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

            $employeeRole = Role::query()->where('name', 'Employee')->firstOrFail();
            $seenEmployeeIds = [];
            $rowNumber = 1;

            while (($columns = fgetcsv($input, 0, ',', '"', '\\')) !== false) {
                $rowNumber++;
                $columns = array_map(fn ($column) => trim((string) $column), $columns);
                if (count(array_filter($columns, fn ($column) => $column !== '')) === 0) {
                    continue;
                }

                $rowsWithData++;
                if (count($columns) > count($headers)) {
                    $extraColumns = array_slice($columns, count($headers));
                    if (array_filter($extraColumns, fn ($column) => $column !== '') !== []) {
                        $skipped++;
                        $this->recordEmployeeImportError(
                            $rowErrors,
                            $errorCount,
                            $rowNumber,
                            '',
                            'The row contains more values than the CSV header.'
                        );

                        continue;
                    }
                }

                $values = array_pad(array_slice($columns, 0, count($headers)), count($headers), '');
                $row = array_combine($headers, $values);
                $employeeId = $row['employee_id'] ?? '';
                $employeeIdKey = strtolower($employeeId);

                if ($employeeId !== '' && isset($seenEmployeeIds[$employeeIdKey])) {
                    $skipped++;
                    $this->recordEmployeeImportError(
                        $rowErrors,
                        $errorCount,
                        $rowNumber,
                        $employeeId,
                        'Duplicate employee ID in this file; row skipped.'
                    );

                    continue;
                }

                if ($employeeId !== '') {
                    $seenEmployeeIds[$employeeIdKey] = true;
                    if (Employee::withTrashed()
                        ->whereRaw('LOWER(employee_id) = ?', [$employeeIdKey])
                        ->exists()) {
                        $skipped++;
                        $this->recordEmployeeImportError(
                            $rowErrors,
                            $errorCount,
                            $rowNumber,
                            $employeeId,
                            'Employee ID already exists; row skipped.'
                        );

                        continue;
                    }
                }

                $departmentName = $row['department'] ?? '';
                $positionName = $row['position'] ?? '';
                $employmentTypeName = $row['employment_type'] ?? '';
                $employeeStatusName = $row['employee_status'] ?? '';
                $department = $this->findEmployeeCsvReference('departments', $departmentName);
                $position = $this->findEmployeeCsvReference('positions', $positionName);
                $employmentType = $this->findEmployeeCsvReference('employment_types', $employmentTypeName);
                $employeeStatus = $this->findEmployeeCsvReference('employee_statuses', $employeeStatusName);
                $referenceErrors = [];

                if ($departmentName !== '' && ! $department) {
                    $referenceErrors[] = "Department '{$departmentName}' was not found.";
                }
                if ($positionName !== '' && ! $position) {
                    $referenceErrors[] = "Position '{$positionName}' was not found.";
                }
                if ($position && ! $department) {
                    $referenceErrors[] = 'A department is required when a position is specified.';
                } elseif ($position && (int) $position->department_id !== (int) $department->id) {
                    $referenceErrors[] = "Position '{$positionName}' does not belong to department '{$departmentName}'.";
                }
                if ($employmentTypeName !== '' && ! $employmentType) {
                    $referenceErrors[] = "Employment type '{$employmentTypeName}' was not found.";
                }
                if ($employeeStatusName !== '' && ! $employeeStatus) {
                    $referenceErrors[] = "Employee status '{$employeeStatusName}' was not found.";
                }

                if ($referenceErrors !== []) {
                    $skipped++;
                    $this->recordEmployeeImportError(
                        $rowErrors,
                        $errorCount,
                        $rowNumber,
                        $employeeId,
                        implode(' ', $referenceErrors)
                    );

                    continue;
                }

                $employeeData = [
                    'employee_id' => $employeeId,
                    'first_name' => $row['first_name'] ?? '',
                    'last_name' => $row['last_name'] ?? '',
                    'email' => strtolower($row['email'] ?? ''),
                    'phone' => ($row['phone'] ?? '') !== '' ? $row['phone'] : null,
                    'date_of_birth' => ($row['date_of_birth'] ?? '') !== '' ? $row['date_of_birth'] : null,
                    'gender' => ($row['gender'] ?? '') !== '' ? $row['gender'] : null,
                    'address' => ($row['address'] ?? '') !== '' ? $row['address'] : null,
                    'department_id' => $department?->id,
                    'position_id' => $position?->id,
                    'joining_date' => $row['joining_date'] ?? '',
                    'employment_type_id' => $employmentType?->id,
                    'employee_status_id' => $employeeStatus?->id,
                    'employment_status' => ($row['employment_status'] ?? '') !== '' ? $row['employment_status'] : 'Active',
                    'biometric_id' => ($row['biometric_id'] ?? '') !== '' ? $row['biometric_id'] : null,
                    'device_name' => ($row['device_name'] ?? '') !== '' ? $row['device_name'] : null,
                    'monthly_salary' => ($row['monthly_salary'] ?? '') !== '' ? $row['monthly_salary'] : null,
                    'is_active' => ($row['is_active'] ?? '') !== '' ? $row['is_active'] : '1',
                ];

                $emailExists = $employeeData['email'] !== ''
                    && (
                        DB::table('employees')->whereRaw('LOWER(email) = ?', [$employeeData['email']])->exists()
                        || DB::table('users')->whereRaw('LOWER(email) = ?', [$employeeData['email']])->exists()
                    );

                if ($emailExists) {
                    $skipped++;
                    $this->recordEmployeeImportError(
                        $rowErrors,
                        $errorCount,
                        $rowNumber,
                        $employeeId,
                        'Email address is already in use; row skipped.'
                    );

                    continue;
                }

                $validator = Validator::make($employeeData, [
                    'employee_id' => ['required', 'string', 'max:255', Rule::unique('employees', 'employee_id')],
                    'first_name' => 'required|string|max:255',
                    'last_name' => 'required|string|max:255',
                    'email' => [
                        'required',
                        'email',
                        'max:255',
                        Rule::unique('employees', 'email'),
                        Rule::unique('users', 'email'),
                    ],
                    'phone' => 'nullable|string|max:50',
                    'date_of_birth' => 'nullable|date',
                    'gender' => 'nullable|in:Male,Female,Other',
                    'address' => 'nullable|string',
                    'department_id' => 'nullable|exists:departments,id',
                    'position_id' => [
                        'nullable',
                        Rule::exists('positions', 'id')->where(
                            fn ($query) => $query->where('department_id', $employeeData['department_id'])
                        ),
                    ],
                    'joining_date' => 'required|date',
                    'employment_type_id' => 'nullable|exists:employment_types,id',
                    'employee_status_id' => 'nullable|exists:employee_statuses,id',
                    'employment_status' => 'required|in:Active,Inactive,On Leave,Terminated',
                    'biometric_id' => [
                        'required',
                        'string',
                        'max:255',
                        Rule::unique('employees', 'biometric_id'),
                        Rule::unique('employee_devices', 'device_identifier'),
                    ],
                    'device_name' => 'nullable|string|max:255',
                    'monthly_salary' => 'nullable|numeric|min:0',
                    'is_active' => 'required|boolean',
                ]);

                if ($validator->fails()) {
                    $skipped++;
                    $this->recordEmployeeImportError(
                        $rowErrors,
                        $errorCount,
                        $rowNumber,
                        $employeeId,
                        implode(' ', $validator->errors()->all())
                    );

                    continue;
                }

                $data = $validator->validated();
                DB::transaction(function () use ($data, $employeeRole) {
                    $isActive = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
                    $user = User::create([
                        'name' => trim($data['first_name'].' '.$data['last_name']),
                        'email' => $data['email'],
                        'password' => 'password',
                        'must_change_password' => true,
                        'role_id' => $employeeRole->id,
                        'is_active' => $isActive,
                    ]);

                    $deviceName = $data['device_name'];
                    unset($data['device_name']);
                    $employee = Employee::create([
                        ...$data,
                        'user_id' => $user->id,
                        'is_active' => $isActive,
                    ]);

                    if ($employee->biometric_id) {
                        $employee->devices()->create([
                            'device_identifier' => $employee->biometric_id,
                            'device_name' => $deviceName,
                            'is_primary' => true,
                        ]);
                    }

                    ActivityLog::create([
                        'user_id' => Auth::id(),
                        'action' => 'create_employee',
                        'model' => 'Employee',
                        'model_id' => $employee->id,
                        'description' => "Imported employee and login account: {$employee->full_name}",
                        'new_values' => $employee->toArray(),
                    ]);

                    ActivityLog::create([
                        'user_id' => Auth::id(),
                        'action' => 'create_user',
                        'model' => 'User',
                        'model_id' => $user->id,
                        'description' => "Created employee login account: {$user->email}",
                        'new_values' => $user->toArray(),
                    ]);
                });

                $imported++;
            }
        } finally {
            fclose($input);
        }

        if ($rowsWithData === 0) {
            throw ValidationException::withMessages([
                'file' => 'The CSV contains no employee records.',
            ]);
        }

        return redirect()->route('admin.employees.index')->with('employee_import_result', [
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $rowErrors,
            'omitted_errors' => max(0, $errorCount - count($rowErrors)),
        ]);
    }

    private function findEmployeeCsvReference(string $table, string $name): ?object
    {
        if ($name === '') {
            return null;
        }

        return DB::table($table)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();
    }

    private function recordEmployeeImportError(
        array &$errors,
        int &$errorCount,
        int $rowNumber,
        string $employeeId,
        string $message
    ): void {
        $errorCount++;
        if ($errorCount > 100) {
            return;
        }

        $employeeReference = $employeeId !== '' ? " (Employee ID {$employeeId})" : '';
        $errors[] = "Row {$rowNumber}{$employeeReference}: {$message}";
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $departments = Department::orderBy('name')->get();
        $positions = Position::orderBy('name')->get();
        $types = EmploymentType::orderBy('name')->get();
        $statuses = EmployeeStatus::orderBy('name')->get();
        $pendingDeviceUsers = EmployeeDevice::query()
            ->whereNull('employee_id')
            ->with('biometricDevice')
            ->orderBy('device_user_name')
            ->orderBy('device_identifier')
            ->get();

        return view('admin.employees.create', compact('departments', 'positions', 'types', 'statuses', 'pendingDeviceUsers'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|string|max:255|unique:employees,employee_id',
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email_username' => [
                'required',
                'string',
                'max:240',
                function ($attribute, $value, $fail) {
                    if (! \is_string($value) || $value === '') {
                        return;
                    }

                    $email = strtolower($value).'@'.self::EMPLOYEE_EMAIL_DOMAIN;
                    if (\filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                        $fail("The {$attribute} must be a valid email username.");

                        return;
                    }

                    if (DB::table('employees')->whereRaw('LOWER(email) = ?', [$email])->exists()
                        || DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                        $fail('This email address is already in use.');
                    }
                },
            ],
            'phone' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|in:Male,Female,Other',
            'address' => 'nullable|string',
            'department_id' => 'nullable|exists:departments,id',
            'position_id' => [
                'nullable',
                Rule::exists('positions', 'id')->where(
                    fn ($query) => $query->where('department_id', $request->input('department_id'))
                ),
            ],
            'joining_date' => 'required|date',
            'employment_type_id' => 'nullable|exists:employment_types,id',
            'employee_status_id' => 'nullable|exists:employee_statuses,id',
            'device_identifier' => [
                'nullable',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($request) {
                    if (filled($value) && filled($request->input('pending_device_user_id'))) {
                        $fail("The {$attribute} field cannot be combined with an imported device user.");
                    }
                },
                Rule::unique('employees', 'biometric_id'),
                Rule::unique('employee_devices', 'device_identifier'),
            ],
            'pending_device_user_id' => [
                'nullable',
                'integer',
                Rule::exists('employee_devices', 'id')->whereNull('employee_id'),
                function ($attribute, $value, $fail) {
                    $deviceUser = EmployeeDevice::find($value);

                    if ($deviceUser && Employee::where('biometric_id', $deviceUser->device_identifier)->exists()) {
                        $fail("The selected {$attribute} is already assigned to another employee.");
                    }
                },
            ],
            'device_name' => 'nullable|string|max:255',
            'monthly_salary' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $email = strtolower($validated['email_username']).'@'.self::EMPLOYEE_EMAIL_DOMAIN;

        $employee = DB::transaction(function () use ($validated, $request, $email) {
            $isActive = $request->boolean('is_active');
            $user = User::create([
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => $email,
                'password' => 'password',
                'must_change_password' => true,
                'role_id' => Role::where('name', 'Employee')->firstOrFail()->id,
                'is_active' => $isActive,
            ]);

            $employee = Employee::create([
                'user_id' => $user->id,
                'employee_id' => $validated['employee_id'],
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'email' => $email,
                'phone' => $validated['phone'] ?? null,
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'address' => $validated['address'] ?? null,
                'department_id' => $validated['department_id'] ?? null,
                'position_id' => $validated['position_id'] ?? null,
                'joining_date' => $validated['joining_date'],
                'employment_type_id' => $validated['employment_type_id'] ?? null,
                'employee_status_id' => $validated['employee_status_id'] ?? null,
                'biometric_id' => $validated['device_identifier'] ?? null,
                'monthly_salary' => $validated['monthly_salary'] ?? null,
                'is_active' => $isActive,
            ]);

            if (! empty($validated['device_identifier'])) {
                $employee->devices()->create([
                    'device_identifier' => $validated['device_identifier'],
                    'device_name' => $validated['device_name'] ?? null,
                    'is_primary' => true,
                ]);
            }

            if (! empty($validated['pending_device_user_id'])) {
                $this->attachPendingDeviceUser(
                    EmployeeDevice::findOrFail($validated['pending_device_user_id']),
                    $employee
                );
            }

            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'create_employee',
                'model' => 'Employee',
                'model_id' => $employee->id,
                'description' => "Created employee and login account: {$employee->full_name}",
                'new_values' => $employee->toArray(),
            ]);

            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'create_user',
                'model' => 'User',
                'model_id' => $user->id,
                'description' => "Created employee login account: {$user->email}",
                'new_values' => $user->toArray(),
            ]);

            return $employee;
        });

        $message = 'Employee and login account created successfully.';
        if (! empty($validated['device_identifier']) || ! empty($validated['pending_device_user_id'])) {
            $message .= ' Biometric device ID linked.';
        }

        return redirect()->route('admin.employees.index')->with('success', $message);
    }

    /**
     * Display the specified resource.
     */
    public function show(Employee $employee)
    {
        $employee->load(['user', 'department', 'position', 'status', 'employmentType', 'devices']);

        return view('admin.employees.show', compact('employee'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Employee $employee)
    {
        $users = User::where('id', $employee->user_id)
            ->orWhereDoesntHave('employee')
            ->orderBy('name')
            ->get();
        $departments = Department::orderBy('name')->get();
        $positions = Position::orderBy('name')->get();
        $types = EmploymentType::orderBy('name')->get();
        $statuses = EmployeeStatus::orderBy('name')->get();
        $pendingDeviceUsers = EmployeeDevice::query()
            ->whereNull('employee_id')
            ->with('biometricDevice')
            ->orderBy('device_user_name')
            ->orderBy('device_identifier')
            ->get();

        return view('admin.employees.edit', compact('employee', 'users', 'departments', 'positions', 'types', 'statuses', 'pendingDeviceUsers'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Employee $employee)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id|unique:employees,user_id,' . $employee->id,
            'employee_id' => 'required|string|max:255|unique:employees,employee_id,' . $employee->id,
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:employees,email,' . $employee->id,
            'phone' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|in:Male,Female,Other',
            'address' => 'nullable|string',
            'department_id' => 'nullable|exists:departments,id',
            'position_id' => [
                'nullable',
                Rule::exists('positions', 'id')->where(
                    fn ($query) => $query->where('department_id', $request->input('department_id'))
                ),
            ],
            'joining_date' => 'required|date',
            'employment_type_id' => 'nullable|exists:employment_types,id',
            'employee_status_id' => 'nullable|exists:employee_statuses,id',
            'biometric_id' => 'nullable|string|max:255|unique:employees,biometric_id,' . $employee->id,
            'pending_device_user_id' => [
                'nullable',
                'integer',
                Rule::exists('employee_devices', 'id')->whereNull('employee_id'),
                function ($attribute, $value, $fail) use ($employee) {
                    $deviceUser = EmployeeDevice::find($value);

                    if ($deviceUser && Employee::where('biometric_id', $deviceUser->device_identifier)
                        ->where('id', '<>', $employee->id)
                        ->exists()) {
                        $fail("The selected {$attribute} is already assigned to another employee.");
                    }
                },
            ],
            'monthly_salary' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $oldValues = $employee->toArray();

        DB::transaction(function () use ($request, $validated, $employee, $oldValues) {
            $employee->update([
                'user_id' => $validated['user_id'],
                'employee_id' => $validated['employee_id'],
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'address' => $validated['address'] ?? null,
                'department_id' => $validated['department_id'] ?? null,
                'position_id' => $validated['position_id'] ?? null,
                'joining_date' => $validated['joining_date'],
                'employment_type_id' => $validated['employment_type_id'] ?? null,
                'employee_status_id' => $validated['employee_status_id'] ?? null,
                'biometric_id' => $validated['biometric_id'] ?? null,
                'monthly_salary' => $validated['monthly_salary'] ?? null,
                'is_active' => $request->boolean('is_active'),
            ]);
            $user = User::find($employee->user_id);
            if ($user?->hasRole('Employee')) {
                $user->update(['is_active' => $employee->is_active]);
            }

            if (! empty($validated['pending_device_user_id'])) {
                $this->attachPendingDeviceUser(
                    EmployeeDevice::findOrFail($validated['pending_device_user_id']),
                    $employee
                );
            }

            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'update_employee',
                'model' => 'Employee',
                'model_id' => $employee->id,
                'description' => "Updated employee: {$employee->full_name}",
                'old_values' => $oldValues,
                'new_values' => $employee->toArray(),
            ]);
        });

        return redirect()->route('admin.employees.show', $employee)->with('success', 'Employee updated successfully.');
    }

    /**
     * Deactivate the specified employee.
     */
    public function destroy(Employee $employee)
    {
        return $this->setEmployeeActiveStatus((string) $employee->getKey(), false);
    }

    private function setEmployeeActiveStatus(string $employeeId, bool $isActive)
    {
        $employee = DB::transaction(function () use ($employeeId, $isActive) {
            $employee = Employee::withTrashed()
                ->lockForUpdate()
                ->findOrFail($employeeId);
            $oldValues = $employee->toArray();

            if ($isActive && $employee->trashed()) {
                $employee->restore();
            }

            $employee->is_active = $isActive;
            $employee->save();

            $user = User::whereKey($employee->user_id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($user->hasRole('Employee')) {
                $user->is_active = $isActive;
                $user->save();
            }

            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => $isActive ? 'activate_employee' : 'deactivate_employee',
                'model' => 'Employee',
                'model_id' => $employee->id,
                'description' => ($isActive ? 'Reactivated' : 'Deactivated')." employee: {$employee->full_name}",
                'old_values' => $oldValues,
                'new_values' => $employee->toArray(),
            ]);

            return $employee;
        });

        $message = $isActive ? 'reactivated' : 'deactivated';

        return redirect()
            ->route('admin.employees.index')
            ->with('success', "{$employee->full_name} {$message} successfully.");
    }

    private function attachPendingDeviceUser(EmployeeDevice $deviceUser, Employee $employee): void
    {
        $deviceUser->employee()->associate($employee);
        $deviceUser->is_primary = ! $employee->devices()->where('is_primary', true)->exists();
        $deviceUser->save();

        if (empty($employee->biometric_id)) {
            $employee->biometric_id = $deviceUser->device_identifier;
            $employee->save();
        }

        \App\Models\BiometricLog::query()
            ->where('pin', $deviceUser->device_identifier)
            ->whereNull('employee_id')
            ->update(['employee_id' => $employee->id]);
    }
}
