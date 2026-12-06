<?php

namespace App\Http\Controllers;

use App\Models\Worker;
use Illuminate\Support\Facades\Storage;

/** The worker's current photo (the latest Photo document), for staff only. */
class WorkerPhotoController extends Controller
{
    public function __invoke(Worker $worker)
    {
        $photo = $worker->photo;
        abort_unless($photo && Storage::exists($photo->path), 404);

        return Storage::response($photo->path, $photo->file_name, ['Cache-Control' => 'private, max-age=86400']);
    }
}
