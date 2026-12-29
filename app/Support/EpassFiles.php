<?php

namespace App\Support;

use App\Models\PermitRenewalWorker;
use App\Models\RenewalDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The files each renewed worker's contractor gets with the email that passports are ready: the ePass and the TP CIDB,
 * named by passport no. as CLAB saves them (A04103260.pdf, A04103260-TP.pdf). They are the renewal's documents, uploaded
 * on the email's page or on its Documents tab: which file is whose is read from its name.
 */
class EpassFiles
{
    /**
     * Each file: its name on screen, what follows the passport no. in the file's name, what else may, and the
     * WorkerDocument::TYPES type it is on the worker's record (the TP CIDB, as Others: it isn't their Green Card yet).
     */
    public const KINDS = [
        'epass' => ['label' => 'ePass', 'suffix' => '', 'also' => ['EPASS', 'PLKS', 'PERMIT'], 'type' => 'permit'],
        'tp' => ['label' => 'TP CIDB', 'suffix' => '-TP', 'also' => ['TP', 'TPCIDB', 'CIDBTP', 'CIDB'], 'type' => 'other'],
    ];

    /** Files that can go with an email, by extension: those Brevo takes, so no webp. */
    public const EMAIL_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];

    /**
     * Whose file $fileName is, and which: only a PDF or an image named by a worker's passport no., old or new, and
     * nothing else but its kind ("A04103260 (1).pdf" and "a04103260_tp.pdf" too). Null for any other file.
     *
     * @param  Collection<int, PermitRenewalWorker>  $workers
     * @return array{worker: PermitRenewalWorker, kind: string}|null
     */
    public static function of(string $fileName, Collection $workers): ?array
    {
        if (! RenewalDocument::suitsWorkerRecord($fileName) || ! in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::EMAIL_TYPES, true)) {
            return null;
        }
        $name = self::plain(preg_replace('/\s*\(\d+\)$/', '', pathinfo($fileName, PATHINFO_FILENAME)));

        foreach ($workers as $worker) {
            foreach (array_filter([$worker->new_passport_no, $worker->passport_no]) as $passportNo) {
                if (! str_starts_with($name, self::plain($passportNo))) {
                    continue;
                }
                $kind = self::kindNamed(Str::after($name, self::plain($passportNo)));
                if ($kind !== null) {
                    return ['worker' => $worker, 'kind' => $kind];
                }
            }
        }

        return null;
    }

    /** "A04103260-TP.pdf": $worker's $kind file, named by the passport they collect. */
    public static function nameFor(PermitRenewalWorker $worker, string $kind, string $extension): string
    {
        return NotifyContractorEmail::passportNo($worker).self::KINDS[$kind]['suffix'].'.'.strtolower($extension);
    }

    /**
     * Each worker's files among $documents, newest first: the newest of each kind, or null while there is none. Not one
     * from before JIM's result, when there was no ePass yet: a scan of the passport brought in, named the same.
     *
     * @param  Collection<int, PermitRenewalWorker>  $workers
     * @param  Collection<int, RenewalDocument>  $documents
     * @return array<int, array<string, ?RenewalDocument>> renewal worker ID => KINDS key => the file
     */
    public static function byWorker(Collection $workers, Collection $documents): array
    {
        $files = $workers->mapWithKeys(fn (PermitRenewalWorker $worker) => [$worker->id => array_fill_keys(array_keys(self::KINDS), null)])->all();
        foreach ($documents as $document) {
            $file = self::of($document->file_name, $workers);
            $resultOn = $file['worker']->jim_received_at ?? null;
            if ($file && (! $resultOn || $document->uploaded_at->gte($resultOn))) {
                $files[$file['worker']->id][$file['kind']] ??= $document;
            }
        }

        return $files;
    }

    /** The KINDS key $rest names, what is left of a file's name after the passport no.; null when it is something else. */
    private static function kindNamed(string $rest): ?string
    {
        if ($rest === '') {
            return 'epass';
        }

        return collect(self::KINDS)->search(fn (array $kind) => in_array($rest, $kind['also'], true)) ?: null;
    }

    /** $text in capitals, letters and digits only. */
    private static function plain(string $text): string
    {
        return preg_replace('/[^A-Z0-9]/', '', Str::upper($text));
    }
}
