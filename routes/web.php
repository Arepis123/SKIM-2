<?php

use App\Http\Controllers\AccountSwitchController;
use App\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\LeaveLetterController;
use App\Http\Controllers\LocalTransferContractController;
use App\Http\Controllers\LocalTransferLetterController;
use App\Http\Controllers\OutsourceRenewalContractController;
use App\Http\Controllers\PaymentAdvicePrintController;
use App\Http\Controllers\ReceiptPrintController;
use App\Http\Controllers\ReportPrintController;
use App\Http\Controllers\SpecialPassLetterController;
use App\Http\Controllers\VdrBatchLetterController;
use App\Http\Controllers\WorkerContractController;
use App\Http\Controllers\WorkerDocumentController;
use App\Http\Controllers\WorkerPhotoController;
use App\Livewire\ActivityLogs\Index as ActivityLogs;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Configuration\Index as Configuration;
use App\Livewire\Contractors\ChangeStatus as ContractorChangeStatus;
use App\Livewire\Contractors\Dashboard as ContractorDashboard;
use App\Livewire\Contractors\EditContractor as ContractorEdit;
use App\Livewire\Contractors\Index as ContractorIndex;
use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Contractors\Workers as ContractorWorkers;
use App\Livewire\Dashboard;
use App\Livewire\Finance\Dashboard as FinanceDashboard;
use App\Livewire\Finance\PaymentAdvices\Form as PaymentAdviceForm;
use App\Livewire\Finance\PaymentAdvices\Index as PaymentAdviceIndex;
use App\Livewire\Finance\PaymentAdvices\Show as PaymentAdviceShow;
use App\Livewire\Finance\Receipts\Form as ReceiptForm;
use App\Livewire\Finance\Receipts\Index as ReceiptIndex;
use App\Livewire\Finance\Receipts\Show as ReceiptShow;
use App\Livewire\G1g3\Index as G1g3Index;
use App\Livewire\GreenCards\Create as GreenCardCreate;
use App\Livewire\GreenCards\Index as GreenCardIndex;
use App\Livewire\GreenCards\Show as GreenCardShow;
use App\Livewire\Home;
use App\Livewire\Labour\ChangeStatus as LabourChangeStatus;
use App\Livewire\Labour\Dashboard as LabourDashboard;
use App\Livewire\Labour\EditWorker as LabourEditWorker;
use App\Livewire\Labour\LeaveApplicationForm as LabourLeaveForm;
use App\Livewire\Labour\LeaveApplications as LabourLeave;
use App\Livewire\Labour\OutsourceContracts as LabourContracts;
use App\Livewire\Labour\UploadWorkerDocuments as LabourUploadDocuments;
use App\Livewire\Labour\WorkerDetails as LabourWorkerDetails;
use App\Livewire\Labour\Workers as LabourWorkers;
use App\Livewire\LocalTransfers\Create as LocalTransferCreate;
use App\Livewire\LocalTransfers\Dashboard as LocalTransferDashboard;
use App\Livewire\LocalTransfers\Index as LocalTransferIndex;
use App\Livewire\LocalTransfers\Show as LocalTransferShow;
use App\Livewire\LocalTransfers\Workers as LocalTransferWorkers;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\OutsourceRenewals\Create as OutsourceRenewalCreate;
use App\Livewire\OutsourceRenewals\Index as OutsourceRenewalIndex;
use App\Livewire\OutsourceRenewals\RecordEpassResult as OutsourceRenewalEpassResult;
use App\Livewire\OutsourceRenewals\RecordFomema as OutsourceRenewalFomema;
use App\Livewire\OutsourceRenewals\Show as OutsourceRenewalShow;
use App\Livewire\OutsourceRenewals\Workers as OutsourceRenewalWorkers;
use App\Livewire\PaymentAdvices\Form as OperationPaymentAdviceForm;
use App\Livewire\PaymentAdvices\Index as OperationPaymentAdviceIndex;
use App\Livewire\PaymentRequests\Create as PaymentRequestCreate;
use App\Livewire\PaymentRequests\Index as PaymentRequestIndex;
use App\Livewire\PaymentRequests\Show as PaymentRequestShow;
use App\Livewire\Profile;
use App\Livewire\Renewals\Create as RenewalCreate;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Livewire\Renewals\Index as RenewalIndex;
use App\Livewire\Renewals\NotifyEmail as RenewalNotifyEmail;
use App\Livewire\Renewals\RecordJimResult as RenewalJimResult;
use App\Livewire\Renewals\Show as RenewalShow;
use App\Livewire\Renewals\Workers as RenewalWorkers;
use App\Livewire\Reports\Index as ReportIndex;
use App\Livewire\Settings;
use App\Livewire\Users\AccessOverview as UserAccessOverview;
use App\Livewire\Users\Form as UserForm;
use App\Livewire\Users\Index as UserIndex;
use App\Livewire\Vdr\Batches\Create as VdrBatchCreate;
use App\Livewire\Vdr\Batches\FullPage as VdrBatchFullPage;
use App\Livewire\Vdr\Batches\RecordStage as VdrBatchRecordStage;
use App\Livewire\Vdr\Batches\Show as VdrBatchShow;
use App\Livewire\Vdr\Batches\UploadWorkers as VdrBatchUploadWorkers;
use App\Livewire\Vdr\Batches\WorkerForm as VdrBatchWorkerForm;
use App\Livewire\Vdr\Batches\Workers as VdrBatchWorkers;
use App\Livewire\Vdr\Dashboard as VdrDashboard;
use App\Livewire\Vdr\Quotas\Form as VdrQuotaForm;
use App\Livewire\Vdr\Quotas\Index as VdrQuotaIndex;
use App\Livewire\Vdr\Workorders\Create as VdrWorkorderCreate;
use App\Livewire\Vdr\Workorders\Index as VdrWorkorderIndex;
use App\Livewire\Vdr\Workorders\Show as VdrWorkorderShow;
use App\Support\SignedInAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
    Route::get('/forgot-password', ForgotPassword::class)->name('password.request');
    // The link emailed by Super Admin > Users or Forgot password (SetPasswordLink): a new user's first password, or a new one.
    Route::get('/set-password/{token}', SetPassword::class)->name('password.set');
});

