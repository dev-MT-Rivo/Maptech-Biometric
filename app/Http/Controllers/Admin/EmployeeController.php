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
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    private const EMPLOYEE_EMAIL_DOMAIN = 'maptechisi.com';

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $employees = Employee::with(['user', 'department', 'position', 'devices'])
            ->latest()
            ->paginate(10);
        $pendingDeviceUserCount = EmployeeDevice::whereNull('employee_id')->count();

        return view('admin.employees.index', compact('employees', 'pendingDeviceUserCount'));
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
            $user = User::create([
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => $email,
                'password' => 'password',
                'must_change_password' => true,
                'role_id' => Role::where('name', 'Employee')->firstOrFail()->id,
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
                'is_active' => $request->boolean('is_active'),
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
     * Remove the specified resource from storage.
     */
    public function destroy(Employee $employee)
    {
        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'delete_employee',
            'model' => 'Employee',
            'model_id' => $employee->id,
            'description' => "Deleted employee: {$employee->full_name}",
            'old_values' => $employee->toArray(),
        ]);

        $employee->delete();

        return redirect()->route('admin.employees.index')->with('success', 'Employee deleted successfully.');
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
