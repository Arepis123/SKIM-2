<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A worker's police report has its own document type (POLICE-1, POLICE-2…) instead of being filed under Others.
 * Each one filed under Others moves across, numbered in the order it was uploaded and renamed to match. A link to a
 * report shared by several workers keeps the report's own file name.
 */
return new class extends Migration
{
    public function up(): void
    {
        $documents = DB::table('worker_documents')->where('type', 'other')
            ->where(fn ($query) => $query->where('description', 'like', 'Police Report%')->orWhereNotNull('police_report_id'));

        $this->refile($documents, 'police_report', 'POLICE', function (object $document): ?string {
            $report = $document->police_report_id ? DB::table('police_reports')->find($document->police_report_id) : null;

            return $report
                ? 'Lodged '.Carbon::parse($report->reported_on)->format('d M Y').($report->police_station ? ' at '.$report->police_station : '')
                : (trim(Str::after($document->description, 'Police Report'), ' ,-') ?: null);
        });
    }

    public function down(): void
    {
        $this->refile(DB::table('worker_documents')->where('type', 'police_report'), 'other', 'DOC',
            fn (object $document): string => collect(['Police Report', $document->description])->filter()->implode(', '));
    }

    /** Move $documents to $type, numbered after the worker's last one of it, and name each file after its new number. */
    private function refile(Builder $documents, string $type, string $code, Closure $describe): void
    {
        $byWorker = $documents->orderBy('uploaded_at')->orderBy('id')->get()->groupBy('worker_id');

        foreach ($byWorker as $workerId => $workerDocuments) {
            $passportNo = DB::table('workers')->where('id', $workerId)->value('passport_no');
            $sequence = (int) DB::table('worker_documents')->where('worker_id', $workerId)->where('type', $type)->max('sequence');

            foreach ($workerDocuments as $document) {
                $sequence++;
                $changes = ['type' => $type, 'sequence' => $sequence, 'description' => $describe($document)];

                if (! $document->police_report_id) {
                    $name = "{$passportNo}-{$code}-{$sequence}.".strtolower(pathinfo($document->file_name, PATHINFO_EXTENSION) ?: 'pdf');
                    $changes['file_name'] = $name;
                    if ($document->path && Storage::exists($document->path)) {
                        $changes['path'] = dirname($document->path).'/'.$name;
                        Storage::move($document->path, $changes['path']);
                    }
                }

                DB::table('worker_documents')->where('id', $document->id)->update($changes);
            }
        }
    }
};
