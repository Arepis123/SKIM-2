<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\ExportReady;
use App\Notifications\SystemAlert;
use App\Support\Lists\ListDefinition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Export, in a list's gear menu (App\Livewire\Concerns\ExportsList): every record the list's tab, search and filters
 * left (all pages), in the list's order, with the user's columns in their order, written to a CSV file in the queue, as
 * it can take a while. The bell then tells the user, with a link to download it (ExportDownloadController). Each user's
 * files are kept KEEP_DAYS days.
 */
class ExportList implements ShouldQueue
{
    use Queueable;

    /** Days a file is kept: older ones are deleted the next time the user exports. */
    public const KEEP_DAYS = 7;

    /** Records loaded at a time while the file is written. */
    private const CHUNK = 500;

    /**
     * @param  class-string<ListDefinition>  $list
     * @param  array<string, mixed>  $filters  as the list page has them (ListDefinition::query)
     * @param  list<string>  $columns  the list's COLUMNS keys, after its first column
     * @param  string  $about  which records, for the bell: e.g. "Outsource tab, Status: Transferred"
     */
    public function __construct(public string $list, public int $userId, public array $filters, public array $columns, public string $about) {}

    /** Where a user's export files are kept. */
    public static function folder(int $userId): string
    {
        return "exports/{$userId}";
    }

    public function handle(): void
    {
        $list = $this->list();
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $folder = self::folder($user->id);
        foreach (Storage::files($folder) as $old) {
            if (Storage::lastModified($old) < now()->subDays(self::KEEP_DAYS)->getTimestamp()) {
                Storage::delete($old);
            }
        }

        $ids = $list::query($this->filters, $user)->pluck($list::ID);
        $file = tmpfile();
        fwrite($file, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
        fputcsv($file, [$list::FIRST, ...array_map(fn (string $column) => $list::COLUMNS[$column], $this->columns)], escape: '');
        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $records = $list::load($chunk, $this->columns);
            foreach ($chunk as $id) {
                $record = $records[$id];
                fputcsv($file, [$list::first($record), ...array_map(fn (string $column) => $list::value($record, $column), $this->columns)], escape: '');
            }
        }
        rewind($file);
        $name = $list::KEY.'-'.now()->format('Y-m-d-His').'.csv';
        Storage::put("{$folder}/{$name}", $file);
        fclose($file);

        $count = $ids->count();
        $user->notify(new ExportReady(
            $list::TITLE.' export ready',
            $list::counted($count)." ({$this->about}). The file is kept for ".self::KEEP_DAYS.' days.',
            // Relative: made in the queue, where the site's own address is not known
            route('exports.download', $name, absolute: false),
        ));
    }

    /** Couldn't be made: the user is told, so they aren't left waiting. */
    public function failed(?Throwable $exception): void
    {
        $list = $this->list();
        User::find($this->userId)?->notify(new SystemAlert(
            key: 'export-failed:'.Str::uuid(),
            title: $list::TITLE.' export failed',
            text: "The file for {$this->about} could not be made. Try again; if it fails again, tell the SKIM administrator.",
            url: route($list::ROUTE, absolute: false),
            action: 'Open the list',
            color: 'red',
        ));
    }

    /** @return class-string<ListDefinition> */
    private function list(): string
    {
        if (! in_array($this->list, ListDefinition::LISTS, true)) {
            throw new InvalidArgumentException("{$this->list} is not a list with the gear menu.");
        }

        return $this->list;
    }
}
