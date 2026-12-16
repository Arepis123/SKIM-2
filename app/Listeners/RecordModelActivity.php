<?php

namespace App\Listeners;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Every add, change and delete of a record, for the activity log (ActivityLog::recordChange). Listens to Eloquent's
 * created, updated and deleted events of every model (AppServiceProvider), so a new model is logged too. Writes that
 * skip the models, such as a query's update(), are not.
 */
class RecordModelActivity
{
    /** @param  array{0: Model}  $data */
    public function handle(string $event, array $data): void
    {
        ActivityLog::recordChange(Str::between($event, 'eloquent.', ':'), $data[0]);
    }
}
