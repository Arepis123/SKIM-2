<?php

namespace App\Providers;

use App\Listeners\RecordModelActivity;
use App\Livewire\Hooks\EnforceViewOnly;
use App\Livewire\Hooks\KeepToAccount;
use App\Models\ActivityLog;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\SpecialPassApplication;
use App\Models\User;
use App\Models\VdrBatch;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The pages that both show and change a module keep it view only on the server, whatever the browser sends.
        // Here, not in boot(): Livewire connects component hooks to pages as it boots, which is before this provider's
        // boot(), so one added there was never connected (only a later app in the same process, such as the next test,
        // picked it up).
        Livewire::componentHook(EnforceViewOnly::class);

        // A page left open as one account doesn't act as the other one signed in on the same browser.
        Livewire::componentHook(KeepToAccount::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every add, change and delete of a record, for Super Admin > Activity Logs.
        Event::listen(['eloquent.created: *', 'eloquent.updated: *', 'eloquent.deleted: *'], RecordModelActivity::class);

        // Which command made an entry with no one signed in: SKIM's own (the schedule hands its task processes this
        // hidden context), or one someone ran on the server by hand.
        Event::listen(ScheduledTaskStarting::class, fn () => Context::addHidden('skim.scheduled', true));
        Event::listen(CommandStarting::class, fn (CommandStarting $event) => ActivityLog::commandStarting((string) $event->command, Context::hasHidden('skim.scheduled')));
        Event::listen(CommandFinished::class, fn () => ActivityLog::commandFinished());

        // Short names for what can be sent to Management for approval (approval_requests.subject_type).
        Relation::morphMap([
            'leave' => LeaveApplication::class,
            'special_pass' => SpecialPassApplication::class,
            'local_transfer' => LocalTransfer::class,
            'vdr_batch' => VdrBatch::class,
            'permit_renewal' => PermitRenewal::class,
            'outsource_renewal' => OutsourceRenewal::class,
            'payment_request' => PaymentRequest::class,
        ]);

        // Dashboard: Management and Super Admin. It is all that sets Management apart from Staff.
        Gate::define('management', fn (User $user) => $user->isManagement() || $user->isSuperAdmin());

        // Approval requests in the menu, in place of the header's bell: the CEO, who decides them.
        Gate::define('ceo', fn (User $user) => $user->isCeo());

        // Super Admin menu (Report, Configuration, Activity Logs, Users).
        Gate::define('super-admin', fn (User $user) => $user->isSuperAdmin());

        // A module (User::MODULES): the Staff and Management given it in Super Admin > Users, and Super Admin.
        Gate::define('module', fn (User $user, string $module) => $user->canOpen($module));

        // Adding, changing or deleting in a module: not for those Super Admin set to view only there.
        Gate::define('edit-module', fn (User $user, string $module) => $user->canEdit($module));

        // The Finance Manager: Finance > Receipts
        Gate::define('cancel-receipts', fn (User $user) => $user->canCancelReceipts());
    }
}
