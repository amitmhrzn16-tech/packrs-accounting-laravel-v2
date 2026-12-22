<?php

namespace App\Console\Commands;

use App\Services\ExchangeOrders\ExchangePhotoCleanup;
use Illuminate\Console\Command;

/**
 * Deletes exchange order photos seven days after the entry, or counts them.
 *
 * Counting is the default, so a run typed by hand to see what it does cannot
 * delete anything. The output holds counts only: no names, no codes.
 */
class DeleteOldExchangePhotos extends Command
{
    protected $signature = 'exchange-orders:delete-old-photos
                            {--write : Delete the photos. Without this it only counts them}
                            {--keep : Keep the count for the Exchange Orders page. Never deletes, even with --write}';

    protected $description = 'Delete exchange order photos 7 days after the entry (counts only, unless --write)';

    public function handle(ExchangePhotoCleanup $cleanup): int
    {
        $keep = (bool) $this->option('keep');
        $write = $this->option('write') && ! $keep;
        $r = $keep ? $cleanup->countAndKeep() : $cleanup->run($write);

        $this->line($write
            ? 'Photos deleted from exchange orders older than '.ExchangePhotoCleanup::DAYS.' days.'
            : 'COUNT ONLY, nothing was deleted. Exchange orders older than '.ExchangePhotoCleanup::DAYS.' days that still have photos:');

        $rows = [];
        foreach (['verified', 'rejected', 'pending'] as $status) {
            $s = $r['statuses'][$status] ?? ['entries' => 0, 'photos' => 0, 'bytes' => 0];
            $rows[] = [$status, $s['entries'], $s['photos'], $this->mb($s['bytes'])];
        }
        $rows[] = ['total', $r['entries'], $r['photos'], $this->mb($r['bytes'])];
        $this->table(['Status', 'Entries', 'Photos', 'Size'], $rows);

        if ($r['photos'] > 0) {
            $this->line("Entries made from {$r['oldest']} to {$r['newest']}.");
        }
        $this->line("Also shown on a vendor portal, and removed there too: {$r['vendor_copies']}");
        $this->line("Not a picture (a PDF, for example): {$r['not_pictures']}");
        $this->line("File already missing from the server: {$r['already_missing']}");
        $this->line("Left alone, also used by another record: {$r['kept_shared']}");
        $this->line("Left alone, its entry no longer exists: {$r['no_entry']}");

        if (! $write) {
            $this->line($r['locked_folders'] === []
                ? 'The server is allowed to delete them: yes'
                : 'The server is allowed to delete them: NO, the storage folder is locked for this user');
            $this->line('Daily clean-up switched on: '.(config('services.exchange_photos.auto_delete') ? 'yes' : 'no'));

            return self::SUCCESS;
        }

        if ($r['failed'] > 0) {
            $this->error("Not deleted: {$r['failed']}. The reasons are in the log, and the next run tries again.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1).' MB';
    }
}
