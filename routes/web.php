<?php

use App\Http\Controllers\Admin\ActivityLogController as AdminActivityLogController;
use App\Http\Controllers\Admin\ApprovalController as AdminApprovalController;
use App\Http\Controllers\Admin\BackupController as AdminBackupController;
use App\Http\Controllers\Admin\BookController as AdminBookController;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Admin\TagController as AdminTagController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\CaptchaController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Member\LoanController as MemberLoanController;
use App\Http\Controllers\Member\VerificationController as MemberVerificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileTwoFactorController;
use App\Http\Controllers\Staff\LoanController as StaffLoanController;
use App\Http\Controllers\Staff\MemberVerificationController as StaffMemberVerificationController;
use App\Http\Controllers\Staff\PasswordRecoveryController as StaffPasswordRecoveryController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('catalog.index');
})->name('home');

// Katalog Publik (dapat diakses oleh Guest maupun Pengguna Terautentikasi)
Route::middleware('throttle:120,1')->group(function () {
    Route::get('catalog', [CatalogController::class, 'index'])->name('catalog.index');
    Route::get('catalog/{book}', [CatalogController::class, 'show'])->name('catalog.show');
});

Route::middleware('guest')->group(function () {
    Route::get('captcha/{context}', [CaptchaController::class, 'image'])
        ->whereIn('context', ['login', 'register', 'forgot-password'])
        ->middleware('throttle:30,1')
        ->name('captcha.image');

    Route::get('register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('register', [RegisteredUserController::class, 'store'])->middleware('throttle:5,15,register');

    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:30,1');

    Route::get('two-factor-challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('two-factor-challenge/webauthn/options', [TwoFactorChallengeController::class, 'webauthnOptions'])
        ->middleware('throttle:20,1')
        ->block(5, 5)
        ->name('two-factor.webauthn.options');
    Route::post('two-factor-challenge/webauthn/verify', [TwoFactorChallengeController::class, 'verifyWebAuthn'])
        ->middleware('throttle:20,1')
        ->block(5, 5)
        ->name('two-factor.webauthn.verify');
    Route::post('two-factor-challenge/recovery', [TwoFactorChallengeController::class, 'verifyRecoveryCode'])
        ->middleware('throttle:10,1')
        ->block(5, 5)
        ->name('two-factor.recovery');
    Route::post('two-factor-challenge/cancel', [TwoFactorChallengeController::class, 'cancel'])
        ->middleware('throttle:20,1')
        ->block(5, 5)
        ->name('two-factor.cancel');

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.store');

    Route::get('invitation/{token}', [InvitationController::class, 'show'])
        ->middleware('throttle:20,1,invitation-view')
        ->name('invitation.show');
    Route::post('invitation/{token}', [InvitationController::class, 'accept'])
        ->middleware('throttle:10,5,invitation-accept')
        ->name('invitation.accept');

    Route::get('account-recovery/{token}', [PasswordRecoveryController::class, 'show'])
        ->middleware('throttle:20,1,recovery-view')
        ->name('account.recovery.show');
    Route::post('account-recovery/{token}', [PasswordRecoveryController::class, 'store'])
        ->middleware('throttle:10,5,recovery-redeem')
        ->name('account.recovery.store');
});

Route::middleware(['auth', 'active', 'two_factor.enrolled'])->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.confirm.store');

    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('profile', [ProfileController::class, 'update'])->middleware('throttle:10,1')->name('profile.update');

    Route::prefix('profile/two-factor')
        ->name('profile.two-factor.')
        ->group(function () {
            Route::post('webauthn/options', [ProfileTwoFactorController::class, 'registrationOptions'])
                ->middleware('throttle:20,1')
                ->name('webauthn.options');
            Route::post('webauthn', [ProfileTwoFactorController::class, 'storeCredential'])
                ->middleware('throttle:10,1')
                ->name('webauthn.store');
            Route::delete('webauthn/{credential}', [ProfileTwoFactorController::class, 'destroyCredential'])
                ->middleware('throttle:10,1')
                ->name('webauthn.destroy');
            Route::post('recovery-codes', [ProfileTwoFactorController::class, 'regenerateRecoveryCodes'])
                ->middleware('throttle:10,1')
                ->name('recovery-codes.regenerate');
        });

    // Verifikasi KTM khusus Anggota belum terverifikasi
    Route::middleware('role:anggota')
        ->prefix('member-verification')
        ->name('member.verification.')
        ->group(function () {
            Route::get('/', [MemberVerificationController::class, 'show'])->name('show');
            Route::post('ktm', [MemberVerificationController::class, 'upload'])
                ->middleware('throttle:5,15,ktm-upload')
                ->name('upload');
        });

    // Route Peminjaman khusus Anggota terverifikasi
    Route::middleware(['role:anggota', 'member.verified'])
        ->prefix('my-loans')
        ->name('member.loans.')
        ->group(function () {
            Route::get('/', [MemberLoanController::class, 'index'])->name('index');
            Route::post('/', [MemberLoanController::class, 'store'])->middleware('throttle:20,1')->name('store');
            Route::get('{loan}', [MemberLoanController::class, 'show'])->name('show');
            Route::patch('{loan}/cancel', [MemberLoanController::class, 'cancel'])->middleware('throttle:20,1')->name('cancel');
            Route::patch('{loan}/request-return', [MemberLoanController::class, 'requestReturn'])->middleware('throttle:20,1')->name('request-return');
        });

    // Route Pembayaran Denda via Midtrans khusus Anggota terverifikasi
    Route::middleware(['role:anggota', 'member.verified'])
        ->post('fines/{fine}/pay', [PaymentController::class, 'payFine'])
        ->middleware('throttle:10,1')
        ->name('member.fines.pay');

    // Route Pelayanan Peminjaman & Verifikasi Anggota khusus Petugas (Segregation of Duties: Admin tidak memproses sirkulasi harian)
    Route::middleware('role:petugas')
        ->prefix('loans')
        ->name('staff.loans.')
        ->group(function () {
            Route::get('/', [StaffLoanController::class, 'index'])->name('index');
            Route::get('{loan}', [StaffLoanController::class, 'show'])->name('show');
            Route::patch('{loan}/approve', [StaffLoanController::class, 'approve'])
                ->middleware('throttle:30,1')
                ->name('approve');
            Route::patch('{loan}/reject', [StaffLoanController::class, 'reject'])
                ->middleware('throttle:30,1')
                ->name('reject');
            Route::patch('{loan}/return', [StaffLoanController::class, 'returnBook'])
                ->middleware('throttle:30,1')
                ->name('return');
        });

    Route::middleware('role:petugas')
        ->prefix('staff/member-verifications')
        ->name('staff.verifications.')
        ->group(function () {
            Route::get('/', [StaffMemberVerificationController::class, 'index'])->name('index');
            Route::get('{user}/ktm', [StaffMemberVerificationController::class, 'showKtm'])
                ->middleware('throttle:30,1')
                ->name('ktm');
            Route::patch('{user}/approve', [StaffMemberVerificationController::class, 'approve'])
                ->middleware('throttle:30,1')
                ->name('approve');
            Route::patch('{user}/reject', [StaffMemberVerificationController::class, 'reject'])
                ->middleware('throttle:30,1')
                ->name('reject');
        });

    Route::middleware('role:petugas')
        ->prefix('staff/password-recovery')
        ->name('staff.recovery.')
        ->group(function () {
            Route::get('/', [StaffPasswordRecoveryController::class, 'index'])->name('index');
            Route::post('{user}', [StaffPasswordRecoveryController::class, 'issue'])
                ->middleware('throttle:15,5,staff-recovery-issue')
                ->name('issue');
        });

    // Route Administrasi khusus Admin
    Route::middleware('role:admin')
        ->prefix('admin')
        ->name('admin.')
        ->group(function () {
            Route::get('categories', [AdminCategoryController::class, 'index'])->name('categories.index');
            Route::post('categories', [AdminCategoryController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('categories.store');
            Route::put('categories/{category}', [AdminCategoryController::class, 'update'])
                ->middleware('throttle:30,1')
                ->name('categories.update');
            Route::delete('categories/{category}', [AdminCategoryController::class, 'destroy'])
                ->middleware('throttle:30,1')
                ->name('categories.destroy');

            Route::get('tags', [AdminTagController::class, 'index'])->name('tags.index');
            Route::post('tags', [AdminTagController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('tags.store');
            Route::put('tags/{tag}', [AdminTagController::class, 'update'])
                ->middleware('throttle:30,1')
                ->name('tags.update');
            Route::delete('tags/{tag}', [AdminTagController::class, 'destroy'])
                ->middleware('throttle:30,1')
                ->name('tags.destroy');

            Route::get('books', [AdminBookController::class, 'index'])->name('books.index');
            Route::get('books/create', [AdminBookController::class, 'create'])->name('books.create');
            Route::post('books', [AdminBookController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('books.store');
            Route::get('books/{book}/edit', [AdminBookController::class, 'edit'])->name('books.edit');
            Route::put('books/{book}', [AdminBookController::class, 'update'])
                ->middleware('throttle:30,1')
                ->name('books.update');
            Route::delete('books/{book}', [AdminBookController::class, 'destroy'])
                ->middleware('throttle:30,1')
                ->name('books.destroy');

            Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
            Route::post('users', [AdminUserController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('users.store');
            Route::patch('users/{user}/toggle-status', [AdminUserController::class, 'toggleStatus'])
                ->middleware('throttle:30,1')
                ->name('users.toggle-status');
            Route::post('users/{user}/review', [AdminUserController::class, 'reviewAccess'])
                ->middleware('throttle:30,1')
                ->name('users.review');
            Route::delete('users/{user}/two-factor', [AdminUserController::class, 'resetTwoFactor'])
                ->middleware('throttle:10,1')
                ->name('users.reset-two-factor');
            Route::post('users/{user}/password-recovery', [AdminUserController::class, 'issuePasswordRecovery'])
                ->middleware('throttle:10,5,admin-recovery-issue')
                ->name('users.password-recovery');
            Route::post('users/{user}/invitation/regenerate', [AdminUserController::class, 'regenerateInvitation'])
                ->middleware('throttle:10,1,admin-invite-regen')
                ->name('users.invitation.regenerate');
            Route::delete('users/{user}/invitation', [AdminUserController::class, 'cancelInvitation'])
                ->middleware('throttle:10,1,admin-invite-cancel')
                ->name('users.invitation.cancel');

            Route::get('approvals', [AdminApprovalController::class, 'index'])->name('approvals.index');
            Route::patch('approvals/{approval}/approve', [AdminApprovalController::class, 'approve'])
                ->middleware('throttle:10,1,admin-approval-act')
                ->name('approvals.approve');
            Route::patch('approvals/{approval}/reject', [AdminApprovalController::class, 'reject'])
                ->middleware('throttle:10,1,admin-approval-act')
                ->name('approvals.reject');
            Route::delete('approvals/{approval}', [AdminApprovalController::class, 'cancel'])
                ->middleware('throttle:10,1,admin-approval-act')
                ->name('approvals.cancel');

            Route::get('reports', [AdminReportController::class, 'index'])->name('reports.index');
            Route::get('reports/export', [AdminReportController::class, 'exportCsv'])
                ->middleware('throttle:10,1')
                ->name('reports.export');

            Route::get('audit-logs', [AdminActivityLogController::class, 'index'])->name('audit-logs.index');

            Route::get('backups', [AdminBackupController::class, 'index'])->name('backups.index');
            Route::post('backups', [AdminBackupController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('backups.store');
            Route::post('backups/prune', [AdminBackupController::class, 'prune'])
                ->middleware('throttle:10,1')
                ->name('backups.prune');
            Route::put('backups/schedule', [AdminBackupController::class, 'updateSchedule'])
                ->middleware('throttle:10,1')
                ->name('backups.schedule.update');
            Route::delete('backups/schedule', [AdminBackupController::class, 'resetSchedule'])
                ->middleware('throttle:10,1')
                ->name('backups.schedule.reset');
            Route::post('backups/verify-upload', [AdminBackupController::class, 'verifyUpload'])
                ->middleware('throttle:10,1')
                ->name('backups.verify-upload');
            Route::post('backups/{filename}/verify', [AdminBackupController::class, 'verify'])
                ->where('filename', '[^/]+')
                ->middleware('throttle:10,1')
                ->name('backups.verify');
            Route::post('backups/{filename}/restore-test', [AdminBackupController::class, 'testRestore'])
                ->where('filename', '[^/]+')
                ->middleware('throttle:5,1')
                ->name('backups.restore-test');
            Route::get('backups/{filename}/checksum', [AdminBackupController::class, 'checksum'])
                ->where('filename', '[^/]+')
                ->middleware('throttle:20,1')
                ->name('backups.checksum');
            Route::get('backups/{filename}/download', [AdminBackupController::class, 'download'])
                ->where('filename', '[^/]+')
                ->middleware(['password.confirm', 'throttle:10,1'])
                ->name('backups.download');
            Route::delete('backups/{filename}', [AdminBackupController::class, 'destroy'])
                ->where('filename', '[^/]+')
                ->middleware('throttle:10,1')
                ->name('backups.destroy');
        });
});

// Midtrans Payment Webhook Notification
Route::post('midtrans/notification', [PaymentController::class, 'handleNotification'])
    ->middleware('throttle:60,1')
    ->name('midtrans.notification');
