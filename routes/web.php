<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\BiometricLogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\Admin\PositionController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SystemUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Device\IclockController;
use App\Http\Controllers\Device\ZktecoWebhookController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return auth()->user()->hasRole('HR Admin')
        ? redirect()->route('admin.attendance.hr-admin')
        : redirect()->route('admin.dashboard');
});

// Device compatibility endpoints (non-/api paths used by some ZKTeco firmware)
Route::prefix('iclock')->name('iclock.compat.')->group(function () {
    Route::get('/cdata', [IclockController::class, 'cdata'])->name('cdata');
    Route::post('/cdata', [IclockController::class, 'postCdata'])
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->name('cdata.post');
    Route::get('/getrequest', [IclockController::class, 'getRequest'])->name('getrequest');
    Route::post('/devicecmd', [IclockController::class, 'deviceCmd'])
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->name('devicecmd');
});

Route::post('/zkteco/webhook/{deviceToken}', [ZktecoWebhookController::class, 'store'])
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('zkteco.webhook.compat');

// Authentication Routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.post');
});

Route::get('/logout', fn () => redirect('/'))->name('logout.redirect');

Route::middleware(['auth', EnsureUserIsActive::class, EnsurePasswordChanged::class])->group(function () {
    Route::post('/logout', [LogoutController::class, 'logout'])->name('logout');
    Route::get('/change-password', [LoginController::class, 'showChangePasswordForm'])->name('change-password');
    Route::post('/change-password', [LoginController::class, 'changePassword'])->name('change-password.post');

    Route::middleware('role:Employee')->prefix('employee')->name('employee.')->group(function () {
        Route::get('/attendance', [\App\Http\Controllers\Employee\EmployeeAttendanceController::class, 'index'])->name('attendance.index');
        Route::post('/attendance/{attendance}/absence-reflections', [\App\Http\Controllers\Employee\EmployeeAttendanceController::class, 'submitAbsenceReflection'])
            ->name('attendance.absence-reflections.store');
    });
});