Route::middleware('auth')->group(function () {
    // Everyone has Home; Management with the sidebar land on the Dashboard (User::homeRoute).
    Route::get('/home', Home::class)->name('home');
    Route::get('/dashboard', Dashboard::class)->middleware('can:management')->name('dashboard');

    // Each module's pages need the module (Super Admin > Users), for Staff and Management alike.
    Route::middleware("can:module,'contractor'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'contractor'")->group(function () {
            Route::get('/contractors/{contractor}/edit', ContractorEdit::class)->name('contractors.edit');
            Route::get('/contractors/{contractor}/special-passes/create', SpecialPassCreate::class)->name('contractors.special-passes.create');
            Route::get('/contractors/{contractor}/special-passes/{application}/edit', SpecialPassCreate::class)->name('contractors.special-passes.edit');
        });

        Route::get('/contractors/dashboard', ContractorDashboard::class)->name('contractors.dashboard');
        Route::get('/contractors', ContractorIndex::class)->name('contractors.index');
        Route::get('/contractors/change-status', ContractorChangeStatus::class)->name('contractors.change-status');
        Route::get('/contractors/{contractor}/workers', ContractorWorkers::class)->name('contractors.workers');
        Route::get('/special-pass-applications/{application}/warning-letter', [SpecialPassLetterController::class, 'warning'])->name('special-passes.warning-letter');
    });

    Route::middleware("can:module,'labour'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'labour'")->group(function () {
            Route::get('/labour/workers/{worker}/edit', LabourEditWorker::class)->name('labour.workers.edit');
            Route::get('/labour/workers/{worker}/documents/upload', LabourUploadDocuments::class)->name('labour.workers.upload-documents');
            Route::get('/labour/leave/create', LabourLeaveForm::class)->name('labour.leave.create');
            Route::get('/labour/leave/{leave}/edit', LabourLeaveForm::class)->name('labour.leave.edit');
        });

        Route::get('/labour/dashboard', LabourDashboard::class)->name('labour.dashboard');
        Route::get('/labour/workers', LabourWorkers::class)->name('labour.workers');
        Route::get('/labour/outsource-contracts', LabourContracts::class)->name('labour.contracts');
        Route::get('/labour/outsource-contracts/{contract}/print', WorkerContractController::class)->name('labour.contracts.print');
        Route::get('/labour/change-status', LabourChangeStatus::class)->name('labour.change-status');
        Route::get('/labour/leave', LabourLeave::class)->name('labour.leave');
        Route::get('/leave-applications/{leave}/letter', LeaveLetterController::class)->name('leave-applications.letter');
    });

    Route::middleware("can:module,'local-transfer'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'local-transfer'")->group(function () {
            Route::get('/local-transfers/create', LocalTransferCreate::class)->name('local-transfers.create');
            Route::get('/local-transfers/{transfer}/edit', LocalTransferCreate::class)->name('local-transfers.edit');
        });

        Route::get('/local-transfers/dashboard', LocalTransferDashboard::class)->name('local-transfers.dashboard');
        Route::get('/local-transfers', LocalTransferIndex::class)->name('local-transfers.index');
        Route::get('/local-transfers/{transfer}', LocalTransferShow::class)->name('local-transfers.show');
        Route::get('/local-transfers/{transfer}/workers', LocalTransferWorkers::class)->name('local-transfers.workers');
        Route::get('/local-transfers/{transfer}/contract', LocalTransferContractController::class)->name('local-transfers.contract');
        Route::get('/local-transfers/{transfer}/letters/{letter}', LocalTransferLetterController::class)->name('local-transfers.letter');
    });

    Route::middleware("can:module,'vdr'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'vdr'")->group(function () {
            Route::get('/vdr/quotas/create', VdrQuotaForm::class)->name('vdr.quotas.create');
            Route::get('/vdr/quotas/{quota}/edit', VdrQuotaForm::class)->name('vdr.quotas.edit');
            Route::get('/vdr/workorders/create', VdrWorkorderCreate::class)->name('vdr.workorders.create');
            Route::get('/vdr/workorders/{workorder}/batches/create', VdrBatchCreate::class)->name('vdr.batches.create');
            Route::get('/vdr/batches/{batch}/add-worker', VdrBatchWorkerForm::class)->name('vdr.batches.add-worker');
            Route::get('/vdr/batches/{batch}/workers/{worker}/edit', VdrBatchWorkerForm::class)->name('vdr.batches.edit-worker');
            Route::get('/vdr/batches/{batch}/upload-workers', VdrBatchUploadWorkers::class)->name('vdr.batches.upload-workers');
            Route::get('/vdr/batches/{batch}/record/{stage}', VdrBatchRecordStage::class)->name('vdr.batches.record');
            Route::get('/vdr/payment-advices/create', OperationPaymentAdviceForm::class)->defaults('module', 'vdr')->name('vdr.advices.create');
            Route::get('/vdr/payment-advices/{advice}/edit', OperationPaymentAdviceForm::class)->defaults('module', 'vdr')->name('vdr.advices.edit');
            Route::get('/vdr/payment-requests/create', PaymentRequestCreate::class)->defaults('module', 'vdr')->name('vdr.payment-requests.create');
        });

        Route::get('/vdr/dashboard', VdrDashboard::class)->name('vdr.dashboard');
        Route::get('/vdr/quotas', VdrQuotaIndex::class)->name('vdr.quotas.index');
        Route::get('/vdr/payment-advices', OperationPaymentAdviceIndex::class)->defaults('module', 'vdr')->name('vdr.advices.index');
        Route::get('/vdr/payment-requests', PaymentRequestIndex::class)->defaults('module', 'vdr')->name('vdr.payment-requests.index');
        Route::get('/vdr/payment-requests/{paymentRequest}', PaymentRequestShow::class)->defaults('module', 'vdr')->name('vdr.payment-requests.show');
        Route::get('/vdr/workorders', VdrWorkorderIndex::class)->name('vdr.workorders.index');
        Route::get('/vdr/workorders/{workorder}', VdrWorkorderShow::class)->name('vdr.workorders.show');
        Route::get('/vdr/batches/{batch}', VdrBatchShow::class)->name('vdr.batches.show');
        Route::get('/vdr/batches/{batch}/full-page', VdrBatchFullPage::class)->name('vdr.batches.full-page');
        Route::get('/vdr/batches/{batch}/workers', VdrBatchWorkers::class)->name('vdr.batches.workers');
        Route::get('/vdr/batches/{batch}/letters/lampiran-a.csv', [VdrBatchLetterController::class, 'lampiranAExcel'])->name('vdr.batches.lampiran-a-excel');
        Route::get('/vdr/batches/{batch}/letters/{letter}', [VdrBatchLetterController::class, 'show'])->name('vdr.batches.letter');
    });

    // Not built yet: the "page not found" screen
    Route::get('/g1g3', G1g3Index::class)->middleware("can:module,'g1g3'")->name('g1g3.index');

    Route::middleware("can:module,'renewal'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'renewal'")->group(function () {
            Route::get('/renewals/create', RenewalCreate::class)->name('renewals.create');
            Route::get('/renewals/payment-advices/create', OperationPaymentAdviceForm::class)->defaults('module', 'renewal')->name('renewals.advices.create');
            Route::get('/renewals/payment-advices/{advice}/edit', OperationPaymentAdviceForm::class)->defaults('module', 'renewal')->name('renewals.advices.edit');
            Route::get('/renewals/{renewal}/jim-result', RenewalJimResult::class)->name('renewals.jim-result');
            Route::get('/renewals/{renewal}/notify-email', RenewalNotifyEmail::class)->name('renewals.notify-email');
            Route::get('/outsource-renewals/create', OutsourceRenewalCreate::class)->name('outsource-renewals.create');
            Route::get('/outsource-renewals/{renewal}/epass', OutsourceRenewalEpassResult::class)->name('outsource-renewals.epass');
            Route::get('/outsource-renewals/{renewal}/fomema', OutsourceRenewalFomema::class)->name('outsource-renewals.fomema');
            Route::get('/green-cards/create', GreenCardCreate::class)->name('green-cards.create');
            Route::get('/payment-requests/create', PaymentRequestCreate::class)->defaults('module', 'renewal')->name('payment-requests.create');
        });

        Route::get('/renewals/dashboard', RenewalDashboard::class)->name('renewals.dashboard');
        Route::get('/renewals', RenewalIndex::class)->name('renewals.index');
        Route::get('/renewals/payment-advices', OperationPaymentAdviceIndex::class)->defaults('module', 'renewal')->name('renewals.advices.index');
        Route::get('/renewals/{renewal}', RenewalShow::class)->name('renewals.show');
        Route::get('/renewals/{renewal}/workers', RenewalWorkers::class)->name('renewals.workers');
        Route::get('/outsource-renewals', OutsourceRenewalIndex::class)->name('outsource-renewals.index');
        Route::get('/outsource-renewals/contracts/{contract}', OutsourceRenewalContractController::class)->name('outsource-renewals.contract');
        Route::get('/outsource-renewals/{renewal}', OutsourceRenewalShow::class)->name('outsource-renewals.show');
        Route::get('/outsource-renewals/{renewal}/workers', OutsourceRenewalWorkers::class)->name('outsource-renewals.workers');
        Route::get('/green-cards', GreenCardIndex::class)->name('green-cards.index');
        Route::get('/green-cards/{replacement}', GreenCardShow::class)->name('green-cards.show');
        Route::get('/payment-requests', PaymentRequestIndex::class)->defaults('module', 'renewal')->name('payment-requests.index');
        Route::get('/payment-requests/{paymentRequest}', PaymentRequestShow::class)->defaults('module', 'renewal')->name('payment-requests.show');
    });

    // Printed by Operation too, who issue it in Renewal and VDR (PaymentAdvice::canBeSeenBy)
    Route::get('/finance/payment-advices/{advice}/print', PaymentAdvicePrintController::class)->name('finance.advices.print');

    Route::middleware("can:module,'finance'")->group(function () {
        // Pages that add or change: not for those set to view only here. Livewire checks it again on every action.
        Route::middleware("can:edit-module,'finance'")->group(function () {
            Route::get('/finance/payment-advices/create', PaymentAdviceForm::class)->name('finance.advices.create');
            Route::get('/finance/payment-advices/{advice}/edit', PaymentAdviceForm::class)->name('finance.advices.edit');
            Route::get('/finance/receipts/create', ReceiptForm::class)->name('finance.receipts.create');
            Route::get('/finance/receipts/{receipt}/edit', ReceiptForm::class)->name('finance.receipts.edit');
        });

        Route::get('/finance/dashboard', FinanceDashboard::class)->name('finance.dashboard');
        Route::get('/finance/payment-advices', PaymentAdviceIndex::class)->name('finance.advices.index');
        Route::get('/finance/payment-advices/{advice}', PaymentAdviceShow::class)->name('finance.advices.show');
        Route::get('/finance/receipts', ReceiptIndex::class)->name('finance.receipts.index');
        Route::get('/finance/receipts/{receipt}', ReceiptShow::class)->name('finance.receipts.show');
        Route::get('/finance/receipts/{receipt}/print', ReceiptPrintController::class)->name('finance.receipts.print');
    });

    // Contractor and labour details, for those who open the module. Registered after the module's pages, so
    // /contractors/change-status isn't taken for a contractor.
    Route::get('/contractors/{contractor}', ContractorShow::class)->middleware("can:module,'contractor'")->name('contractors.show');
    Route::get('/labour/workers/{worker}', LabourWorkerDetails::class)->middleware("can:module,'labour'")->name('labour.workers.show');
    Route::get('/labour/workers/{worker}/photo', WorkerPhotoController::class)->middleware("can:module,'labour'")->name('labour.workers.photo');
    Route::get('/labour/workers/{worker}/documents/{document}', WorkerDocumentController::class)->whereNumber('document')->scopeBindings()->middleware("can:module,'labour'")->name('labour.workers.document');
    Route::get('/special-pass-applications/{application}/approval-letter', [SpecialPassLetterController::class, 'approval'])->middleware("can:module,'contractor'")->name('special-passes.approval-letter');

    // Everyone: approvals (the CEO decides, Management see them all, staff follow their requests), alerts and messages.
    Route::get('/notifications', Notifications::class)->name('notifications');
    Route::get('/profile', Profile::class)->name('profile');
    Route::get('/settings', Settings::class)->name('settings');
    // Two accounts at most on one browser, each signed in with its own password (App\Support\SignedInAccounts).
    Route::get('/accounts/add', Login::class)->name('accounts.add');
    Route::post('/accounts/{user}/switch', AccountSwitchController::class)->name('accounts.switch');

    // Everyone: a list's export, made in the queue (Export, in its gear menu): the user's own, while they open its module.
    Route::get('/exports/{file}', ExportDownloadController::class)->name('exports.download');

    // Everyone: each report is for those who open its module (App\Support\Reports\Report), checked by the page.
    Route::get('/reports/{report?}', ReportIndex::class)->name('reports.index');
    Route::get('/reports/{report}/print', ReportPrintController::class)->name('reports.print');

    // Super Admin: what SKIM offers staff (the sign-in page's CLAB systems, each module's lists), one section at a time.
    Route::get('/configuration/{section?}', Configuration::class)->middleware('can:super-admin')->name('configuration');

    // Super Admin: who added, changed, deleted, exported or downloaded what, with each change before and after.
    Route::get('/activity-logs', ActivityLogs::class)->middleware('can:super-admin')->name('activity-logs');

    // Super Admin: who signs in to SKIM, their rank, role and modules, and all of it at a glance (Super Admin > Users).
    Route::middleware('can:super-admin')->group(function () {
        Route::get('/users', UserIndex::class)->name('users.index');
        Route::get('/users/create', UserForm::class)->name('users.create');
        Route::get('/users/access', UserAccessOverview::class)->name('users.access');
        Route::get('/users/{user}/edit', UserForm::class)->name('users.edit');
    });

    // Every account on this browser, or just the one whose id is "only": on as the other.
    Route::post('/logout', function (Request $request) {
        $request->filled('only') ? SignedInAccounts::signOutOf($request->integer('only')) : SignedInAccounts::signOut();

        return ($user = Auth::user())
            ? redirect()->route($user->homeRoute())->with('toast', "You're now signed in as {$user->name} only.")
            : redirect()->route('login');
    })->name('logout');
});
