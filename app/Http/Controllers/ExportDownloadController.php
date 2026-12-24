<?php

namespace App\Http\Controllers;

use App\Jobs\ExportList;
use App\Models\ActivityLog;
use App\Support\Lists\ListDefinition;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads a list's export (ExportList), from the bell: only the user's own files, each user's being kept in their
 * own folder, and only while they still open the list's module. Gone after ExportList::KEEP_DAYS days.
 */
class ExportDownloadController extends Controller
{
    public function __invoke(string $file): StreamedResponse
    {
        abort_unless(preg_match('/^([a-z-]+)-\d{4}-\d{2}-\d{2}-\d{6}\.csv$/', $file, $match) === 1, 404);
        $list = ListDefinition::forKey($match[1]);
        abort_unless($list && Gate::allows('module', $list::MODULE), 404);

        $path = ExportList::folder(auth()->id()).'/'.$file;
        abort_unless(Storage::exists($path), 404, 'This export is no longer kept. Export the list again.');
        ActivityLog::recordDownload('downloaded', $list::TITLE." export: {$file}", module: $list::MODULE);

        return Storage::download($path, $file, ['Content-Type' => 'text/csv']);
    }
}
