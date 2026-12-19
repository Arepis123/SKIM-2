<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A police report CLAB lodges for workers it can't trace: usually two months after their work permit expired
 * (Worker::POLICE_REPORT_AFTER_MONTHS), as they are likely to have run away. One report names many workers, so its
 * file is kept once and each worker named in it gets a Police report document linking to that file.
 * It is recorded in Labour > Change Status, which sets those workers to Runaway (Inactive).
 */
class PoliceReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reported_on' => 'date'];
    }

    /** The document on each worker's file that links to this report. */
    public function documents(): HasMany
    {
        return $this->hasMany(WorkerDocument::class);
    }

    /** Keep the report's file once, as e.g. POLICE-REPORT-IPD-KL-12345-2026.pdf. */
    public static function record(UploadedFile $file, string $reportNo, string $reportedOn, ?string $station, string $by): self
    {
        $name = 'POLICE-REPORT-'.Str::upper(Str::slug($reportNo)).'.'.strtolower($file->getClientOriginalExtension());

        $report = static::create([
            'report_no' => trim($reportNo),
            'police_station' => filled($station) ? trim($station) : null,
            'reported_on' => $reportedOn,
            'file_name' => $name,
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'uploaded_by' => $by,
        ]);
        $report->update(['path' => $file->storeAs("police-reports/{$report->id}", $name)]);

        return $report;
    }

    /** "Lodged 09 Dec 2026 at IPD Sentul", as each worker's document describes it. */
    public function documentDescription(): string
    {
        return 'Lodged '.$this->reported_on->format('d M Y').($this->police_station ? ' at '.$this->police_station : '');
    }

    /** Put a link to the report on $worker's file: a document sharing the report's file, not a copy of it. */
    public function linkTo(Worker $worker, User $by): WorkerDocument
    {
        return $worker->documents()->create([
            'police_report_id' => $this->id,
            'type' => 'police_report',
            'sequence' => WorkerDocument::nextSequence($worker, 'police_report'),
            'file_name' => $this->file_name,
            'original_name' => $this->original_name,
            'file_no' => $this->report_no,
            'description' => $this->documentDescription(),
            'size' => $this->size,
            'path' => $this->path,
            'uploaded_by' => $by->name,
            'uploaded_by_id' => $by->id,
            'uploaded_at' => now(),
        ]);
    }
}
