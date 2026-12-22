<?php

namespace App\Services\ExchangeOrders;

use App\Models\Attachment;
use App\Models\ExchangeOrder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the photos on exchange orders seven days after the entry was made.
 *
 * Only the photo goes. The entry stays with its code, names, status and notes,
 * and `photos_deleted_at` says why there is no picture. Status makes no
 * difference: an entry nobody has verified loses its photo on the same day.
 *
 * One stored file can belong to two entries. A verified exchange is copied into
 * the vendor's portal, and the copy points at the courier's file rather than
 * holding its own (see ExchangeOrderMirror). The copy is also newer than the
 * entry, so each file is judged by the oldest entry it is on, and both sides
 * let go of it together. Otherwise the vendor would keep a link to nothing.
 *
 * A deleted file cannot be brought back, so nothing is deleted unless asked:
 * `run(false)` counts, `run(true)` deletes. While the daily clean-up is off the
 * scheduler keeps a fresh count for the Exchange Orders page. It is made there
 * and not by the page, because whether the files can be deleted is a question
 * about the user the scheduler runs as.
 */
class ExchangePhotoCleanup
{
    public const DAYS = 7;

    private const ENTITY = 'exchange_orders';

    private const LAST_COUNT = 'exchange-photos:last-count';

    /**
     * @return array{
     *     statuses: array<string, array{entries: int, photos: int, bytes: int}>,
     *     companies: array<string, array<string, array{entries: int, photos: int, bytes: int}>>,
     *     entries: int, photos: int, bytes: int,
     *     vendor_copies: int, not_pictures: int, already_missing: int,
     *     kept_shared: int, no_entry: int, failed: int,
     *     oldest: ?string, newest: ?string, locked_folders: string[]
     * }
     */
    public function run(bool $delete): array
    {
        $cutoff = now()->subDays(self::DAYS);
        $seen = [];
        $entries = [];
        $folders = [];
        $out = [
            'statuses' => [], 'companies' => [], 'entries' => 0, 'photos' => 0, 'bytes' => 0,
            'vendor_copies' => 0, 'not_pictures' => 0, 'already_missing' => 0,
            'kept_shared' => 0, 'no_entry' => 0, 'failed' => 0,
            'oldest' => null, 'newest' => null, 'locked_folders' => [],
        ];

        // Walked from the attachments, not the entries: the entries only ever
        // grow, while this shrinks to about a week's worth after the first run.
        Attachment::withoutGlobalScopes()
            ->where('entity_type', self::ENTITY)
            ->chunkById(200, function (Collection $rows) use ($cutoff, $delete, &$seen, &$entries, &$folders, &$out) {
                foreach ($rows as $row) {
                    $key = $this->fileKey($row);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;

                    $links = $this->linksTo($row);
                    $owners = ExchangeOrder::withoutGlobalScopes()
                        ->whereIn('id', $links->where('entity_type', self::ENTITY)->pluck('entity_id')->filter()->unique())
                        ->orderBy('created_at')
                        ->get();
                    $entry = $owners->first();

                    if ($entry === null) {
                        $out['no_entry']++;

                        continue;
                    }
                    if ($entry->created_at === null || $entry->created_at->gt($cutoff)) {
                        continue;
                    }
                    // Nothing in the app links one file to an exchange and to
                    // some other record. If that ever changes, the other record
                    // must not lose its receipt over this.
                    if ($links->contains(fn (Attachment $a) => $a->entity_type !== self::ENTITY)) {
                        $out['kept_shared']++;

                        continue;
                    }

                    $file = $this->file($row);
                    $missing = $file !== null && ! $this->exists($file);

                    if ($delete && ! $this->remove($row, $file, $links, $owners)) {
                        $out['failed']++;

                        continue;
                    }
                    if (! $delete && $file !== null && ! $missing) {
                        $folder = dirname($file[0]->path($file[1]));
                        $folders[$folder] ??= is_writable($folder);
                    }

                    $status = (string) $entry->status;
                    $bytes = $missing || $file === null ? 0 : (int) $row->file_size;
                    $first = ! isset($entries[$entry->id]);
                    $entries[$entry->id] = true;
                    $this->tally($out['statuses'], $status, $bytes, $first);
                    $out['companies'][$entry->company_id] ??= [];
                    $this->tally($out['companies'][$entry->company_id], $status, $bytes, $first);

                    $out['photos']++;
                    $out['bytes'] += $bytes;
                    $out['vendor_copies'] += $owners->count() - 1;
                    $out['already_missing'] += $missing ? 1 : 0;
                    $out['not_pictures'] += str_starts_with((string) $row->file_type, 'image/') ? 0 : 1;

                    $made = $entry->created_at->toDateString();
                    $out['oldest'] = $out['oldest'] === null ? $made : min($out['oldest'], $made);
                    $out['newest'] = $out['newest'] === null ? $made : max($out['newest'], $made);
                }
            });

        $out['entries'] = count($entries);
        $out['locked_folders'] = array_keys(array_filter($folders, fn (bool $writable) => ! $writable));

        return $out;
    }

