<?php

use App\Http\Controllers\AccountSwitchController;
use App\Http\Controllers\LeaveLetterController;
use App\Http\Controllers\LocalTransferContractController;
use App\Http\Controllers\SpecialPassLetterController;
use App\Http\Controllers\WorkerPhotoController;
use App\Livewire\Auth\Login;
use App\Livewire\Contractors\ChangeStatus as ContractorChangeStatus;
use App\Livewire\Contractors\Dashboard as ContractorDashboard;
use App\Livewire\Contractors\Index as ContractorIndex;
use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Contractors\Workers as ContractorWorkers;
use App\Livewire\Dashboard;
use App\Livewire\Home;
use App\Livewire\Labour\ChangeStatus as LabourChangeStatus;
use App\Livewire\Labour\Dashboard as LabourDashboard;
use App\Livewire\Labour\LeaveApplications as LabourLeave;
use App\Livewire\Labour\WorkerDetails as LabourWorkerDetails;
use App\Livewire\Labour\Workers as LabourWorkers;
use App\Livewire\LocalTransfers\Create as LocalTransferCreate;
use App\Livewire\LocalTransfers\Dashboard as LocalTransferDashboard;
use App\Livewire\LocalTransfers\Index as LocalTransferIndex;
use App\Livewire\LocalTransfers\Show as LocalTransferShow;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Profile;
use App\Livewire\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
});

Route::middleware('auth')->group(function () {
    // Staff land on Home; Management land on Dashboard (Home redirects them there).
    Route::get('/home', Home::class)->name('home');
    Route::get('/dashboard', Dashboard::class)->middleware('can:management')->name('dashboard');
    // Staff pages: Management can only view the Dashboard.
    Route::middleware('can:staff')->group(function () {
        Route::get('/contractors/dashboard', ContractorDashboard::class)->name('contractors.dashboard');
        Route::get('/contractors', ContractorIndex::class)->name('contractors.index');
        Route::get('/contractors/change-status', ContractorChangeStatus::class)->name('contractors.change-status');
        Route::get('/contractors/{contractor}/workers', ContractorWorkers::class)->name('contractors.workers');
        Route::get('/contractors/{contractor}/special-passes/create', SpecialPassCreate::class)->name('contractors.special-passes.create');
        Route::get('/special-pass-applications/{application}/warning-letter', [SpecialPassLetterController::class, 'warning'])->name('special-passes.warning-letter');
        Route::get('/labour/dashboard', LabourDashboard::class)->name('labour.dashboard');
        Route::get('/labour/workers', LabourWorkers::class)->name('labour.workers');
        Route::get('/labour/change-status', LabourChangeStatus::class)->name('labour.change-status');
        Route::get('/labour/leave', LabourLeave::class)->name('labour.leave');
        Route::get('/leave-applications/{leave}/letter', LeaveLetterController::class)->name('leave-applications.letter');
        Route::get('/local-transfers/dashboard', LocalTransferDashboard::class)->name('local-transfers.dashboard');
        Route::get('/local-transfers', LocalTransferIndex::class)->name('local-transfers.index');
        Route::get('/local-transfers/create', LocalTransferCreate::class)->name('local-transfers.create');
        Route::get('/local-transfers/{transfer}', LocalTransferShow::class)->name('local-transfers.show');
        Route::get('/local-transfers/{transfer}/contract', LocalTransferContractController::class)->name('local-transfers.contract');
    });

    // Staff, and Management view only (found through search): contractor and labour details. Registered after
    // the staff pages so /contractors/change-status isn't taken for a contractor. The view-only rule for
    // Management is enforced in App\Livewire\Hooks\EnforceViewOnly.
    Route::get('/contractors/{contractor}', ContractorShow::class)->name('contractors.show');
    Route::get('/labour/workers/{worker}', LabourWorkerDetails::class)->name('labour.workers.show');
    Route::get('/labour/workers/{worker}/photo', WorkerPhotoController::class)->name('labour.workers.photo');
    Route::get('/special-pass-applications/{application}/approval-letter', [SpecialPassLetterController::class, 'approval'])->name('special-passes.approval-letter');

    // Everyone: approvals (Management decide, staff follow their requests), alerts and messages.
    Route::get('/notifications', Notifications::class)->name('notifications');
    Route::get('/profile', Profile::class)->name('profile');
    Route::get('/settings', Settings::class)->name('settings');
    Route::post('/accounts/{user}/switch', AccountSwitchController::class)->name('accounts.switch');

    Route::post('/logout', function () {
        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');
});
