<?php

use App\Http\Controllers\Api\AcademicTermController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\CardController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\MyController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\TemplateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/
Route::get('health', function () {
    return response()->json(['status' => 'ok']);
});

/*
|--------------------------------------------------------------------------
| Protected Device Routes (Requires X-Device-Token Header)
|--------------------------------------------------------------------------
*/

// Setup & Owner Info
Route::prefix('setup')->group(function () {
    Route::get('status', [SetupController::class, 'status']);
    Route::post('/', [SetupController::class, 'setup']);
});
Route::get('me', [SetupController::class, 'me']);
Route::patch('me', [SetupController::class, 'updateMe']);

// Academic Terms
Route::get('terms', [AcademicTermController::class, 'index']);
Route::post('terms', [AcademicTermController::class, 'store']);
Route::get('terms/{id}', [AcademicTermController::class, 'show']);
Route::patch('terms/{id}', [AcademicTermController::class, 'update']);
Route::post('terms/{id}/make-current', [AcademicTermController::class, 'makeCurrent']);

// Excel Templates
Route::get('imports/templates/{type}', [TemplateController::class, 'download']);

// Schedule Rules
Route::get('schedule', [ScheduleController::class, 'index']);
Route::post('schedule', [ScheduleController::class, 'store']);
Route::post('schedule/import', [ScheduleController::class, 'import']);
Route::get('schedule/{id}', [ScheduleController::class, 'show']);
Route::patch('schedule/{id}', [ScheduleController::class, 'update']);
Route::delete('schedule/{id}', [ScheduleController::class, 'destroy']);

// Weekly / Daily Schedule & Holidays
Route::get('today', [MyController::class, 'today']);
Route::get('week', [MyController::class, 'week']);
Route::get('holidays', [HolidayController::class, 'index']);
Route::post('holidays', [HolidayController::class, 'store']);
Route::delete('holidays/{id}', [HolidayController::class, 'destroy']);

// Attendance & Sessions Core
Route::get('sessions', [SessionController::class, 'index']);
Route::get('sessions/{id}', [SessionController::class, 'show']);
Route::post('sessions/{id}/open', [SessionController::class, 'open']);
Route::post('sessions/{id}/scan', [SessionController::class, 'scan']);
Route::post('sessions/{id}/close', [SessionController::class, 'close']);
Route::get('sessions/{id}/recent-scans', [SessionController::class, 'recentScans']);
Route::get('sessions/{id}/records', [SessionController::class, 'records']);
Route::patch('records/{id}', [SessionController::class, 'updateRecord']);
Route::get('sessions/{id}/export', [SessionController::class, 'export']);
Route::post('sessions/{id}/cancel', [ScheduleController::class, 'cancelSession']);

// Departments (Specializations)
Route::get('departments', [DepartmentController::class, 'index']);
Route::patch('departments/{id}', [DepartmentController::class, 'update']);
Route::delete('departments/{id}', [DepartmentController::class, 'destroy']);

// Courses & Offering Enrollments
Route::get('courses', [CourseController::class, 'index']);
Route::get('courses/{offering}/students', [CourseController::class, 'students']);
Route::post('courses/{offering}/students', [CourseController::class, 'enrollStudent']);
Route::post('courses/{offering}/students/import', [CourseController::class, 'importStudents']);
Route::patch('enrollments/{id}', [EnrollmentController::class, 'update']);

// Reports
Route::get('courses/{offering}/report', [ReportController::class, 'courseReport']);
Route::get('courses/{offering}/report/export', [ReportController::class, 'exportCourseReport']);
Route::get('audit-logs', [ReportController::class, 'auditLogs']);

// Students Management
Route::get('students', [StudentController::class, 'index']);
Route::post('students', [StudentController::class, 'store']);
Route::post('students/import', [StudentController::class, 'import']);
Route::get('students/{id}', [StudentController::class, 'show']);
Route::get('students/{id}/photo', [StudentController::class, 'photo']);
Route::patch('students/{id}', [StudentController::class, 'update']);
Route::delete('students/{id}', [StudentController::class, 'destroy']);

// Cards & QR
Route::get('students/{id}/card', [CardController::class, 'show']);
Route::get('students/{id}/qr.svg', [CardController::class, 'qrSvg']);
Route::get('cards/print-batch', [CardController::class, 'printBatch']);

// Backup & Restore
Route::get('backup/export', [BackupController::class, 'export']);
Route::post('backup/import', [BackupController::class, 'import']);
