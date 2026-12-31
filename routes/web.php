<?php

use App\Http\Controllers\ActivityCertificationController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ActivityTypeController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AgreementController;
use App\Http\Controllers\AgreementReportBuilderController;
use App\Http\Controllers\AgreementReportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CertificateLifecycleController;
use App\Http\Controllers\CertificateProgressController;
use App\Http\Controllers\CertificationCandidateController;
use App\Http\Controllers\CertificationInstrumentController;
use App\Http\Controllers\ContactFamilyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LoggingFieldController;
use App\Http\Controllers\NightwatchDiagnosticsController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\RecentRecordController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\StateController;
use App\Http\Controllers\SubActivityController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('password-reset-enabled')->group(function () {
        Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
        Route::post('/forgot-password', [PasswordResetController::class, 'store'])->name('password.email');
        Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
        Route::post('/reset-password', [PasswordResetController::class, 'update'])->name('password.update');
    });
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/search', [SearchController::class, 'index'])->name('search');

    Route::get('/recent', [RecentRecordController::class, 'panel'])->name('recent.panel');
    Route::delete('/recent', [RecentRecordController::class, 'clear'])->name('recent.clear');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/session', [AuthController::class, 'session'])->name('session');

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
    Route::get('/profile/edit', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');

    Route::post('/agreements/{agreement}/duplicate', [AgreementController::class, 'duplicate'])->name('agreements.duplicate');
    Route::post('/agreements/{agreement}/reports', [AgreementReportController::class, 'store'])->name('agreements.reports.store');
    Route::get('/agreements/{agreement}/reports/{reportRequest}/download', [AgreementReportBuilderController::class, 'downloadExport'])->name('agreements.reports.download');
    Route::post('/agreements/{agreement}/reports/{reportRequest}/copy', [AgreementReportBuilderController::class, 'copyExport'])->name('agreements.reports.copy');
    Route::get('/agreements/{agreement}/report-builder', [AgreementReportBuilderController::class, 'index'])->name('agreements.report-builder.index');
    Route::post('/agreements/{agreement}/report-builder', [AgreementReportBuilderController::class, 'store'])->name('agreements.report-builder.store');
    Route::get('/agreements/{agreement}/report-builder/{report}', [AgreementReportBuilderController::class, 'edit'])->name('agreements.report-builder.edit');
    Route::patch('/agreements/{agreement}/report-builder/{report}', [AgreementReportBuilderController::class, 'update'])->name('agreements.report-builder.update');
    Route::post('/agreements/{agreement}/report-builder/{report}/preview', [AgreementReportBuilderController::class, 'preview'])->name('agreements.report-builder.preview');
    Route::post('/agreements/{agreement}/report-builder/{report}/warnings', [AgreementReportBuilderController::class, 'ignoreWarning'])->name('agreements.report-builder.warnings');
    Route::post('/agreements/{agreement}/report-builder/{report}/blocks', [AgreementReportBuilderController::class, 'addBlock'])->name('agreements.report-builder.blocks.store');
    Route::post('/agreements/{agreement}/report-builder/{report}/blocks/reorder', [AgreementReportBuilderController::class, 'reorderBlocks'])->name('agreements.report-builder.blocks.reorder');
    Route::post('/agreements/{agreement}/report-builder/{report}/blocks/{block:id}/duplicate', [AgreementReportBuilderController::class, 'duplicateBlock'])->name('agreements.report-builder.blocks.duplicate');
    Route::match(['get', 'post'], '/agreements/{agreement}/report-builder/{report}/blocks/{block:id}/editor', [AgreementReportBuilderController::class, 'editBlock'])->name('agreements.report-builder.blocks.edit');
    Route::put('/agreements/{agreement}/report-builder/{report}/blocks/{block:id}', [AgreementReportBuilderController::class, 'updateBlock'])->name('agreements.report-builder.blocks.update');
    Route::delete('/agreements/{agreement}/report-builder/{report}/blocks/{block:id}', [AgreementReportBuilderController::class, 'destroyBlock'])->name('agreements.report-builder.blocks.destroy');
    Route::post('/agreements/{agreement}/report-builder/{report}/duplicate', [AgreementReportBuilderController::class, 'duplicate'])->name('agreements.report-builder.duplicate');
    Route::delete('/agreements/{agreement}/report-builder/{report}', [AgreementReportBuilderController::class, 'destroy'])->name('agreements.report-builder.destroy');
    Route::post('/agreements/{agreement}/report-builder/{report}/export', [AgreementReportBuilderController::class, 'export'])->name('agreements.report-builder.export');
    Route::resource('agreements', AgreementController::class);

    Route::get('/agreements/{agreement}/attachments/{attachment}/download', [AgreementController::class, 'downloadAttachment'])
        ->scopeBindings()
        ->name('agreements.attachments.download');

    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::get('/activities/create', [ActivityController::class, 'create'])->name('activities.create');
    Route::post('/activities', [ActivityController::class, 'store'])->name('activities.store');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->name('activities.show');
    Route::get('/activities/{activity}/certification', [ActivityCertificationController::class, 'edit'])->name('activities.certification.edit');
    Route::put('/activities/{activity}/certification', [ActivityCertificationController::class, 'update'])->name('activities.certification.update');
    Route::get('/activities/{activity}/edit', [ActivityController::class, 'edit'])->name('activities.edit');
    Route::put('/activities/{activity}', [ActivityController::class, 'update'])->name('activities.update');
    Route::post('/activities/{activity}/duplicate', [ActivityController::class, 'duplicate'])->name('activities.duplicate');
    Route::get('/activities/{activity}/action-logs', [ActivityController::class, 'actionLogs'])->name('activities.action-logs');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->name('activities.destroy');

    Route::get('/activities/{activity}/logging-field-document/{context}/{fieldId}/{agreementId?}', [ActivityController::class, 'downloadLoggingFieldDocument'])
        ->name('activities.logging-field-document.download');

    Route::get('/activity-types/by-family', [ActivityTypeController::class, 'getByFamily'])->name('activity-types.by-family');

    Route::resource('organizations', OrganizationController::class);
    Route::resource('states', StateController::class);
    Route::resource('projects', ProjectController::class);
    Route::resource('programs', ProgramController::class);
    Route::resource('teams', TeamController::class);

    // admin protected in policy instead
    Route::resource('logging-fields', LoggingFieldController::class);
    Route::resource('contact-families', ContactFamilyController::class)->except(['show']);
    Route::get('/sub-activities/by-type', [SubActivityController::class, 'getByType'])->name('sub-activities.by-type');
    Route::resource('activity-types', ActivityTypeController::class)->except(['show']);
    Route::resource('sub-activities', SubActivityController::class)->except(['show']);
    // Old tool URLs from before the tools → instruments rename.
    Route::get('/certification-tools/{path?}', fn (?string $path = null) => redirect('/certification-instruments'.($path ? '/'.$path : '').(request()->getQueryString() ? '?'.request()->getQueryString() : ''), 301))->where('path', '.*');
    Route::resource('certification-instruments', CertificationInstrumentController::class)->except(['show']);
    Route::resource('certificates', CertificateController::class);
    Route::get('/certification-candidates/{certificationCandidate}/delete-impact', [CertificationCandidateController::class, 'deleteImpact'])->name('certification-candidates.delete-impact');
    Route::resource('certification-candidates', CertificationCandidateController::class)
        ->only(['index', 'show', 'edit', 'update', 'destroy'])
        ->parameters(['certification-candidates' => 'certificationCandidate']);
    Route::get('/certificate-enrollments/{certificateEnrollment}/history', [CertificateLifecycleController::class, 'editHistory'])->name('certificate-enrollments.history.edit');
    Route::put('/certificate-enrollments/{certificateEnrollment}/history', [CertificateLifecycleController::class, 'updateHistory'])->name('certificate-enrollments.history.update');
    Route::get('/certificate-enrollments/{certificateEnrollment}', [CertificateProgressController::class, 'show'])->name('certificate-enrollments.show');
    Route::put('/certificate-enrollments/{certificateEnrollment}/confirmations/{requirement}', [CertificateProgressController::class, 'attest'])->name('certificate-enrollments.attest');
    Route::post('/certificate-enrollments/{certificateEnrollment}/endorsement', [CertificateLifecycleController::class, 'endorse'])->name('certificate-enrollments.endorse');
    Route::delete('/certificate-enrollments/{certificateEnrollment}/endorsement', [CertificateLifecycleController::class, 'withdraw'])->name('certificate-enrollments.withdraw');
    Route::post('/certificate-enrollments/{certificateEnrollment}/awards', [CertificateLifecycleController::class, 'award'])->name('certificate-enrollments.award');
    Route::put('/certificate-enrollments/{certificateEnrollment}/supervising-coach', [CertificateLifecycleController::class, 'changeCoach'])->name('certificate-enrollments.coach');
    Route::scopeBindings()->group(function () {
        Route::get('/certificate-enrollments/{certificateEnrollment}/awards/{award}', [CertificateLifecycleController::class, 'show'])->name('certificate-enrollments.awards.show');
        Route::post('/certificate-enrollments/{certificateEnrollment}/awards/{award}/revocation', [CertificateLifecycleController::class, 'revoke'])->name('certificate-enrollments.revoke');
    });

    Route::get('/supervisees', [AdminUserController::class, 'supervisees'])->name('supervisees.index');
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [AdminUserController::class, 'create'])->name('users.create');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [AdminUserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');

        Route::get('/diagnostics/nightwatch', NightwatchDiagnosticsController::class)->name('diagnostics.nightwatch');
    });
});
