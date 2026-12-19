<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Worker;
use App\Models\WorkerDocument;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A worker's document opened in the browser (View in the Documents tab), for those who open Labour. Only a PDF or an
 * image, sent as its own type so the browser never guesses; logged like a download.
 */
class WorkerDocumentController extends Controller
{
    public function __invoke(Worker $worker, WorkerDocument $document): StreamedResponse
    {
        $type = $document->viewableType();
        abort_unless($type && $document->path && Storage::exists($document->path), 404);
        ActivityLog::recordDownload('downloaded', "Document: {$document->file_name} (viewed)", $worker);

        return Storage::response($document->path, $document->file_name, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