// Admin Routes - Protected by 'auth' middleware and role checks
Route::middleware(['auth', EnsureUserIsActive::class, EnsurePasswordChanged::class])->prefix('admin')->name('admin.')->group(function () {
    // Dashboard - accessible to all authenticated users
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // System user accounts are managed by Super Admin only.
    Route::middleware('role:Super Admin')->group(function () {
        Route::resource('system-users', SystemUserController::class);
        Route::post('system-users/{systemUser}/password', [SystemUserController::class, 'updatePassword'])
            ->name('system-users.password');
    });

    // People management - Super Admin and HR Admin only
    Route::middleware('role:Super Admin,HR Admin')->group(function () {
        Route::resource('holidays', HolidayController::class)->except(['show']);
        Route::get('departments/export', [DepartmentController::class, 'exportCsv'])->name('departments.export');
        Route::post('departments/import', [DepartmentController::class, 'importCsv'])->name('departments.import');
        Route::resource('departments', DepartmentController::class);
        Route::get('positions/export', [PositionController::class, 'exportCsv'])->name('positions.export');
        Route::post('positions/import', [PositionController::class, 'importCsv'])->name('positions.import');
        Route::resource('positions', PositionController::class);
        Route::get('employees/inactive', [EmployeeController::class, 'inactive'])->name('employees.inactive');
        Route::patch('employees/{employeeId}/deactivate', [EmployeeController::class, 'deactivate'])->name('employees.deactivate');
        Route::patch('employees/{employeeId}/activate', [EmployeeController::class, 'activate'])->name('employees.activate');
        Route::get('employees/deleted', fn () => redirect()->route('admin.employees.inactive'))
            ->name('employees.deleted');
        Route::post('employees/{employeeId}/restore', [EmployeeController::class, 'activate'])
            ->name('employees.restore');
        Route::get('employees/export', [EmployeeController::class, 'exportCsv'])->name('employees.export');
        Route::post('employees/import', [EmployeeController::class, 'importCsv'])->name('employees.import');
        Route::resource('employees', EmployeeController::class);

        Route::get('attendance/hr-admin', [AttendanceController::class, 'hrAdmin'])->name('attendance.hr-admin');
        Route::get('attendance/receipt', [AttendanceController::class, 'receipt'])->name('attendance.receipt');
        Route::post('attendance/{attendance}/fill-missing', [AttendanceController::class, 'fillMissingTime'])
            ->name('attendance.fill-missing');
    });

    // Quick attendance entry and changes are reserved for Super Admin.
    Route::middleware('role:Super Admin')->group(function () {
        Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::post('attendance', [AttendanceController::class, 'store'])->name('attendance.store');
        Route::get('attendance/{attendance}/edit', [AttendanceController::class, 'edit'])->name('attendance.edit');
        Route::put('attendance/{attendance}', [AttendanceController::class, 'update'])->name('attendance.update');
        Route::delete('attendance/{attendance}', [AttendanceController::class, 'destroy'])->name('attendance.destroy');
        Route::post('attendance/status', [AttendanceController::class, 'updateStatus'])->name('attendance.status');
        Route::post('attendance/{attendance}/overtime-review', [AttendanceController::class, 'reviewOvertime'])->name('attendance.overtime-review');
        Route::get('attendance/correction-requests', [AttendanceController::class, 'correctionRequests'])->name('attendance.correction-requests.index');
        Route::post('attendance/correction-requests/{correctionRequest}/review', [AttendanceController::class, 'reviewCorrectionRequest'])->name('attendance.correction-requests.review');
        Route::post('attendance/absence-reflections/{reflectionRequest}/admin-review', [AttendanceController::class, 'reviewAbsenceReflectionByAdmin'])
            ->name('attendance.absence-reflections.admin-review');
        Route::get('biometric-logs/import', [AttendanceController::class, 'importForm'])->name('attendance.import');
        Route::post('biometric-logs/import', [AttendanceController::class, 'importDat'])->name('attendance.import.store');
    });

    // Biometric logs and historical log fetching are available to Super Admin and HR Admin.
    Route::middleware('role:Super Admin,HR Admin')->group(function () {
        Route::get('biometric-logs', [BiometricLogController::class, 'index'])->name('biometric-logs.index');
        Route::post('biometric-logs/replay', [BiometricLogController::class, 'replay'])->name('biometric-logs.replay');
    });

    Route::middleware('role:HR Admin')->group(function () {
        Route::post('attendance/{attendance}/correction-requests', [AttendanceController::class, 'submitCorrectionRequest'])
            ->name('attendance.correction-requests.store');
        Route::post('attendance/{attendance}/overtime-hr-review', [AttendanceController::class, 'reviewOvertimeByHr'])
            ->name('attendance.overtime-hr-review');
        Route::post('attendance/absence-reflections/{reflectionRequest}/hr-review', [AttendanceController::class, 'reviewAbsenceReflectionByHr'])
            ->name('attendance.absence-reflections.hr-review');
    });

    Route::middleware('role:Super Admin,HR Admin')->group(function () {
        Route::get('attendance/absence-reflections', [AttendanceController::class, 'absenceReflectionRequests'])
            ->name('attendance.absence-reflections.index');
    });

    // Personnel management
    Route::middleware('role:Super Admin,HR Admin')->group(function () {
        Route::resource('employment-types', \App\Http\Controllers\Admin\EmploymentTypeController::class);
        Route::resource('employee-statuses', \App\Http\Controllers\Admin\EmployeeStatusController::class);
        Route::resource('employee-devices', \App\Http\Controllers\Admin\EmployeeDeviceController::class);
    });

    // Biometric Devices
    Route::middleware('role:Super Admin')->group(function () {
        Route::resource('biometric-devices', \App\Http\Controllers\Admin\BiometricDeviceController::class);
        Route::post('biometric-devices/{biometricDevice}/test-connection', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'testConnection'])->name('biometric-devices.test-connection');
        Route::post('biometric-devices/{biometricDevice}/sync', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'syncAttendance'])->name('biometric-devices.sync');
        Route::post('biometric-devices/{biometricDevice}/replay', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'replayAttendance'])->name('biometric-devices.replay');
        Route::post('biometric-devices/{biometricDevice}/request-users', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'requestUsers'])->name('biometric-devices.request-users');
        Route::post('biometric-devices/{biometricDevice}/enable-push', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'enablePush'])->name('biometric-devices.enable-push');
        Route::get('biometric-devices/{biometricDevice}/webhook-url', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'getWebhookUrl'])->name('biometric-devices.webhook-url');
        Route::get('biometric-devices/{biometricDevice}/recent-attendance', [\App\Http\Controllers\Admin\BiometricDeviceController::class, 'recentAttendance'])->name('biometric-devices.recent-attendance');
    });

    // Roles Management - Super Admin only
    Route::middleware('role:Super Admin')->group(function () {
        Route::resource('roles', RoleController::class);
    });

    // Activity logs, system settings, and company profile are Super Admin only.
    Route::middleware('role:Super Admin')->group(function () {
        Route::resource('activity-logs', ActivityLogController::class, [
            'only' => ['index', 'show'],
        ]);
        // System settings and company profile
        Route::get('company/profile', [\App\Http\Controllers\Admin\CompanyProfileController::class, 'edit'])->name('company.edit');
        Route::post('company/profile', [\App\Http\Controllers\Admin\CompanyProfileController::class, 'update'])->name('company.update');
        Route::resource('settings', \App\Http\Controllers\Admin\SystemSettingsController::class)->only(['index', 'edit', 'update']);
    });
});