    /** Count, delete nothing, and keep the answer for the page. */
    public function countAndKeep(): array
    {
        $count = $this->run(false);
        Cache::forever(self::LAST_COUNT, $count + ['counted_at' => now()->toIso8601String()]);

        return $count;
    }

    /** The last count the scheduler kept, or null when none has been made. */
    public function lastCount(): ?array
    {
        return Cache::get(self::LAST_COUNT);
    }

    /** @param array<string, array{entries: int, photos: int, bytes: int}> $statuses */
    private function tally(array &$statuses, string $status, int $bytes, bool $firstOfEntry): void
    {
        $statuses[$status] ??= ['entries' => 0, 'photos' => 0, 'bytes' => 0];
        $statuses[$status]['entries'] += $firstOfEntry ? 1 : 0;
        $statuses[$status]['photos']++;
        $statuses[$status]['bytes'] += $bytes;
    }

    /** Every attachment row, in any company, that points at this row's file. */
    private function linksTo(Attachment $row): Collection
    {
        if ($row->disk && $row->path) {
            return Attachment::withoutGlobalScopes()->where('disk', $row->disk)->where('path', $row->path)->get();
        }
        if ($row->url) {
            return Attachment::withoutGlobalScopes()->whereNull('path')->where('url', $row->url)->get();
        }

        return collect([$row]);
    }

    private function fileKey(Attachment $row): string
    {
        if ($row->disk && $row->path) {
            return "{$row->disk}:{$row->path}";
        }

        return $row->url ? "url:{$row->url}" : "row:{$row->id}";
    }

    /**
     * Where the file is, or null when the row names a place we cannot delete
     * from. Rows from before private storage hold a /storage address only.
     *
     * @return array{0: Filesystem, 1: string}|null
     */
    private function file(Attachment $row): ?array
    {
        try {
            if ($row->disk && $row->path) {
                return [Storage::disk($row->disk), $row->path];
            }
            if ($row->url && str_starts_with($row->url, '/storage/')) {
                return [Storage::disk('public'), substr($row->url, strlen('/storage/'))];
            }
        } catch (\InvalidArgumentException) {
            // A disk this install does not have.
        }

        return null;
    }

    /** @param array{0: Filesystem, 1: string} $file */
    private function exists(array $file): bool
    {
        return $file[0]->exists($file[1]);
    }

    /**
     * The file first, then the rows. A run cut short in between leaves a row
     * with no file, which the next run finishes; the other order would leave a
     * file nothing points at, on the disk for good.
     *
     * @param  array{0: Filesystem, 1: string}|null  $file
     */
    private function remove(Attachment $row, ?array $file, Collection $links, Collection $owners): bool
    {
        try {
            if ($file === null) {
                throw new \RuntimeException('The app does not know where this file is stored.');
            }
            if ($this->exists($file)) {
                $file[0]->delete($file[1]);
                clearstatcache();
                if ($this->exists($file)) {
                    throw new \RuntimeException('The server would not delete the file.');
                }
            }

            Attachment::withoutGlobalScopes()->whereKey($links->pluck('id')->all())->delete();

            // Straight to the table: a model save would re-send the entry to
            // the vendor's portal and mark it as edited, and nobody edited it.
            ExchangeOrder::withoutGlobalScopes()->toBase()
                ->whereIn('id', $owners->pluck('id')->all())
                ->update(['photos_deleted_at' => now()]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Exchange photo not deleted', ['attachment' => $row->id, 'why' => $e->getMessage()]);

            return false;
        }
    }
}
