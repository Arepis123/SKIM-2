<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\VdrBatch;
use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A VDR batch's letters (VdrBatch::LETTERS), print-ready, each once the batch has got far enough: Lampiran A
 * (also as a spreadsheet), Insurance Purchase, the Handover Letter, Surat Pengesahan and, for an outsource
 * batch, CLAB's contract (usually a year). Opening one, or the spreadsheet, is in the Activity Logs.
 */
class VdrBatchLetterController extends Controller
{
    public function show(VdrBatch $batch, string $letter): View
    {
        abort_unless(isset(VdrBatch::LETTERS[$letter]) && $batch->hasLetter($letter), 404);
        ActivityLog::recordAction('viewed', 'Letter: '.VdrBatch::LETTERS[$letter]['label'].' (to print)', $batch);

        return view('letters.vdr-'.$letter, [
            'batch' => $batch->load('workorder.contractor', 'workorder.quota', 'workers.biodata', 'workers.recruiter', 'workers.labourWorker', 'clabQuota'),
            'letter' => VdrBatch::LETTERS[$letter],
        ]);
    }

    /** Lampiran A as a CSV file, which opens in Excel. */
    public function lampiranAExcel(VdrBatch $batch): StreamedResponse
    {
        abort_unless($batch->hasLetter('lampiran-a'), 404);
        ActivityLog::recordDownload('exported', 'Lampiran A (CSV)', $batch);
        $batch->load('workorder.contractor', 'workers.biodata', 'workers.recruiter');

        return response()->streamDownload(function () use ($batch) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['No.', 'Name', 'Passport no.', 'Nationality', 'Gender', 'Date of birth', 'Trade', 'Recruiter', 'Biodata', 'FWCMS ref.', 'Quota approval no.']);
            foreach ($batch->workers as $i => $worker) {
                fputcsv($out, [
                    $i + 1, $worker->name, $worker->passport_no, $worker->nationality, $worker->biodata?->gender,
                    $worker->biodata?->date_of_birth?->format('d/m/Y'), $worker->biodata?->trade, $worker->recruiter->name,
                    $worker->biodataTypeLabel(), $worker->fwcms_ref, $worker->quota_approval_no,
                ]);
            }
            fclose($out);
        }, "lampiran-a-batch-{$batch->batch_no}.csv", ['Content-Type' => 'text/csv']);
    }
}
