<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CLAB rule: expired worker permits without an update suspend the contractor.
Schedule::command('skim:suspend-expired-permits')->dailyAt('00:30');

// Alerts to staff: expiring permits and passports, workers not back from leave, expiring memberships.
Schedule::command('skim:alerts')->dailyAt('07:00');
