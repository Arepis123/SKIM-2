<?php

use App\Models\ActivityLog;
use App\Models\SignIn;
use App\Models\TrustedBrowser;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Users whose access end date has passed are deactivated (Super Admin > Users).
Schedule::command('skim:end-access')->dailyAt('00:05');

// Workers whose approved leave has started are set to Leave With Notice until they're back.
Schedule::command('skim:mark-workers-on-leave')->dailyAt('00:10');

// CLAB rule: expired worker permits without an update suspend the contractor.
Schedule::command('skim:suspend-expired-permits')->dailyAt('00:30');

// Alerts to staff: expiring permits and passports, workers not back from leave, expiring memberships.
Schedule::command('skim:alerts')->dailyAt('07:00');

// Sign-ins older than a year (SignIn::KEEP_MONTHS) and activity older than two years (ActivityLog::KEEP_YEARS) are removed.
Schedule::command('model:prune', ['--model' => [SignIn::class, ActivityLog::class, TrustedBrowser::class]])->dailyAt('01:00');
