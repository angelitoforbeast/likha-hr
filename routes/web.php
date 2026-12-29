<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\PayrollAdditionsController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollExcelCheckController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DayOffCalendarController;
use App\Http\Controllers\EmploymentStatusController;
use App\Http\Controllers\FeaturePermissionController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\AttendanceCalendarController;
use App\Http\Controllers\ManusEditLogController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AttendanceApprovalController;
use App\Http\Controllers\RateApprovalController;
use App\Http\Controllers\RequestPhotoController;
use App\Http\Controllers\MissingStatusController;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return redirect('/login');
});

Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Public /register was disabled to prevent bot account creation. All new users must be added
// by CEO/Admin via /users (User Management). The route name "register" is kept as an alias
// pointing to /login so Laravel's built-in redirects don't 404.
Route::get('/register', fn () => redirect()->route('login'))->name('register');

/*
|--------------------------------------------------------------------------
| Authenticated Routes
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {

    // Dashboard
    Route::middleware('feature:nav_dashboard')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    });

    // Import Attendance (Phase 1)
    Route::middleware('feature:nav_import')->group(function () {
        Route::get('/import', [ImportController::class, 'index'])->name('import.index');
        // Upload attlog.dat -> stage for preview -> commit or cancel.
        Route::post('/import/upload', [ImportController::class, 'upload'])->name('import.upload');
        Route::get('/import/preview', [ImportController::class, 'preview'])->name('import.preview');
        Route::post('/import/preview/commit', [ImportController::class, 'previewCommit'])->name('import.preview.commit');
        Route::post('/import/preview/cancel', [ImportController::class, 'previewCancel'])->name('import.preview.cancel');
        // Dry-run mapping check for user.dat — reads the file but writes nothing to the DB.
        Route::get('/import/check', [ImportController::class, 'checkForm'])->name('import.check.form');
        Route::post('/import/check', [ImportController::class, 'check'])->name('import.check');
        // Sync Users (user.dat only) — separate flow with its own preview.
        Route::get('/import/sync-users', [ImportController::class, 'syncUsersForm'])->name('import.sync-users.form');
        Route::post('/import/sync-users', [ImportController::class, 'syncUsersUpload'])->name('import.sync-users.upload');
        Route::get('/import/sync-users/preview', [ImportController::class, 'syncUsersPreview'])->name('import.sync-users.preview');
        Route::post('/import/sync-users/commit', [ImportController::class, 'syncUsersCommit'])->name('import.sync-users.commit');
        Route::post('/import/sync-users/cancel', [ImportController::class, 'syncUsersCancel'])->name('import.sync-users.cancel');
        Route::get('/import/{run}/status', [ImportController::class, 'status'])->name('import.status');
    });

    // Attendance Viewer (Phase 2 & 3)
    Route::middleware('feature:nav_attendance')->group(function () {
        Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::post('/attendance/compute', [AttendanceController::class, 'compute'])->name('attendance.compute');
        Route::get('/attendance/export-csv', [AttendanceController::class, 'exportCsv'])->name('attendance.export-csv');
        Route::get('/attendance/print', [AttendanceController::class, 'printView'])->name('attendance.print');
        Route::post('/attendance/override', [AttendanceController::class, 'override'])->name('attendance.override');
        Route::post('/attendance/create-day', [AttendanceController::class, 'createDay'])->name('attendance.create-day');
        Route::post('/attendance/force-compute', [AttendanceController::class, 'forceCompute'])->name('attendance.force-compute');
        Route::get('/attendance/count-overrides', [AttendanceController::class, 'countOverrides'])->name('attendance.count-overrides');
        Route::get('/attendance/cutoff-dates', [AttendanceController::class, 'cutoffDates'])->name('attendance.cutoff-dates');
        Route::get('/attendance/employees-in-range', [AttendanceController::class, 'employeesInRange'])->name('attendance.employees-in-range');
        Route::get('/attendance/punches', [AttendanceController::class, 'punches'])->name('attendance.punches');
    });

    // Payroll (Phase 4)
    // Specs 023 and 025: HR may create a run, check the Excel against it and add lines; none of these shows pay
    // to someone without nav_payroll. Everything else of a run needs nav_payroll itself.
    Route::get('/payroll', [PayrollController::class, 'index'])->name('payroll.index')
        ->middleware('feature:nav_payroll,payroll_create,payroll_excel_check,payroll_adjustments');
    Route::middleware('feature:nav_payroll,payroll_create')->group(function () {
        Route::get('/payroll/create', [PayrollController::class, 'create'])->name('payroll.create');
        Route::post('/payroll', [PayrollController::class, 'store'])->name('payroll.store');
    });
    Route::middleware('feature:nav_payroll,payroll_excel_check')->group(function () {
        Route::get('/payroll/{run}/check-excel', [PayrollExcelCheckController::class, 'form'])->name('payroll.check-excel');
        Route::post('/payroll/{run}/check-excel', [PayrollExcelCheckController::class, 'check'])->name('payroll.check-excel.run');
    });
    Route::middleware('feature:payroll_adjustments')->group(function () {
        Route::get('/payroll/{run}/additions', [PayrollAdditionsController::class, 'edit'])->name('payroll.additions');
        Route::post('/payroll/{run}/additions', [PayrollAdditionsController::class, 'save'])->name('payroll.additions.save');
    });
    Route::middleware('feature:nav_payroll')->group(function () {
        Route::get('/payroll/{run}', [PayrollController::class, 'show'])->name('payroll.show');
        Route::post('/payroll/{run}/finalize', [PayrollController::class, 'finalize'])->name('payroll.finalize');
        Route::post('/payroll/{run}/adjustment', [PayrollController::class, 'saveAdjustment'])->name('payroll.adjustment');
        Route::post('/payroll/{run}/recompute', [PayrollController::class, 'recompute'])->name('payroll.recompute');
        Route::get('/payroll/{run}/export-csv', [PayrollController::class, 'exportCsv'])->name('payroll.export-csv');
        Route::get('/payroll/{run}/export-pdf', [PayrollController::class, 'exportPdf'])->name('payroll.export-pdf');
        Route::get('/payroll/{run}/payslip/{item}', [PayrollController::class, 'payslip'])->name('payroll.payslip');
        Route::delete('/payroll/{run}', [PayrollController::class, 'destroy'])->name('payroll.destroy');
    });

    // Employees
    Route::middleware('feature:nav_employees')->group(function () {
        Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('/employees/{employee}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
        Route::put('/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::post('/employees/{employee}/assign-shift', [EmployeeController::class, 'assignShift'])->name('employees.assign-shift');
        Route::delete('/employees/{employee}/shift-assignment/{assignment}', [EmployeeController::class, 'deleteShiftAssignment'])->name('employees.delete-shift-assignment');
        Route::post('/employees/{employee}/add-rate', [EmployeeController::class, 'addRate'])->name('employees.add-rate');
        Route::delete('/employees/{employee}/rate/{rate}', [EmployeeController::class, 'deleteRate'])->name('employees.delete-rate');
        Route::post('/employees/{employee}/inline-update', [EmployeeController::class, 'inlineUpdate'])->name('employees.inline-update');
        Route::post('/employees/{employee}/add-status', [EmployeeController::class, 'addStatus'])->name('employees.add-status');
        Route::delete('/employees/{employee}/status/{status}', [EmployeeController::class, 'deleteStatus'])->name('employees.delete-status');
        Route::post('/employees/{employee}/add-benefit', [EmployeeController::class, 'addBenefit'])->name('employees.add-benefit');
        Route::delete('/employees/{employee}/benefit/{benefit}', [EmployeeController::class, 'deleteBenefit'])->name('employees.delete-benefit');
        Route::post('/employees/{employee}/add-rest-day', [EmployeeController::class, 'addRestDay'])->name('employees.add-rest-day');
        Route::delete('/employees/{employee}/rest-day/{restday}', [EmployeeController::class, 'deleteRestDay'])->name('employees.delete-rest-day');
        Route::post('/employees/{employee}/add-day-off', [EmployeeController::class, 'addDayOff'])->name('employees.add-day-off');
        Route::delete('/employees/{employee}/day-off/{dayoff}', [EmployeeController::class, 'deleteDayOff'])->name('employees.delete-day-off');
        Route::post('/employees/{employee}/add-cash-advance', [EmployeeController::class, 'addCashAdvance'])->name('employees.add-cash-advance');
        Route::delete('/employees/{employee}/cash-advance/{cashadvance}', [EmployeeController::class, 'deleteCashAdvance'])->name('employees.delete-cash-advance');
        Route::put('/employees/{employee}/status/{status}', [EmployeeController::class, 'updateStatus'])->name('employees.update-status');
        Route::put('/employees/{employee}/shift-assignment/{assignment}', [EmployeeController::class, 'updateShift'])->name('employees.update-shift');
        Route::put('/employees/{employee}/rate/{rate}', [EmployeeController::class, 'updateRate'])->name('employees.update-rate');
        Route::put('/employees/{employee}/benefit/{benefit}', [EmployeeController::class, 'updateBenefit'])->name('employees.update-benefit');
        Route::put('/employees/{employee}/rest-day/{restday}', [EmployeeController::class, 'updateRestDay'])->name('employees.update-rest-day');
        Route::put('/employees/{employee}/day-off/{dayoff}', [EmployeeController::class, 'updateDayOff'])->name('employees.update-day-off');
        Route::put('/employees/{employee}/cash-advance/{cashadvance}', [EmployeeController::class, 'updateCashAdvance'])->name('employees.update-cash-advance');
        Route::post('/employees/{employee}/add-active-status', [EmployeeController::class, 'addActiveStatus'])->name('employees.add-active-status');
        Route::put('/employees/{employee}/active-status/{activestatus}', [EmployeeController::class, 'updateActiveStatus'])->name('employees.update-active-status');
        Route::delete('/employees/{employee}/active-status/{activestatus}', [EmployeeController::class, 'deleteActiveStatus'])->name('employees.delete-active-status');

        // Active employees without an employment status (spec 022; what each user may fix is checked in the controller)
        Route::get('/employees/missing-status', [MissingStatusController::class, 'index'])->name('employees.missing-status');
        Route::post('/employees/missing-status/left', [MissingStatusController::class, 'setInactive'])->name('employees.missing-status.left');
        Route::post('/employees/{employee}/missing-status', [MissingStatusController::class, 'giveStatus'])->name('employees.missing-status.give');

        // Bulk Operations
        Route::post('/employees/bulk-action', [EmployeeController::class, 'bulkAction'])->name('employees.bulk-action');

        // SIL (Service Incentive Leave) management
        Route::post('/employees/{employee}/toggle-sil-eligibility', [EmployeeController::class, 'toggleSilEligibility'])->name('employees.toggle-sil-eligibility');
        Route::post('/employees/{employee}/set-sil-balance', [EmployeeController::class, 'setSilBalance'])->name('employees.set-sil-balance');
        Route::post('/employees/{employee}/add-sil', [EmployeeController::class, 'addSilApplication'])->name('employees.add-sil');
        Route::delete('/employees/{employee}/sil/{sil}', [EmployeeController::class, 'deleteSilApplication'])->name('employees.delete-sil');
    });

    // Shifts
    Route::middleware('feature:nav_shifts')->group(function () {
        Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('/shifts/create', [ShiftController::class, 'create'])->name('shifts.create');
        Route::post('/shifts', [ShiftController::class, 'store'])->name('shifts.store');
        Route::get('/shifts/{shift}/edit', [ShiftController::class, 'edit'])->name('shifts.edit');
        Route::put('/shifts/{shift}', [ShiftController::class, 'update'])->name('shifts.update');
        Route::delete('/shifts/{shift}', [ShiftController::class, 'destroy'])->name('shifts.destroy');
    });

    // Departments
    Route::middleware('feature:nav_departments')->group(function () {
        Route::get('/departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::get('/departments/create', [DepartmentController::class, 'create'])->name('departments.create');
        Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
        Route::get('/departments/{department}', [DepartmentController::class, 'show'])->name('departments.show');
        Route::get('/departments/{department}/edit', [DepartmentController::class, 'edit'])->name('departments.edit');
        Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->name('departments.destroy');
        Route::post('/departments/{department}/assign-shift', [DepartmentController::class, 'assignShift'])->name('departments.assign-shift');
        Route::delete('/departments/{department}/shift-assignment/{assignment}', [DepartmentController::class, 'deleteShiftAssignment'])->name('departments.delete-shift-assignment');
        Route::post('/departments/{department}/add-employee', [DepartmentController::class, 'addEmployee'])->name('departments.add-employee');
        Route::delete('/departments/{department}/remove-employee/{employee}', [DepartmentController::class, 'removeEmployee'])->name('departments.remove-employee');
    });

    // Edit Logs
    Route::middleware('feature:nav_edit_logs')->group(function () {
        Route::get("/manus-edit-logs", [ManusEditLogController::class, "index"])->name("manus-edit-logs.index");
    });

    // Attendance Calendar
    Route::middleware('feature:nav_attendance_calendar')->group(function () {
        Route::get("/attendance-calendar", [AttendanceCalendarController::class, "index"])->name("attendance-calendar.index");
        Route::post("/attendance-calendar/toggle-day-off", [AttendanceCalendarController::class, "toggleDayOff"])->name("attendance-calendar.toggle-day-off");
        Route::post("/attendance-calendar/assign-shift", [AttendanceCalendarController::class, "assignShiftForDate"])->name("attendance-calendar.assign-shift");
        Route::post("/attendance-calendar/compute", [AttendanceCalendarController::class, "computeRange"])->name("attendance-calendar.compute");
        Route::post("/attendance-calendar/override-time", [AttendanceCalendarController::class, "overrideTime"])->name("attendance-calendar.override-time");
        Route::post("/attendance-calendar/create-day", [AttendanceCalendarController::class, "createDay"])->name("attendance-calendar.create-day");
        Route::post("/attendance-calendar/fill-from-shift", [AttendanceCalendarController::class, "fillFromShift"])->name("attendance-calendar.fill-from-shift");
        Route::post("/attendance-calendar/bulk-action", [AttendanceCalendarController::class, "bulkAction"])->name("attendance-calendar.bulk-action");
        Route::post("/attendance-calendar/save-all", [AttendanceCalendarController::class, "saveAll"])->name("attendance-calendar.save-all");
        Route::post("/attendance-calendar/apply-sil", [AttendanceCalendarController::class, "applySil"])->name("attendance-calendar.apply-sil");
        Route::post("/attendance-calendar/remove-sil", [AttendanceCalendarController::class, "removeSil"])->name("attendance-calendar.remove-sil");
        Route::post("/attendance-calendar/adjust-sil-balance", [AttendanceCalendarController::class, "adjustSilBalance"])->name("attendance-calendar.adjust-sil-balance");
        Route::post("/attendance-calendar/toggle-sil-eligibility", [AttendanceCalendarController::class, "toggleSilEligibility"])->name("attendance-calendar.toggle-sil-eligibility");
        Route::post("/attendance-calendar/lock-date", [AttendanceCalendarController::class, "lockDate"])->name("attendance-calendar.lock-date");
        Route::post("/attendance-calendar/lock-range", [AttendanceCalendarController::class, "lockRange"])->name("attendance-calendar.lock-range");
        Route::post("/attendance-calendar/unlock-date", [AttendanceCalendarController::class, "unlockDate"])->name("attendance-calendar.unlock-date");
    });

    // Day Off Calendar
    Route::middleware('feature:nav_day_off_calendar')->group(function () {
        Route::get('/day-off-calendar', [DayOffCalendarController::class, 'index'])->name('dayoff.index');
        Route::post('/day-off-calendar/toggle', [DayOffCalendarController::class, 'toggle'])->name('dayoff.toggle');
        Route::get('/day-off-calendar/employee-month', [DayOffCalendarController::class, 'employeeMonth'])->name('dayoff.employee-month');
    });

    // Employment Statuses (Settings sub-item)
    Route::middleware('feature:nav_settings_employment_statuses')->group(function () {
        Route::get('/settings/employment-statuses', [EmploymentStatusController::class, 'index'])->name('employment-statuses.index');
        Route::post('/settings/employment-statuses', [EmploymentStatusController::class, 'store'])->name('employment-statuses.store');
        Route::put('/settings/employment-statuses/{employmentStatus}', [EmploymentStatusController::class, 'update'])->name('employment-statuses.update');
        Route::delete('/settings/employment-statuses/{employmentStatus}', [EmploymentStatusController::class, 'destroy'])->name('employment-statuses.destroy');
    });

    // Holiday Management (Settings sub-item)
    Route::middleware('feature:nav_settings_holidays')->group(function () {
        Route::get('/settings/holidays', [HolidayController::class, 'index'])->name('holidays.index');
        Route::post('/settings/holidays', [HolidayController::class, 'store'])->name('holidays.store');
        Route::put('/settings/holidays/{holiday}', [HolidayController::class, 'update'])->name('holidays.update');
        Route::delete('/settings/holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');
    });

    // Feature Permissions (Settings — hardcoded CEO only, no middleware override)
    Route::get('/settings/feature-permissions', [FeaturePermissionController::class, 'index'])->name('settings.feature-permissions');
    Route::post('/settings/feature-permissions', [FeaturePermissionController::class, 'update'])->name('settings.feature-permissions.update');

    // Audit Logs (CEO only — enforced inside the controller)
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');

    // Rate Approvals (spec 013; CEO only — enforced inside the controller on the role)
    Route::get('/approvals/rates', [RateApprovalController::class, 'index'])->name('approvals.rates');
    Route::post('/approvals/rates/{rate}/approve', [RateApprovalController::class, 'approve'])->whereNumber('rate')->name('approvals.rates.approve');
    Route::post('/approvals/rates/{rate}/reject', [RateApprovalController::class, 'reject'])->whereNumber('rate')->name('approvals.rates.reject');

    // Approvals (CEO only — enforced inside the controller on the role, not a feature permission)
    Route::get('/approvals', [AttendanceApprovalController::class, 'index'])->name('approvals.index');
    Route::post('/approvals/approve-several', [AttendanceApprovalController::class, 'approveSeveral'])->name('approvals.approve-several');
    Route::post('/approvals/reject-several', [AttendanceApprovalController::class, 'rejectSeveral'])->name('approvals.reject-several');
    Route::post('/approvals/shift-group/approve', [AttendanceApprovalController::class, 'approveShiftGroup'])->name('approvals.shift-group.approve');
    Route::post('/approvals/shift-group/reject', [AttendanceApprovalController::class, 'rejectShiftGroup'])->name('approvals.shift-group.reject');
    Route::post('/approvals/batch/{batch}/approve', [AttendanceApprovalController::class, 'approveBatch'])->whereUuid('batch')->name('approvals.batch.approve');
    Route::post('/approvals/batch/{batch}/reject', [AttendanceApprovalController::class, 'rejectBatch'])->whereUuid('batch')->name('approvals.batch.reject');
    Route::post('/approvals/{changeRequest}/approve', [AttendanceApprovalController::class, 'approve'])->whereNumber('changeRequest')->name('approvals.approve');
    Route::post('/approvals/{changeRequest}/reject', [AttendanceApprovalController::class, 'reject'])->whereNumber('changeRequest')->name('approvals.reject');

    // A pending attendance request, for the person who asked (checked inside the controller)
    Route::post('/attendance-requests/{changeRequest}/change', [AttendanceApprovalController::class, 'change'])->whereNumber('changeRequest')->name('attendance-requests.change');
    Route::post('/attendance-requests/{changeRequest}/photos', [RequestPhotoController::class, 'store'])->whereNumber('changeRequest')->name('attendance-requests.photos.store');
    // One photo of an overtime request (CEO, or a user of the Attendance Calendar; checked inside the controller)
    Route::get('/attendance-requests/{changeRequest}/photos/{photo}', [RequestPhotoController::class, 'show'])->whereNumber('changeRequest')->where('photo', '[A-Za-z0-9]{40}')->name('attendance-requests.photos.show');
    Route::post('/attendance-requests/{changeRequest}/withdraw', [AttendanceApprovalController::class, 'withdraw'])->whereNumber('changeRequest')->name('attendance-requests.withdraw');

    // User Management
    Route::middleware('feature:nav_users')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
