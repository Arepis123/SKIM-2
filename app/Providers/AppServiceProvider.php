<?php

namespace App\Providers;

use App\Livewire\Hooks\EnforceViewOnly;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\SpecialPassApplication;
use App\Models\User;
use App\Models\VdrBatch;
use Illuminate\Database\Eloquent\Relations\Relation;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Contractor and Labour details are view only for Management, enforced on every Livewire request.
        Livewire::componentHook(EnforceViewOnly::class);

        // Short names for what can be sent to Management for approval (approval_requests.subject_type).
        Relation::morphMap([
            'leave' => LeaveApplication::class,
            'special_pass' => SpecialPassApplication::class,
            'local_transfer' => LocalTransfer::class,
            'vdr_batch' => VdrBatch::class,
            'permit_renewal' => PermitRenewal::class,
        ]);

        // Dashboard: Management (who see nothing else) and Super Admin.
        Gate::define('management', fn (User $user) => $user->isManagement() || $user->isSuperAdmin());

        // Everything else (Home, Contractor, ...): staff and Super Admin, never Management.
        Gate::define('staff', fn (User $user) => ! $user->isManagement());

        // Super Admin menu (Report, Configuration, Activity Logs, Users).
        Gate::define('super-admin', fn (User $user) => $user->isSuperAdmin());
    }
}
